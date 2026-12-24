<?php

declare(strict_types=1);

namespace App\DomainMail\Services;

use DOMDocument;
use DOMElement;
use DOMNode;

final class EmailHtmlSanitizer
{
    private const MAX_INPUT_BYTES = 524_288;

    /**
     * @var list<string>
     */
    private const ALLOWED_TAGS = [
        'p', 'br', 'b', 'strong', 'i', 'em', 'u', 's', 'strike',
        'h1', 'h2', 'h3', 'h4', 'h5', 'h6',
        'ul', 'ol', 'li', 'blockquote', 'hr', 'pre', 'code',
        'span', 'div', 'a', 'img',
        'table', 'thead', 'tbody', 'tfoot', 'tr', 'th', 'td',
    ];

    /**
     * @var list<string>
     */
    private const DROP_WITH_CONTENT_TAGS = [
        'script', 'style', 'iframe', 'frame', 'frameset',
        'object', 'embed', 'applet', 'svg', 'math',
        'link', 'meta', 'base', 'form', 'input', 'textarea',
        'button', 'select', 'option', 'noscript', 'template',
    ];

    /**
     * Sanitize untrusted inbound HTML email safely for sandboxed iframe display.
     * External images are rewritten to `data-blocked-src` so tracking pixels never auto-load.
     *
     * @return array{html: string, has_remote_images: bool}
     */
    public static function sanitize(?string $html): array
    {
        $raw = trim((string) ($html ?? ''));
        if ($raw === '') {
            return ['html' => '', 'has_remote_images' => false];
        }

        // Guard DOMDocument against oversized HTML DoS payloads (512 KB cap).
        if (strlen($raw) > self::MAX_INPUT_BYTES) {
            $truncated = substr($raw, 0, self::MAX_INPUT_BYTES);
            $safePlain = self::plainTextToHtml(self::toPlainText($truncated));

            return [
                'html' => $safePlain.'<p><em>[Email truncated for security — exceeded 512 KB HTML limit.]</em></p>',
                'has_remote_images' => false,
            ];
        }

        if (preg_match('/<[a-zA-Z][^>]*>/', $raw) !== 1) {
            return [
                'html' => self::plainTextToHtml($raw),
                'has_remote_images' => false,
            ];
        }

        $hasRemoteImages = false;
        $prevErrors = libxml_use_internal_errors(true);

        try {
            $dom = new DOMDocument('1.0', 'UTF-8');
            $wrapped = '<!DOCTYPE html><html><head><meta http-equiv="Content-Type" content="text/html; charset=utf-8"/></head><body><div id="__mail_root__">'.$raw.'</div></body></html>';
            $dom->loadHTML($wrapped, LIBXML_HTML_NOIMPLIED | LIBXML_HTML_NODEFDTD | LIBXML_NONET);

            $root = $dom->getElementById('__mail_root__');
            if (! $root instanceof DOMElement) {
                return [
                    'html' => self::plainTextToHtml(strip_tags($raw)),
                    'has_remote_images' => false,
                ];
            }

            self::sanitizeNode($root, $dom, $hasRemoteImages);

            $out = '';
            foreach ($root->childNodes as $child) {
                $out .= $dom->saveHTML($child);
            }

            return [
                'html' => trim($out),
                'has_remote_images' => $hasRemoteImages,
            ];
        } finally {
            libxml_clear_errors();
            libxml_use_internal_errors($prevErrors);
        }
    }

    public static function plainTextToHtml(string $plain): string
    {
        $normalized = str_replace(["\r\n", "\r"], "\n", trim($plain));
        if ($normalized === '') {
            return '';
        }

        $paragraphs = preg_split("/\n{2,}/", $normalized) ?: [];
        $out = [];
        foreach ($paragraphs as $p) {
            $escaped = htmlspecialchars(trim($p), ENT_QUOTES | ENT_HTML5, 'UTF-8');
            if ($escaped === '') {
                continue;
            }
            $linked = preg_replace(
                '~(https?://[^\s<>"\']+)~i',
                '<a href="$1" target="_blank" rel="noopener noreferrer nofollow">$1</a>',
                $escaped,
            ) ?? $escaped;
            $out[] = '<p>'.str_replace("\n", '<br>', $linked).'</p>';
        }

        return implode("\n", $out);
    }

    public static function toPlainText(?string $htmlOrText): string
    {
        $raw = trim((string) ($htmlOrText ?? ''));
        if ($raw === '') {
            return '';
        }

        $cleaned = preg_replace([
            '/<\s*(script|style|head)[^>]*>.*?<\s*\/\s*\1\s*>/is',
            '/<\s*br\s*\/?>/i',
            '/<\s*\/\s*(p|div|tr|h[1-6]|blockquote)\s*>/i',
            '/<\s*li[^>]*>/i',
            '/<\s*\/\s*li\s*>/i',
            '/<\s*hr\s*\/?>/i',
        ], [
            '',
            "\n",
            "\n\n",
            '- ',
            "\n",
            "\n---\n",
        ], $raw) ?? $raw;

        $text = html_entity_decode(strip_tags($cleaned), ENT_QUOTES | ENT_HTML5, 'UTF-8');
        $text = str_replace(["\r\n", "\r"], "\n", $text);
        $text = preg_replace("/[ \t]+\n/", "\n", $text) ?? $text;
        $text = preg_replace("/\n{3,}/", "\n\n", $text) ?? $text;

        return trim($text);
    }

    private static function sanitizeNode(DOMNode $parent, DOMDocument $dom, bool &$hasRemoteImages): void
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

            if (! in_array($tag, self::ALLOWED_TAGS, true)) {
                self::sanitizeNode($child, $dom, $hasRemoteImages);
                while ($child->firstChild !== null) {
                    $parent->insertBefore($child->firstChild, $child);
                }
                $parent->removeChild($child);

                continue;
            }

            self::sanitizeAttributes($child, $tag, $hasRemoteImages);
            self::sanitizeNode($child, $dom, $hasRemoteImages);
        }
    }

    private static function sanitizeAttributes(DOMElement $el, string $tag, bool &$hasRemoteImages): void
    {
        $keep = [];

        if ($tag === 'a') {
            $safeHref = self::sanitizeLinkUrl($el->getAttribute('href'));
            if ($safeHref !== null) {
                $keep['href'] = $safeHref;
                $keep['target'] = '_blank';
                $keep['rel'] = 'noopener noreferrer nofollow';
            }
            $title = trim($el->getAttribute('title'));
            if ($title !== '') {
                $keep['title'] = mb_substr($title, 0, 200);
            }
        } elseif ($tag === 'img') {
            $src = trim($el->getAttribute('src'));
            $alt = trim($el->getAttribute('alt'));
            if ($alt !== '') {
                $keep['alt'] = mb_substr($alt, 0, 200);
            }
            if (preg_match('/^https?:\/\//i', $src) === 1) {
                $keep['data-blocked-src'] = $src;
                $hasRemoteImages = true;
            } elseif (preg_match('/^data:image\/(?:png|jpeg|jpg|gif|webp);base64,/i', $src) === 1 && strlen($src) <= 500000) {
                $keep['src'] = $src;
            }
        } elseif ($tag === 'td' || $tag === 'th') {
            foreach (['colspan', 'rowspan'] as $spanAttr) {
                $val = trim($el->getAttribute($spanAttr));
                if ($val !== '' && ctype_digit($val) && (int) $val >= 1 && (int) $val <= 20) {
                    $keep[$spanAttr] = $val;
                }
            }
        }

        // Remove every original attribute (kills onclick/onerror/style expressions/id/class hijacks)
        while ($el->attributes->length > 0) {
            $attr = $el->attributes->item(0);
            if ($attr !== null) {
                $el->removeAttributeNode($attr);
            }
        }

        foreach ($keep as $name => $val) {
            $el->setAttribute($name, $val);
        }
    }

    private static function sanitizeLinkUrl(string $url): ?string
    {
        $trimmed = trim($url);
        if ($trimmed === '') {
            return null;
        }
        $decoded = trim(html_entity_decode($trimmed, ENT_QUOTES | ENT_HTML5, 'UTF-8'));
        $cleaned = preg_replace('/[\x00-\x20\x7f]+/', '', $decoded) ?? '';

        if (preg_match('/^(?:https?:\/\/|mailto:|tel:)/i', $cleaned) !== 1) {
            return null;
        }

        return $cleaned;
    }
}
