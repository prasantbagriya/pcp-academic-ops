<?php

declare(strict_types=1);

namespace App\DomainMail\Services;

use RuntimeException;

/**
 * Pure-PHP TLS IMAP4rev1 socket client.
 * Works on PHP 8.4+ without requiring the removed `ext-imap` C extension.
 */
final class ImapSocketClient
{
    /** @var resource|null */
    private $stream = null;

    private int $tagCounter = 0;

    private string $selectedMailbox = '';

    private bool $supportsMove = false;

    public function __destruct()
    {
        $this->disconnect();
    }

    public function connect(
        string $host,
        int $port,
        string $username,
        string $password,
        string $encryption = 'ssl',
        bool $verifySsl = true,
        int $timeout = 15,
    ): void {
        $this->disconnect();

        $isLocalHost = in_array(strtolower(trim($host, '[]')), ['127.0.0.1', 'localhost', '::1'], true);
        $enc = strtolower(trim($encryption));
        if (app()->environment('production') && ! $isLocalHost) {
            if ($enc !== 'ssl') {
                $enc = 'ssl';
            }
            $verifySsl = true;
        }

        $transport = $enc === 'ssl' ? 'ssl://' : 'tcp://';
        $context = stream_context_create([
            'ssl' => [
                'verify_peer' => $verifySsl,
                'verify_peer_name' => $verifySsl,
                'allow_self_signed' => ! $verifySsl,
            ],
        ]);

        $errno = 0;
        $errstr = '';
        $stream = @stream_socket_client(
            "{$transport}{$host}:{$port}",
            $errno,
            $errstr,
            $timeout,
            STREAM_CLIENT_CONNECT,
            $context,
        );

        if (! is_resource($stream)) {
            throw new RuntimeException("IMAP connection failed ({$host}:{$port}): {$errstr} [{$errno}]");
        }

        stream_set_timeout($stream, $timeout);
        $this->stream = $stream;

        $greeting = $this->readLine();
        if (! str_starts_with(strtoupper($greeting), '* OK')) {
            $this->disconnect();
            throw new RuntimeException("Unexpected IMAP greeting: {$greeting}");
        }

        // Check capabilities (e.g. MOVE extension)
        $capRes = $this->command('CAPABILITY');
        foreach ($capRes['untagged'] as $line) {
            if (stripos($line, ' MOVE') !== false || str_ends_with(strtoupper($line), ' MOVE')) {
                $this->supportsMove = true;
            }
        }

        $loginRes = $this->command('LOGIN '.$this->quote($username).' '.$this->quote($password));
        if (! $loginRes['ok']) {
            $statusUpper = strtoupper($loginRes['status_line']);
            $this->disconnect();
            if (str_contains($statusUpper, 'UNAVAILABLE') || str_contains($statusUpper, 'TEMPORARY AUTHENTICATION')) {
                throw new RuntimeException('Mail server rejected login temporarily (mailbox login may be suspended in cPanel or rate-limited). Resume login in Email Accounts (/mail-admin) and retry.');
            }
            throw new RuntimeException('IMAP authentication failed. Check mailbox email or password.');
        }
    }

    public function disconnect(): void
    {
        if (is_resource($this->stream)) {
            try {
                fwrite($this->stream, $this->nextTag()." LOGOUT\r\n");
            } catch (\Throwable) {
                // ignore
            }
            @fclose($this->stream);
        }
        $this->stream = null;
        $this->selectedMailbox = '';
    }

    /**
     * @return list<array{name: string, label: string, flags: list<string>}>
     */
    public function listFolders(): array
    {
        $res = $this->command('LIST "" "*"');
        if (! $res['ok']) {
            return [['name' => 'INBOX', 'label' => 'Inbox', 'flags' => []]];
        }

        $folders = [];
        foreach ($res['untagged'] as $line) {
            if (preg_match('/^\*\s+LIST\s+\(([^)]*)\)\s+(?:"[^"]*"|NIL)\s+(.+)$/i', trim($line), $m) !== 1) {
                continue;
            }
            $flagsRaw = trim($m[1]);
            $flags = $flagsRaw !== '' ? preg_split('/\s+/', $flagsRaw) ?: [] : [];
            $name = $this->unquote(trim($m[2]));
            if ($name === '' || in_array('\\Noselect', $flags, true)) {
                continue;
            }

            $folders[] = [
                'name' => $name,
                'label' => $this->friendlyFolderLabel($name),
                'flags' => $flags,
            ];
        }

        if ($folders === []) {
            return [['name' => 'INBOX', 'label' => 'Inbox', 'flags' => []]];
        }

        usort($folders, static function (array $a, array $b): int {
            $order = ['INBOX' => 0, 'Sent' => 1, 'Drafts' => 2, 'Archive' => 3, 'Spam' => 4, 'Trash' => 5];
            $ao = $order[$a['label']] ?? 9;
            $bo = $order[$b['label']] ?? 9;

            return $ao <=> $bo ?: strcmp($a['label'], $b['label']);
        });

        return $folders;
    }

    /**
     * @return array{exists: int, uidnext: int, unseen: int}
     */
    public function selectFolder(string $folder, bool $readOnly = true): array
    {
        $cmd = ($readOnly ? 'EXAMINE ' : 'SELECT ').$this->quote($folder);
        $res = $this->command($cmd);
        if (! $res['ok']) {
            throw new RuntimeException("Unable to open IMAP folder '{$folder}': {$res['status_line']}");
        }

        $this->selectedMailbox = $folder;
        $exists = 0;
        $uidNext = 0;
        $unseen = 0;

        foreach ($res['untagged'] as $line) {
            if (preg_match('/^\*\s+(\d+)\s+EXISTS\b/i', $line, $m) === 1) {
                $exists = (int) $m[1];
            } elseif (preg_match('/\[UIDNEXT\s+(\d+)\]/i', $line, $m) === 1) {
                $uidNext = (int) $m[1];
            } elseif (preg_match('/\[UNSEEN\s+(\d+)\]/i', $line, $m) === 1) {
                $unseen = (int) $m[1];
            }
        }

        return [
            'exists' => $exists,
            'uidnext' => $uidNext,
            'unseen' => $unseen,
        ];
    }

    /**
     * @return list<int>
     */
    public function searchUids(string $criteria = 'ALL'): array
    {
        $clean = trim($criteria) !== '' ? trim($criteria) : 'ALL';
        $res = $this->command("UID SEARCH {$clean}");
        if (! $res['ok']) {
            return [];
        }

        $uids = [];
        foreach ($res['untagged'] as $line) {
            if (preg_match('/^\*\s+SEARCH\b(.*)$/i', trim($line), $m) === 1) {
                $parts = preg_split('/\s+/', trim($m[1])) ?: [];
                foreach ($parts as $p) {
                    if (ctype_digit($p) && (int) $p > 0) {
                        $uids[] = (int) $p;
                    }
                }
            }
        }

        $uids = array_values(array_unique($uids));
        sort($uids);

        return $uids;
    }

    /**
     * Fetch header previews + flags for a batch of UIDs without marking them as read.
     *
     * @param  list<int>  $uids
     * @return list<array{uid: int, flags: list<string>, size: int, header_raw: string}>
     */
    public function fetchHeaders(array $uids): array
    {
        $cleanUids = array_values(array_filter(array_map('intval', $uids), static fn (int $u): bool => $u > 0));
        if ($cleanUids === []) {
            return [];
        }

        $uidSet = implode(',', $cleanUids);
        $res = $this->command("UID FETCH {$uidSet} (UID FLAGS RFC822.SIZE BODY.PEEK[HEADER.FIELDS (FROM TO CC SUBJECT DATE MESSAGE-ID IN-REPLY-TO REFERENCES CONTENT-TYPE)])");
        if (! $res['ok']) {
            return [];
        }

        $messages = [];
        foreach ($res['fetch_items'] as $item) {
            $meta = $item['meta'];
            if (preg_match('/\bUID\s+(\d+)/i', $meta, $m) !== 1) {
                continue;
            }
            $uid = (int) $m[1];
            $flags = [];
            if (preg_match('/\bFLAGS\s+\(([^)]*)\)/i', $meta, $fm) === 1) {
                $rawFlags = trim($fm[1]);
                $flags = $rawFlags !== '' ? preg_split('/\s+/', $rawFlags) ?: [] : [];
            }
            $size = 0;
            if (preg_match('/\bRFC822\.SIZE\s+(\d+)/i', $meta, $sm) === 1) {
                $size = (int) $sm[1];
            }

            $messages[] = [
                'uid' => $uid,
                'flags' => $flags,
                'size' => $size,
                'header_raw' => $item['literal'] ?? '',
            ];
        }

        return $messages;
    }

    /**
     * Fetch complete RFC 822 message bytes for a single UID (using BODY.PEEK[] so \Seen is unchanged unless asked).
     *
     * @return array{uid: int, flags: list<string>, raw: string}|null
     */
    public function fetchFullMessage(int $uid): ?array
    {
        if ($uid <= 0) {
            return null;
        }

        $res = $this->command("UID FETCH {$uid} (UID FLAGS BODY.PEEK[])");
        if (! $res['ok'] || $res['fetch_items'] === []) {
            return null;
        }

        $item = $res['fetch_items'][0];
        $flags = [];
        if (preg_match('/\bFLAGS\s+\(([^)]*)\)/i', $item['meta'], $fm) === 1) {
            $rawFlags = trim($fm[1]);
            $flags = $rawFlags !== '' ? preg_split('/\s+/', $rawFlags) ?: [] : [];
        }

        return [
            'uid' => $uid,
            'flags' => $flags,
            'raw' => $item['literal'] ?? '',
        ];
    }

    public function setFlag(int $uid, string $flag, bool $add = true): bool
    {
        if ($uid <= 0 || ! in_array($flag, ['\\Seen', '\\Flagged', '\\Answered', '\\Deleted'], true)) {
            return false;
        }
        $op = $add ? '+FLAGS.SILENT' : '-FLAGS.SILENT';
        $res = $this->command("UID STORE {$uid} {$op} ({$flag})");

        return $res['ok'];
    }

    public function moveMessage(int $uid, string $destinationFolder): bool
    {
        if ($uid <= 0 || trim($destinationFolder) === '') {
            return false;
        }

        if ($this->supportsMove) {
            $res = $this->command("UID MOVE {$uid} ".$this->quote($destinationFolder));
            if ($res['ok']) {
                return true;
            }
        }

        // Fallback: UID COPY + flag \Deleted (without EXPUNGE so mail history stays recoverable on server)
        $copyRes = $this->command("UID COPY {$uid} ".$this->quote($destinationFolder));
        if (! $copyRes['ok']) {
            return false;
        }

        return $this->setFlag($uid, '\\Deleted', true);
    }

    public function appendMessage(string $folder, string $rawRfc822, array $flags = ['\\Seen']): bool
    {
        $this->ensureStream();
        $tag = $this->nextTag();
        $flagStr = $flags !== [] ? ' ('.implode(' ', $flags).')' : '';
        $normalized = str_replace("\n", "\r\n", str_replace(["\r\n", "\r"], "\n", $rawRfc822));
        $length = strlen($normalized);

        fwrite($this->stream, "{$tag} APPEND ".$this->quote($folder)."{$flagStr} {{$length}}\r\n");
        $cont = $this->readLine();
        if (! str_starts_with($cont, '+')) {
            return false;
        }

        fwrite($this->stream, $normalized."\r\n");
        $final = $this->readUntilTag($tag);

        return $final['ok'];
    }

    /**
     * Find matching remote folder name (handles INBOX.Sent vs Sent vs [Gmail]/Sent Mail).
     */
    public function resolveSpecialFolder(string $logical): ?string
    {
        $folders = $this->listFolders();
        $target = strtolower(trim($logical));

        foreach ($folders as $f) {
            if (strtolower($f['label']) === $target || strtolower($f['name']) === $target) {
                return $f['name'];
            }
        }

        foreach ($folders as $f) {
            $lower = strtolower($f['name']);
            if ($target === 'sent' && (str_contains($lower, 'sent') || in_array('\\Sent', $f['flags'], true))) {
                return $f['name'];
            }
            if ($target === 'archive' && (str_contains($lower, 'archive') || in_array('\\Archive', $f['flags'], true))) {
                return $f['name'];
            }
            if ($target === 'trash' && (str_contains($lower, 'trash') || str_contains($lower, 'bin') || in_array('\\Trash', $f['flags'], true))) {
                return $f['name'];
            }
            if ($target === 'drafts' && (str_contains($lower, 'draft') || in_array('\\Drafts', $f['flags'], true))) {
                return $f['name'];
            }
            if ($target === 'spam' && (str_contains($lower, 'junk') || str_contains($lower, 'spam') || in_array('\\Junk', $f['flags'], true))) {
                return $f['name'];
            }
        }

        return $target === 'inbox' ? 'INBOX' : null;
    }

    public function friendlyFolderLabel(string $name): string
    {
        $clean = preg_replace('~^INBOX[./]~i', '', $name) ?? $name;
        $lower = strtolower(trim($clean));

        return match (true) {
            $lower === 'inbox' => 'INBOX',
            str_contains($lower, 'sent') => 'Sent',
            str_contains($lower, 'draft') => 'Drafts',
            str_contains($lower, 'archive') => 'Archive',
            str_contains($lower, 'junk') || str_contains($lower, 'spam') => 'Spam',
            str_contains($lower, 'trash') || str_contains($lower, 'bin') => 'Trash',
            default => $clean,
        };
    }

    /**
     * @return array{ok: bool, status_line: string, untagged: list<string>, fetch_items: list<array{meta: string, literal: string|null}>}
     */
    private function command(string $cmd): array
    {
        $this->ensureStream();
        $tag = $this->nextTag();
        $payload = "{$tag} {$cmd}\r\n";
        $written = @fwrite($this->stream, $payload);
        if ($written === false || $written < strlen($payload)) {
            throw new RuntimeException('IMAP command write failed.');
        }

        return $this->readUntilTag($tag);
    }

    /**
     * @return array{ok: bool, status_line: string, untagged: list<string>, fetch_items: list<array{meta: string, literal: string|null}>}
     */
    private function readUntilTag(string $tag): array
    {
        $untagged = [];
        $fetchItems = [];
        $statusLine = '';
        $ok = false;
        $maxUntaggedLines = 50_000;
        $maxTotalLiteralBytes = 52_428_800; // 50 MB cumulative per command
        $totalLiteralBytes = 0;

        while (true) {
            $line = $this->readLine();
            $trimmed = rtrim($line, "\r\n");

            if (str_starts_with($trimmed, "{$tag} ")) {
                $statusLine = $trimmed;
                $rest = substr($trimmed, strlen($tag) + 1);
                $ok = str_starts_with(strtoupper($rest), 'OK');
                break;
            }

            if (count($untagged) >= $maxUntaggedLines) {
                throw new RuntimeException('IMAP response exceeded maximum untagged line limit.');
            }

            if (preg_match('/\{(\d+)\}$/', $trimmed, $m) === 1) {
                $byteCount = (int) $m[1];
                if ($byteCount < 0 || $byteCount > 26_214_400) {
                    throw new RuntimeException('IMAP message literal exceeds the 25 MB safety limit.');
                }
                if (($totalLiteralBytes + $byteCount) > $maxTotalLiteralBytes) {
                    throw new RuntimeException('IMAP cumulative response exceeds the 50 MB safety limit.');
                }
                $totalLiteralBytes += $byteCount;
                $literal = $this->readBytes($byteCount);
                $closing = rtrim($this->readLine(), "\r\n");
                $fetchItems[] = [
                    'meta' => $trimmed.' '.$closing,
                    'literal' => $literal,
                ];
                $untagged[] = $trimmed;
            } else {
                $untagged[] = $trimmed;
                if (preg_match('/^\*\s+\d+\s+FETCH\s+\(/i', $trimmed) === 1) {
                    $fetchItems[] = [
                        'meta' => $trimmed,
                        'literal' => null,
                    ];
                }
            }
        }

        return [
            'ok' => $ok,
            'status_line' => $statusLine,
            'untagged' => $untagged,
            'fetch_items' => $fetchItems,
        ];
    }

    private function readLine(): string
    {
        $this->ensureStream();
        $line = @fgets($this->stream, 65536);
        if ($line === false) {
            $meta = stream_get_meta_data($this->stream);
            if (! empty($meta['timed_out'])) {
                throw new RuntimeException('IMAP server connection timed out.');
            }
            throw new RuntimeException('IMAP server closed connection unexpectedly.');
        }

        return $line;
    }

    private function readBytes(int $length): string
    {
        if ($length <= 0) {
            return '';
        }
        $this->ensureStream();
        $buffer = '';
        $remaining = $length;

        while ($remaining > 0) {
            $chunk = @fread($this->stream, min($remaining, 65536));
            if ($chunk === false || $chunk === '') {
                $meta = stream_get_meta_data($this->stream);
                if (! empty($meta['timed_out'])) {
                    throw new RuntimeException('IMAP literal read timed out.');
                }
                break;
            }
            $buffer .= $chunk;
            $remaining -= strlen($chunk);
        }

        return $buffer;
    }

    private function ensureStream(): void
    {
        if (! is_resource($this->stream)) {
            throw new RuntimeException('IMAP socket is not connected.');
        }
    }

    private function nextTag(): string
    {
        $this->tagCounter++;

        return 'A'.str_pad((string) $this->tagCounter, 4, '0', STR_PAD_LEFT);
    }

    private function quote(string $value): string
    {
        $escaped = str_replace(['\\', '"', "\r", "\n"], ['\\\\', '\\"', '', ''], $value);

        return '"'.$escaped.'"';
    }

    private function unquote(string $value): string
    {
        if (strlen($value) >= 2 && $value[0] === '"' && $value[strlen($value) - 1] === '"') {
            return str_replace(['\\"', '\\\\'], ['"', '\\'], substr($value, 1, -1));
        }

        return $value;
    }
}
