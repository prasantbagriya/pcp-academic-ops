<?php

declare(strict_types=1);

namespace App\Support;

use DOMDocument;
use DOMElement;
use DOMNode;

final class NoticeHtmlSanitizer
{
    public const MAX_HTML_BYTES = 131072; // 128 KB cap to guard DOMDocument CPU/memory usage.

    /**
     * @var list<string>
     */
    private const ALLOWED_TAGS = [
        'p',
        'br',
        'b',
        'strong',
        'i',
        'em',
        'u',
        'h3',
        'h4',
        'ul',
        'ol',
        'li',
        'blockquote',
        'hr',
    ];

    /**
     * @var list<string>
     */
    private const DROP_WITH_CONTENT_TAGS = [
        'script',
        'style',
        'iframe',
        'object',
        'embed',
        'svg',
        'link',
        'meta',
        'form',
        'input',
        'textarea',
        'button',
        'select',
        'math',
        'noscript',
        'template',
        'applet',
        'frame',
        'frameset',
        'base',
    ];

    public static function sanitize(?string $html): string
    {
        $raw = trim((string) ($html ?? ''));
        if ($raw === '') {
            return '';
        }

        if (strlen($raw) > self::MAX_HTML_BYTES) {
            return '<p><em>[Notice HTML content exceeded 128 KB safety limit.]</em></p>';
        }

        if (! preg_match('/<[a-zA-Z][^>]*>/', $raw)) {
            return self::plainTextToHtml($raw);
        }

        $prevUseErrors = libxml_use_internal_errors(true);
        try {
            $dom = new DOMDocument('1.0', 'UTF-8');
            $wrapped = '<!DOCTYPE html><html><head><meta http-equiv="Content-Type" content="text/html; charset=utf-8"/></head><body><div id="__notice_root__">'.$raw.'</div></body></html>';
            $dom->loadHTML($wrapped, LIBXML_HTML_NOIMPLIED | LIBXML_HTML_NODEFDTD | LIBXML_NONET | LIBXML_NOERROR | LIBXML_NOWARNING);

            $root = $dom->getElementById('__notice_root__');
            if (! $root instanceof DOMElement) {
                return self::plainTextToHtml(strip_tags($raw));
            }

            self::sanitizeChildren($root, $dom);

            $out = '';
            foreach ($root->childNodes as $child) {
                $out .= $dom->saveHTML($child);
            }

            return trim($out);
        } finally {
            libxml_clear_errors();
            libxml_use_internal_errors($prevUseErrors);
        }
    }

    public static function plainTextToHtml(string $plain): string
    {
        $normalized = str_replace(["\r\n", "\r"], "\n", trim($plain));
        if ($normalized === '') {
            return '';
        }

        $paragraphs = preg_split("/\n{2,}/", $normalized) ?: [];
        $parts = [];
        foreach ($paragraphs as $p) {
            $escaped = htmlspecialchars(trim($p), ENT_QUOTES | ENT_HTML5, 'UTF-8');
            if ($escaped === '') {
                continue;
            }
            $parts[] = '<p>'.str_replace("\n", '<br>', $escaped).'</p>';
        }

        return implode("\n", $parts);
    }

    public static function toPlainText(?string $htmlOrText): string
    {
        $raw = trim((string) ($htmlOrText ?? ''));
        if ($raw === '') {
            return '';
        }

        $withBreaks = preg_replace([
            '/<\s*br\s*\/?>/i',
            '/<\s*\/\s*(p|div|h3|h4|blockquote)\s*>/i',
            '/<\s*li[^>]*>/i',
            '/<\s*\/\s*li\s*>/i',
            '/<\s*hr\s*\/?>/i',
        ], [
            "\n",
            "\n\n",
            '- ',
            "\n",
            "\n---\n",
        ], $raw) ?? $raw;

        $stripped = strip_tags($withBreaks);
        $decoded = html_entity_decode($stripped, ENT_QUOTES | ENT_HTML5, 'UTF-8');
        $normalized = str_replace(["\r\n", "\r"], "\n", $decoded);
        $collapsed = preg_replace("/\n{3,}/", "\n\n", $normalized) ?? $normalized;

        return trim($collapsed);
    }

    /**
     * Validate and normalize an editable notice table (`columns` + `rows`).
     *
     * @param  mixed  $rawTable
     * @return array{columns: list<string>, rows: list<list<string>>}|null
     */
    public static function sanitizeStructuredTable(mixed $rawTable): ?array
    {
        if (! is_array($rawTable)) {
            return null;
        }

        $rawCols = $rawTable['columns'] ?? null;
        if (! is_array($rawCols) || $rawCols === []) {
            return null;
        }

        $columns = [];
        foreach (array_slice($rawCols, 0, 10) as $col) {
            $label = trim(strip_tags((string) $col));
            if ($label !== '') {
                $columns[] = mb_substr($label, 0, 80);
            }
        }
        if ($columns === []) {
            return null;
        }

        $colCount = count($columns);
        $rows = [];
        $rawRows = is_array($rawTable['rows'] ?? null) ? $rawTable['rows'] : [];
        foreach (array_slice($rawRows, 0, 50) as $r) {
            if (! is_array($r)) {
                continue;
            }
            $rowCells = [];
            $hasAnyText = false;
            for ($i = 0; $i < $colCount; $i++) {
                $val = trim(strip_tags((string) ($r[$i] ?? '')));
                $val = mb_substr($val, 0, 200);
                if ($val !== '') {
                    $hasAnyText = true;
                }
                $rowCells[] = $val;
            }
            if ($hasAnyText) {
                $rows[] = $rowCells;
            }
        }

        return [
            'columns' => $columns,
            'rows' => $rows,
        ];
    }

    private static function sanitizeChildren(DOMNode $parent, DOMDocument $dom): void
    {
        $children = [];
        foreach ($parent->childNodes as $child) {
            $children[] = $child;
        }

        foreach ($children as $child) {
            if (! $child instanceof DOMElement) {
                continue;
            }

            $tag = strtolower($child->tagName);

            if (in_array($tag, self::DROP_WITH_CONTENT_TAGS, true)) {
                $parent->removeChild($child);
                continue;
            }

            // Convert Chrome/contentEditable <div> wrappers into <p> cleanly
            if ($tag === 'div') {
                self::sanitizeChildren($child, $dom);
                $p = $dom->createElement('p');
                while ($child->firstChild !== null) {
                    $p->appendChild($child->firstChild);
                }
                $parent->replaceChild($p, $child);
                continue;
            }

            if (! in_array($tag, self::ALLOWED_TAGS, true)) {
                self::sanitizeChildren($child, $dom);
                while ($child->firstChild !== null) {
                    $parent->insertBefore($child->firstChild, $child);
                }
                $parent->removeChild($child);
                continue;
            }

            // Strip all HTML attributes to neutralize inline XSS/styles
            while ($child->attributes->length > 0) {
                $attr = $child->attributes->item(0);
                if ($attr !== null) {
                    $child->removeAttributeNode($attr);
                }
            }

            self::sanitizeChildren($child, $dom);
        }
    }
}
