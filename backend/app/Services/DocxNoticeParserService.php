<?php

declare(strict_types=1);

namespace App\Services;

use App\Support\NoticeHtmlSanitizer;
use DOMDocument;
use DOMElement;
use DOMXPath;
use Illuminate\Http\UploadedFile;
use RuntimeException;
use ZipArchive;

final class DocxNoticeParserService
{
    private const MAX_XML_UNCOMPRESSED_BYTES = 10 * 1024 * 1024;

    private const MAX_TOTAL_UNCOMPRESSED_BYTES = 25 * 1024 * 1024;

    private const MAX_ARCHIVE_ENTRIES = 500;

    private const MAX_COMPRESSION_RATIO = 100.0;

    /**
     * Extract clean subject, salutation, reference prefix, formatted HTML body,
     * structured tables, and signatory lines from an uploaded .docx notice letter.
     *
     * @return array{
     *   name: string,
     *   category: string,
     *   custom_type_label: string|null,
     *   severity: string,
     *   reference_prefix: string,
     *   reference_no: string|null,
     *   default_subject: string,
     *   default_salutation: string,
     *   body_html: string,
     *   structured_table_json: array{columns: list<string>, rows: list<list<string>>}|null,
     *   default_action_note: string|null,
     *   default_cc: string|null,
     *   default_signatory: string,
     *   default_designation: string,
     *   default_contact_line: string
     * }
     */
    public function parseUploadedFile(UploadedFile $file): array
    {
        $path = $file->getRealPath();
        if (! is_string($path) || $path === '' || ! is_file($path)) {
            throw new RuntimeException('Uploaded .docx file could not be read.');
        }

        $origName = pathinfo((string) $file->getClientOriginalName(), PATHINFO_FILENAME);
        $fallbackName = trim($origName) !== '' ? trim($origName) : 'Imported Custom Notice';

        $zip = new ZipArchive();
        if ($zip->open($path) !== true) {
            throw new RuntimeException('Invalid .docx archive. Upload a valid Microsoft Word (.docx) file.');
        }

        try {
            if ($zip->numFiles > self::MAX_ARCHIVE_ENTRIES) {
                throw new RuntimeException('Invalid .docx archive: too many embedded entries.');
            }

            $totalUncompressed = 0;
            for ($i = 0; $i < $zip->numFiles; $i++) {
                $entryStat = $zip->statIndex($i);
                if (! is_array($entryStat)) {
                    continue;
                }
                $entrySize = max(0, (int) ($entryStat['size'] ?? 0));
                $entryCompSize = max(0, (int) ($entryStat['comp_size'] ?? 0));
                $totalUncompressed += $entrySize;

                if ($totalUncompressed > self::MAX_TOTAL_UNCOMPRESSED_BYTES) {
                    throw new RuntimeException('Uploaded .docx file expands beyond the allowed safety limit.');
                }

                if ($entrySize > 1024 * 1024 && $entryCompSize > 0 && ($entrySize / $entryCompSize) > self::MAX_COMPRESSION_RATIO) {
                    throw new RuntimeException('Uploaded .docx file rejected due to abnormal compression ratio.');
                }
            }

            $docStat = $zip->statName('word/document.xml');
            if (! is_array($docStat)) {
                throw new RuntimeException('No readable document content found inside .docx file.');
            }

            if ((int) ($docStat['size'] ?? 0) > self::MAX_XML_UNCOMPRESSED_BYTES) {
                throw new RuntimeException('Uploaded .docx document XML exceeds the allowed size limit.');
            }

            $xmlContent = $zip->getFromName('word/document.xml', self::MAX_XML_UNCOMPRESSED_BYTES + 1);
        } finally {
            $zip->close();
        }

        if (! is_string($xmlContent) || trim($xmlContent) === '') {
            throw new RuntimeException('No readable document content found inside .docx file.');
        }

        if (strlen($xmlContent) > self::MAX_XML_UNCOMPRESSED_BYTES) {
            throw new RuntimeException('Uploaded .docx document XML exceeds the allowed size limit.');
        }

        if (preg_match('/<!(?:DOCTYPE|ENTITY)\b/i', $xmlContent) === 1) {
            throw new RuntimeException('Uploaded .docx XML contains disallowed DTD or entity declarations.');
        }

        $prev = libxml_use_internal_errors(true);
        try {
            $dom = new DOMDocument('1.0', 'UTF-8');
            if (! $dom->loadXML($xmlContent, LIBXML_NONET | LIBXML_NOERROR | LIBXML_NOWARNING) || $dom->doctype !== null) {
                throw new RuntimeException('Could not parse .docx XML content.');
            }
        } finally {
            libxml_clear_errors();
            libxml_use_internal_errors($prev);
        }

        $xp = new DOMXPath($dom);
        $xp->registerNamespace('w', 'http://schemas.openxmlformats.org/wordprocessingml/2006/main');
        $xp->registerNamespace('mc', 'http://schemas.openxmlformats.org/markup-compatibility/2006');

        $paragraphs = [];
        $parsedTable = null;
        $bodyNode = $xp->query('//w:body')->item(0);

        if ($bodyNode instanceof DOMElement) {
            $this->collectBodyContent($bodyNode, $xp, $paragraphs, $parsedTable);
        }

        $subject = $fallbackName;
        $salutation = 'Dear {{faculty_name}},';
        $refNo = null;
        $refPrefix = 'No./AHO/';
        $signatory = '{{issuer_name}}';
        $designation = 'Academic Head ({{campus_code}}) Campus';
        $contact = 'www.pcpsikar.com · pcpsikar@gmail.com · 9610-44-7938';

        $bodyParagraphs = [];
        $inToHeader = false;
        $inFooterBlock = false;

        foreach ($paragraphs as $rawLine) {
            $line = trim((string) preg_replace('/\s+/', ' ', $rawLine));
            if ($line === '') {
                continue;
            }

            if (preg_match('/^No\.\s*\/[A-Za-z0-9._-]+\/?/i', $line, $m)) {
                $refNo = $line;
                if (preg_match('/^(No\.\s*\/[A-Za-z0-9._-]+\/)/i', $line, $pm)) {
                    $refPrefix = str_replace(' ', '', $pm[1]);
                }
                $inFooterBlock = true;
                continue;
            }

            if (preg_match('/^Date\s*:/i', $line)) {
                $inFooterBlock = true;
                continue;
            }

            if (preg_match('/^(www\.|https?:\/\/|pcpsikar@|AHDEP\.|\+?\d{5,})/i', $line)) {
                if (str_contains(strtolower($line), 'pcpsikar') || str_contains($line, '+')) {
                    $contact = $line;
                }
                $inFooterBlock = true;
                continue;
            }

            if (preg_match('/^To\s*,?$/i', $line)) {
                $inToHeader = true;
                continue;
            }

            if (preg_match('/^Subject\s*:\s*(.+)$/i', $line, $sm)) {
                $subject = trim($sm[1]);
                $inToHeader = false;
                continue;
            }

            if ($inToHeader && preg_match('/^(Mr\.|Mrs\.|Ms\.|Dr\.|Educator|PCP,|Dept|Department)/i', $line)) {
                continue;
            }
            $inToHeader = false;

            if (preg_match('/^Dear\s+.+/i', $line)) {
                $salutation = str_ends_with($line, ',') ? $line : $line.',';
                continue;
            }

            if (preg_match('/^Best regards\s*,?/i', $line)) {
                $inFooterBlock = true;
                continue;
            }

            if ($inFooterBlock) {
                if (preg_match('/^(HOD|Academic Head)/i', $line)) {
                    $designation = $line;
                } elseif (preg_match('/^(Mr\.|Mrs\.|Ms\.|Dr\.)/i', $line) && $signatory === '{{issuer_name}}') {
                    $signatory = $line;
                }
                continue;
            }

            $bodyParagraphs[] = $line;
        }

        $bodyHtml = $bodyParagraphs !== []
            ? implode("\n", array_map(
                static fn (string $p): string => '<p>'.htmlspecialchars($p, ENT_QUOTES | ENT_HTML5, 'UTF-8').'</p>',
                $bodyParagraphs,
            ))
            : '<p>'.htmlspecialchars($fallbackName, ENT_QUOTES | ENT_HTML5, 'UTF-8').'</p>';

        $lowerSubj = strtolower($subject);
        $category = 'CUSTOM';
        $severity = 'INFO';
        $customLabel = 'Imported Format';

        if (str_contains($lowerSubj, 'missed') || str_contains($lowerSubj, 'absent')) {
            $category = 'COMPLAINT';
            $severity = 'URGENT';
            $customLabel = 'Absence / Missed';
        } elseif (str_contains($lowerSubj, 'correction')) {
            $category = 'COMPLAINT';
            $severity = 'WARNING';
            $customLabel = 'Paper Correction';
        } elseif (str_contains($lowerSubj, 'late') || str_contains($lowerSubj, 'uniform') || str_contains($lowerSubj, 'id card') || str_contains($lowerSubj, 'mobile')) {
            $category = 'COMPLIANCE_WARNING';
            $severity = 'WARNING';
            $customLabel = 'Compliance';
        } elseif (str_contains($lowerSubj, 'progress report') || str_contains($lowerSubj, 'dpr')) {
            $category = 'NOTICE';
            $severity = 'WARNING';
            $customLabel = 'DPR Reminder';
        }

        return [
            'name' => mb_substr($subject !== '' ? $subject : $fallbackName, 0, 140),
            'category' => $category,
            'custom_type_label' => $customLabel,
            'severity' => $severity,
            'reference_prefix' => $refPrefix,
            'reference_no' => $refNo,
            'default_subject' => mb_substr($subject, 0, 200),
            'default_salutation' => mb_substr($salutation, 0, 160),
            'body_html' => NoticeHtmlSanitizer::sanitize($bodyHtml),
            'structured_table_json' => $parsedTable,
            'default_action_note' => null,
            'default_cc' => 'Academic Head / HOD',
            'default_signatory' => mb_substr($signatory, 0, 160),
            'default_designation' => mb_substr($designation, 0, 160),
            'default_contact_line' => mb_substr($contact, 0, 220),
        ];
    }

    /**
     * @param  list<string>  $paragraphs
     * @param  array{columns: list<string>, rows: list<list<string>>}|null  $parsedTable
     */
    private function collectBodyContent(
        DOMElement $bodyNode,
        DOMXPath $xp,
        array &$paragraphs,
        ?array &$parsedTable,
    ): void {
        foreach ($bodyNode->childNodes as $child) {
            if (! $child instanceof DOMElement) {
                continue;
            }

            if ($child->localName === 'tbl' && $parsedTable === null) {
                $rowsData = [];
                foreach ($xp->query('.//w:tr', $child) as $tr) {
                    $cells = [];
                    foreach ($xp->query('./w:tc', $tr) as $tc) {
                        $texts = [];
                        foreach ($xp->query('.//w:t[not(ancestor::mc:Fallback)]', $tc) as $t) {
                            $texts[] = $t->textContent;
                        }
                        $cells[] = trim(implode('', $texts));
                    }
                    if (array_filter($cells, static fn (string $v): bool => $v !== '') !== []) {
                        $rowsData[] = $cells;
                    }
                }
                if (count($rowsData) >= 2) {
                    $parsedTable = NoticeHtmlSanitizer::sanitizeStructuredTable([
                        'columns' => $rowsData[0],
                        'rows' => array_slice($rowsData, 1),
                    ]);
                }
                continue;
            }

            if ($child->localName === 'p') {
                // Capture direct paragraph runs (excluding nested fallback boxes so paragraphs aren't duplicated)
                $texts = [];
                foreach ($xp->query('.//w:t[not(ancestor::mc:Fallback) and not(ancestor::w:txbxContent)]', $child) as $t) {
                    $texts[] = $t->textContent;
                }
                $line = trim(implode('', $texts));
                if ($line !== '') {
                    $paragraphs[] = $line;
                }

                // Also inspect any textboxes anchored inside this paragraph for letterhead ref/contact/body lines
                foreach ($xp->query('.//w:txbxContent[not(ancestor::mc:Fallback)]//w:p', $child) as $tbPara) {
                    $tbTexts = [];
                    foreach ($xp->query('.//w:t', $tbPara) as $t) {
                        $tbTexts[] = $t->textContent;
                    }
                    $tbLine = trim(implode('', $tbTexts));
                    if ($tbLine !== '') {
                        $paragraphs[] = $tbLine;
                    }
                }
            }
        }
    }
}
