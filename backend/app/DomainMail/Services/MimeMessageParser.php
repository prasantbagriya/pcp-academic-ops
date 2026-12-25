<?php

declare(strict_types=1);

namespace App\DomainMail\Services;

use Carbon\Carbon;

final class MimeMessageParser
{
    /**
     * Parse a raw RFC 2822 / MIME email message into structured metadata, text/html bodies, and attachments.
     *
     * @return array{
     *     message_id: string|null,
     *     in_reply_to: string|null,
     *     references: string|null,
     *     subject: string,
     *     from_email: string|null,
     *     from_name: string|null,
     *     to: list<array{email: string, name: string|null}>,
     *     cc: list<array{email: string, name: string|null}>,
     *     sent_at: Carbon,
     *     body_text: string,
     *     body_html: string,
     *     attachments: list<array{name: string, mime: string, content: string, size: int}>,
     * }
     */
    public function parse(string $rawMessage): array
    {
        $normalized = str_replace(["\r\n", "\r"], "\n", $rawMessage);
        [$rawHeaders, $rawBody] = $this->splitHeadersAndBody($normalized);
        $headers = $this->parseHeaders($rawHeaders);

        $fromList = $this->parseAddressList($headers['from'] ?? '');
        $from = $fromList[0] ?? ['email' => null, 'name' => null];
        $subject = trim($this->decodeMimeHeader($headers['subject'] ?? ''));

        $sentAt = $this->parseDate($headers['date'] ?? null);

        $textParts = [];
        $htmlParts = [];
        $attachments = [];

        $this->extractParts($headers, $rawBody, $textParts, $htmlParts, $attachments);

        $bodyText = trim(implode("\n\n", array_filter(array_map('trim', $textParts))));
        $bodyHtml = trim(implode("\n", array_filter(array_map('trim', $htmlParts))));

        if ($bodyText === '' && $bodyHtml !== '') {
            $bodyText = EmailHtmlSanitizer::toPlainText($bodyHtml);
        }

        $msgId = $this->cleanMessageId($headers['message-id'] ?? null);
        $inReplyTo = $this->cleanMessageId($headers['in-reply-to'] ?? null);
        $references = trim((string) ($headers['references'] ?? '')) ?: null;

        return [
            'message_id' => $msgId,
            'in_reply_to' => $inReplyTo,
            'references' => $references !== null ? mb_substr($references, 0, 2000) : null,
            'subject' => $subject !== '' ? mb_substr($subject, 0, 300) : '(No Subject)',
            'from_email' => $from['email'],
            'from_name' => $from['name'],
            'to' => $this->parseAddressList($headers['to'] ?? ''),
            'cc' => $this->parseAddressList($headers['cc'] ?? ''),
            'sent_at' => $sentAt,
            'body_text' => $bodyText,
            'body_html' => $bodyHtml,
            'attachments' => $attachments,
        ];
    }

    /**
     * Normalize subject line for thread grouping (strips Re:, Fwd:, FW:, etc.).
     */
    public static function normalizeSubject(string $subject): string
    {
        $clean = trim($subject);
        while (preg_match('/^(?:re|fwd|fw)\s*(?:\[\d+\])?\s*:\s*/i', $clean) === 1) {
            $clean = trim((string) preg_replace('/^(?:re|fwd|fw)\s*(?:\[\d+\])?\s*:\s*/i', '', $clean));
        }

        return mb_strtolower(mb_substr($clean !== '' ? $clean : '(no subject)', 0, 300));
    }

    /**
     * @param  array<string, string>  $headers
     * @param  list<string>  $textParts
     * @param  list<string>  $htmlParts
     * @param  list<array{name: string, mime: string, content: string, size: int}>  $attachments
     */
    private function extractParts(
        array $headers,
        string $body,
        array &$textParts,
        array &$htmlParts,
        array &$attachments,
        int $depth = 0,
    ): void {
        if ($depth > 12) {
            return;
        }

        $contentTypeHeader = $headers['content-type'] ?? 'text/plain; charset=utf-8';
        $ctParsed = $this->parseParameterizedHeader($contentTypeHeader);
        $mime = strtolower($ctParsed['value'] ?: 'text/plain');
        $charset = (string) ($ctParsed['params']['charset'] ?? 'UTF-8');

        $dispositionHeader = $headers['content-disposition'] ?? '';
        $dispParsed = $this->parseParameterizedHeader($dispositionHeader);
        $disposition = strtolower($dispParsed['value']);

        $transferEncoding = strtolower(trim($headers['content-transfer-encoding'] ?? '7bit'));

        if (str_starts_with($mime, 'multipart/')) {
            $boundary = (string) ($ctParsed['params']['boundary'] ?? '');
            if ($boundary === '') {
                return;
            }
            $delim = '--'.$boundary;
            $chunks = explode($delim, $body);
            // Skip preamble (index 0)
            for ($i = 1, $n = count($chunks); $i < $n; $i++) {
                $chunk = $chunks[$i];
                if (str_starts_with($chunk, '--')) {
                    break; // closing boundary
                }
                $chunk = ltrim($chunk, "\n");
                if ($chunk === '') {
                    continue;
                }
                $chunk = rtrim($chunk, "\n");
                [$partRawHeaders, $partBody] = $this->splitHeadersAndBody($chunk);
                $partHeaders = $this->parseHeaders($partRawHeaders);
                $this->extractParts($partHeaders, $partBody, $textParts, $htmlParts, $attachments, $depth + 1);
            }

            return;
        }

        $decodedBytes = $this->decodeTransfer($body, $transferEncoding);
        $filename = $dispParsed['params']['filename']
            ?? $ctParsed['params']['name']
            ?? null;

        if ($filename !== null) {
            $filename = $this->sanitizeFilename($this->decodeMimeHeader($filename));
        }

        $isAttachment = $disposition === 'attachment'
            || ($filename !== null && $mime !== 'text/plain' && $mime !== 'text/html');

        if ($isAttachment) {
            $maxAttachments = 25;
            $maxTotalAttachmentBytes = 40 * 1024 * 1024;
            $currentTotalBytes = 0;
            foreach ($attachments as $existingAtt) {
                $currentTotalBytes += (int) ($existingAtt['size'] ?? 0);
            }
            $size = strlen($decodedBytes);
            if (count($attachments) >= $maxAttachments || ($currentTotalBytes + $size) > $maxTotalAttachmentBytes) {
                return;
            }

            $safeName = ($filename !== null && $filename !== '') ? $filename : 'attachment.bin';
            $attachments[] = [
                'name' => $safeName,
                'mime' => $mime !== '' ? mb_substr($mime, 0, 120) : 'application/octet-stream',
                'content' => $decodedBytes,
                'size' => $size,
            ];

            return;
        }

        if ($mime === 'text/plain') {
            $textParts[] = $this->toUtf8($decodedBytes, $charset);
        } elseif ($mime === 'text/html') {
            $htmlParts[] = $this->toUtf8($decodedBytes, $charset);
        } elseif ($disposition === 'inline' && $filename !== null) {
            $maxAttachments = 25;
            $maxTotalAttachmentBytes = 40 * 1024 * 1024;
            $currentTotalBytes = 0;
            foreach ($attachments as $existingAtt) {
                $currentTotalBytes += (int) ($existingAtt['size'] ?? 0);
            }
            $size = strlen($decodedBytes);
            if (count($attachments) >= $maxAttachments || ($currentTotalBytes + $size) > $maxTotalAttachmentBytes) {
                return;
            }
            $attachments[] = [
                'name' => $filename,
                'mime' => $mime !== '' ? mb_substr($mime, 0, 120) : 'application/octet-stream',
                'content' => $decodedBytes,
                'size' => $size,
            ];
        }
    }

    /**
     * @return array{0: string, 1: string}
     */
    private function splitHeadersAndBody(string $normalized): array
    {
        $pos = strpos($normalized, "\n\n");
        if ($pos === false) {
            return [$normalized, ''];
        }

        return [substr($normalized, 0, $pos), substr($normalized, $pos + 2)];
    }

    /**
     * @return array<string, string>
     */
    private function parseHeaders(string $rawHeaders): array
    {
        $lines = explode("\n", $rawHeaders);
        $unfolded = [];
        foreach ($lines as $line) {
            if (($line !== '' && ($line[0] === ' ' || $line[0] === "\t")) && $unfolded !== []) {
                $unfolded[count($unfolded) - 1] .= ' '.trim($line);
            } else {
                $unfolded[] = $line;
            }
        }

        $headers = [];
        foreach ($unfolded as $line) {
            $colon = strpos($line, ':');
            if ($colon === false) {
                continue;
            }
            $name = strtolower(trim(substr($line, 0, $colon)));
            $value = trim(substr($line, $colon + 1));
            if ($name === '') {
                continue;
            }
            if (isset($headers[$name]) && $name === 'references') {
                $headers[$name] .= ' '.$value;
            } elseif (! isset($headers[$name])) {
                $headers[$name] = $value;
            }
        }

        return $headers;
    }

    /**
     * @return array{value: string, params: array<string, string>}
     */
    private function parseParameterizedHeader(string $header): array
    {
        $parts = preg_split('/;(?=(?:[^"]*"[^"]*")*[^"]*$)/', $header) ?: [$header];
        $value = trim((string) array_shift($parts));
        $params = [];

        foreach ($parts as $part) {
            $eq = strpos($part, '=');
            if ($eq === false) {
                continue;
            }
            $k = strtolower(trim(substr($part, 0, $eq)));
            $v = trim(substr($part, $eq + 1));
            if (strlen($v) >= 2 && $v[0] === '"' && $v[strlen($v) - 1] === '"') {
                $v = stripcslashes(substr($v, 1, -1));
            }
            // Handle RFC 2231 filename*=UTF-8''...
            if (str_ends_with($k, '*')) {
                $baseKey = rtrim($k, '*');
                if (preg_match("/^[^']*'[^']*'(.*)$/", $v, $m) === 1) {
                    $params[$baseKey] = rawurldecode($m[1]);

                    continue;
                }
            }
            if ($k !== '' && ! isset($params[$k])) {
                $params[$k] = $v;
            }
        }

        return ['value' => $value, 'params' => $params];
    }

    private function decodeTransfer(string $body, string $encoding): string
    {
        return match ($encoding) {
            'base64' => (string) (base64_decode(preg_replace('/\s+/', '', $body) ?? '', true) ?: base64_decode($body, false)),
            'quoted-printable' => quoted_printable_decode(str_replace("\n", "\r\n", $body)),
            default => $body,
        };
    }

    public function decodeMimeHeader(string $value): string
    {
        if ($value === '' || ! str_contains($value, '=?')) {
            return $value;
        }

        $decoded = preg_replace_callback(
            '/=\?([^?]+)\?([BbQq])\?([^?]*)\?=/',
            function (array $m): string {
                $charset = $m[1];
                $encoding = strtoupper($m[2]);
                $text = $m[3];
                if ($encoding === 'B') {
                    $raw = base64_decode($text, true);
                    $bytes = $raw !== false ? $raw : $text;
                } else {
                    $bytes = quoted_printable_decode(str_replace('_', ' ', $text));
                }

                return $this->toUtf8($bytes, $charset);
            },
            $value,
        );

        return $decoded ?? $value;
    }

    private function toUtf8(string $bytes, string $charset): string
    {
        $cs = strtoupper(trim($charset, " \t\n\r\0\x0B\"'"));
        if ($cs === '' || $cs === 'UTF-8' || $cs === 'UTF8' || $cs === 'US-ASCII' || $cs === 'ASCII') {
            return mb_check_encoding($bytes, 'UTF-8') ? $bytes : mb_convert_encoding($bytes, 'UTF-8', 'ISO-8859-1');
        }

        try {
            $converted = @iconv($cs, 'UTF-8//IGNORE', $bytes);
            if ($converted !== false) {
                return $converted;
            }
        } catch (\Throwable) {
            // fallback below
        }

        $mb = @mb_convert_encoding($bytes, 'UTF-8', $cs);

        return is_string($mb) ? $mb : mb_convert_encoding($bytes, 'UTF-8', 'ISO-8859-1');
    }

    /**
     * @return list<array{email: string, name: string|null}>
     */
    private function parseAddressList(string $raw): array
    {
        if (trim($raw) === '') {
            return [];
        }

        $parts = preg_split('/,(?=(?:[^"]*"[^"]*")*[^"]*$)/', $raw) ?: [$raw];
        $list = [];
        foreach ($parts as $part) {
            $item = trim($part);
            if ($item === '') {
                continue;
            }
            $name = null;
            $email = null;

            if (preg_match('/^(.*?)<([^>]+)>$/', $item, $m) === 1) {
                $rawName = trim($m[1], " \t\"'");
                $name = $rawName !== '' ? mb_substr(trim($this->decodeMimeHeader($rawName)), 0, 140) : null;
                $email = strtolower(trim($m[2]));
            } elseif (filter_var($item, FILTER_VALIDATE_EMAIL)) {
                $email = strtolower($item);
            }

            if ($email !== null && filter_var($email, FILTER_VALIDATE_EMAIL)) {
                $list[] = ['email' => $email, 'name' => $name];
            }
        }

        return $list;
    }

    private function cleanMessageId(?string $value): ?string
    {
        if ($value === null) {
            return null;
        }
        $clean = trim($value);
        if ($clean === '') {
            return null;
        }
        if (preg_match('/<([^>]+)>/', $clean, $m) === 1) {
            return mb_substr(trim($m[1]), 0, 250);
        }

        return mb_substr(trim($clean, '<> '), 0, 250) ?: null;
    }

    private function parseDate(?string $dateHeader): Carbon
    {
        if ($dateHeader !== null && trim($dateHeader) !== '') {
            try {
                return Carbon::parse($dateHeader)->setTimezone('Asia/Kolkata');
            } catch (\Throwable) {
                // fallback
            }
        }

        return now('Asia/Kolkata');
    }

    private function sanitizeFilename(string $name): string
    {
        $base = basename(str_replace(['\\', '/'], '/', $name));
        $clean = preg_replace('/[^\pL\pN._ -]+/u', '_', $base) ?? 'attachment';
        $clean = trim($clean, ". \t\n\r\0\x0B");

        return $clean !== '' ? mb_substr($clean, 0, 180) : 'attachment';
    }
}
