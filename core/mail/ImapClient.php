<?php
/**
 * core/mail/ImapClient.php
 * Pure-PHP RFC 3501 IMAP4rev1 client over SSL (993) / STARTTLS (143).
 * Properly handles IMAP string literals ({N}\r\n), UID operations, SPECIAL-USE folders,
 * MOVE/COPY/EXPUNGE, flags, and APPEND. Zero ext-imap dependency.
 */

class ImapClient {
    private string $host;
    private int $port;
    private string $encryption; // ssl | tls | none
    private string $username;
    private string $password;
    private int $timeout;

    /** @var resource|null */
    private $socket = null;
    private int $tagCounter = 0;
    private array $capabilities = [];
    private ?string $selectedFolder = null;

    public function __construct(
        string $host,
        int $port,
        string $encryption,
        string $username,
        string $password,
        int $timeout = 25
    ) {
        $this->host       = trim($host);
        $this->port       = $port > 0 ? $port : 993;
        $this->encryption = strtolower(trim($encryption ?: 'ssl'));
        $this->username   = trim($username);
        $this->password   = $password;
        $this->timeout    = $timeout;
    }

    public function __destruct() {
        $this->disconnect();
    }

    public function connect(): void {
        $remote = ($this->encryption === 'ssl' ? 'ssl://' : 'tcp://') . $this->host . ':' . $this->port;
        $ctx = stream_context_create([
            'ssl' => [
                'verify_peer'       => true,
                'verify_peer_name'  => true,
                'allow_self_signed' => false,
                'SNI_enabled'       => true,
                'peer_name'         => $this->host,
            ],
        ]);

        $errno = 0;
        $errstr = '';
        $this->socket = @stream_socket_client($remote, $errno, $errstr, $this->timeout, STREAM_CLIENT_CONNECT, $ctx);
        if (!$this->socket) {
            throw new RuntimeException("IMAP connection failed ({$this->host}:{$this->port}): [{$errno}] {$errstr}");
        }
        stream_set_timeout($this->socket, $this->timeout);

        $greeting = $this->readLine();
        if (stripos($greeting, '* OK') !== 0 && stripos($greeting, '* PREAUTH') !== 0) {
            throw new RuntimeException('Unexpected IMAP greeting: ' . trim($greeting));
        }

        if ($this->encryption === 'tls') {
            $this->command('STARTTLS');
            $ok = @stream_socket_enable_crypto($this->socket, true, STREAM_CRYPTO_METHOD_TLSv1_2_CLIENT | STREAM_CRYPTO_METHOD_TLSv1_3_CLIENT);
            if (!$ok) {
                throw new RuntimeException('IMAP STARTTLS negotiation failed.');
            }
        }

        $this->login();
        $this->refreshCapabilities();
    }

    private function login(): void {
        $u = $this->quote($this->username);
        $p = $this->quote($this->password);
        $this->command("LOGIN {$u} {$p}");
    }

    private function refreshCapabilities(): void {
        try {
            $res = $this->command('CAPABILITY');
            $caps = [];
            foreach ($res['lines'] as $line) {
                if (stripos($line, '* CAPABILITY ') === 0) {
                    $parts = preg_split('/\s+/', trim(substr($line, 13))) ?: [];
                    foreach ($parts as $c) {
                        $caps[strtoupper($c)] = true;
                    }
                }
            }
            $this->capabilities = $caps;
        } catch (Throwable $e) {
            $this->capabilities = [];
        }
    }

    public function hasCapability(string $cap): bool {
        return !empty($this->capabilities[strtoupper($cap)]);
    }

    public function disconnect(): void {
        if ($this->socket) {
            try {
                $this->write($this->nextTag() . " LOGOUT\r\n");
            } catch (Throwable $e) {
                // ignore
            }
            @fclose($this->socket);
            $this->socket = null;
            $this->selectedFolder = null;
        }
    }

    /**
     * Quick connection + folder list diagnostic for Mailbox Settings.
     */
    public function testConnection(): array {
        try {
            $this->connect();
            $folders = $this->listFolders();
            $this->disconnect();
            return [
                'ok'      => true,
                'message' => "Connected to {$this->host}:{$this->port} (" . count($folders) . " folders detected).",
                'folders' => array_map(fn($f) => $f['remote_name'], $folders),
            ];
        } catch (Throwable $e) {
            $this->disconnect();
            return ['ok' => false, 'message' => $e->getMessage()];
        }
    }

    /**
     * Lists all selectable folders and classifies special-use role.
     */
    public function listFolders(): array {
        $res = $this->command('LIST "" "*"');
        $folders = [];
        $seen = [];

        foreach ($res['lines'] as $line) {
            if (!preg_match('/^\*\s+LIST\s+\(([^)]*)\)\s+(?:"([^"]*)"|NIL)\s+(.+)$/i', trim($line), $m)) {
                continue;
            }
            $flagsRaw  = $m[1];
            $delimiter = $m[2] ?? '/';
            $nameRaw   = trim($m[3]);

            // Unquote folder name if quoted
            if (strlen($nameRaw) >= 2 && $nameRaw[0] === '"' && substr($nameRaw, -1) === '"') {
                $nameRaw = stripcslashes(substr($nameRaw, 1, -1));
            }
            if ($nameRaw === '' || isset($seen[$nameRaw])) {
                continue;
            }

            $flags = preg_split('/\s+/', trim($flagsRaw)) ?: [];
            $flagsLower = array_map('strtolower', $flags);
            if (in_array('\noselect', $flagsLower, true) || in_array('\nonexistent', $flagsLower, true)) {
                continue;
            }

            $seen[$nameRaw] = true;
            $decodedName = self::decodeModifiedUtf7($nameRaw);
            $specialUse  = $this->detectSpecialUse($nameRaw, $decodedName, $flagsLower, $delimiter);
            $displayName = $this->prettyFolderName($decodedName, $specialUse, $delimiter);

            $folders[] = [
                'remote_name'  => $nameRaw,
                'display_name' => $displayName,
                'special_use'  => $specialUse,
                'flags'        => $flags,
            ];
        }

        // Ensure INBOX is always present
        if (!isset($seen['INBOX']) && !isset($seen['Inbox'])) {
            array_unshift($folders, [
                'remote_name'  => 'INBOX',
                'display_name' => 'Inbox',
                'special_use'  => 'inbox',
                'flags'        => [],
            ]);
        }

        return $folders;
    }

    private function detectSpecialUse(string $remote, string $decoded, array $flagsLower, string $delimiter): string {
        if (strcasecmp($remote, 'INBOX') === 0) return 'inbox';
        if (in_array('\sent', $flagsLower, true)) return 'sent';
        if (in_array('\drafts', $flagsLower, true)) return 'drafts';
        if (in_array('\trash', $flagsLower, true)) return 'trash';
        if (in_array('\junk', $flagsLower, true)) return 'junk';
        if (in_array('\archive', $flagsLower, true)) return 'archive';

        // Fallback by leaf folder name
        $leaf = $decoded;
        if ($delimiter !== '' && strpos($leaf, $delimiter) !== false) {
            $parts = explode($delimiter, $leaf);
            $leaf = end($parts);
        }
        $l = strtolower(trim($leaf));
        if ($l === 'inbox') return 'inbox';
        if (in_array($l, ['sent', 'sent items', 'sent messages', 'sent mail'], true)) return 'sent';
        if (in_array($l, ['drafts', 'draft'], true)) return 'drafts';
        if (in_array($l, ['trash', 'deleted', 'deleted items', 'deleted messages', 'bin'], true)) return 'trash';
        if (in_array($l, ['junk', 'spam', 'junk e-mail', 'junk mail', 'bulk mail'], true)) return 'junk';
        if (in_array($l, ['archive', 'archives', 'all mail'], true)) return 'archive';
        return 'custom';
    }

    private function prettyFolderName(string $decoded, string $specialUse, string $delimiter): string {
        switch ($specialUse) {
            case 'inbox':   return 'Inbox';
            case 'sent':    return 'Sent';
            case 'drafts':  return 'Drafts';
            case 'trash':   return 'Trash';
            case 'junk':    return 'Spam';
            case 'archive': return 'Archive';
        }
        if ($delimiter !== '' && stripos($decoded, 'INBOX' . $delimiter) === 0) {
            return substr($decoded, strlen('INBOX' . $delimiter));
        }
        return $decoded;
    }

    /**
     * Selects (or examines) a mailbox folder and returns UIDVALIDITY, EXISTS, UIDNEXT.
     */
    public function selectFolder(string $remoteName, bool $readOnly = false): array {
        $verb = $readOnly ? 'EXAMINE' : 'SELECT';
        $res = $this->command($verb . ' ' . $this->quote($remoteName));
        $this->selectedFolder = $remoteName;

        $info = [
            'exists'       => 0,
            'uid_validity' => 0,
            'uid_next'     => 0,
        ];

        foreach ($res['lines'] as $line) {
            if (preg_match('/^\*\s+(\d+)\s+EXISTS/i', $line, $m)) {
                $info['exists'] = (int)$m[1];
            } elseif (preg_match('/UIDVALIDITY\s+(\d+)/i', $line, $m)) {
                $info['uid_validity'] = (int)$m[1];
            } elseif (preg_match('/UIDNEXT\s+(\d+)/i', $line, $m)) {
                $info['uid_next'] = (int)$m[1];
            }
        }
        return $info;
    }

    /**
     * Searches UIDs matching criteria, e.g. "ALL" or "UID 150:*".
     * @return int[]
     */
    public function searchUids(string $criteria = 'ALL'): array {
        $res = $this->command('UID SEARCH ' . $criteria);
        $uids = [];
        foreach ($res['lines'] as $line) {
            if (preg_match('/^\*\s+SEARCH\s*(.*)$/i', trim($line), $m)) {
                $nums = preg_split('/\s+/', trim($m[1])) ?: [];
                foreach ($nums as $n) {
                    if ($n !== '' && ctype_digit($n)) {
                        $uids[] = (int)$n;
                    }
                }
            }
        }
        sort($uids, SORT_NUMERIC);
        return array_values(array_unique($uids));
    }

    /**
     * Fetches lightweight headers, flags, size, internaldate for a batch of UIDs.
     * Uses BODY.PEEK[HEADER] so \Seen flag is NEVER altered.
     */
    public function fetchHeadersBatch(array $uids): array {
        if (empty($uids)) return [];
        $set = implode(',', array_map('intval', $uids));
        $res = $this->command("UID FETCH {$set} (UID FLAGS RFC822.SIZE INTERNALDATE BODY.PEEK[HEADER])");
        return $this->parseFetchItems($res['items']);
    }

    /**
     * Fetches flags only for a batch of UIDs to synchronize read/starred state.
     * @return array<int, array{seen:bool, flagged:bool, answered:bool, draft:bool, deleted:bool}>
     */
    public function fetchFlagsBatch(array $uids): array {
        if (empty($uids)) return [];
        $set = implode(',', array_map('intval', $uids));
        $res = $this->command("UID FETCH {$set} (UID FLAGS)");
        $out = [];
        foreach ($this->parseFetchItems($res['items']) as $uid => $item) {
            $out[$uid] = $item['flags'];
        }
        return $out;
    }

    /**
     * Fetches the complete raw RFC 822 message for a single UID (without altering \Seen).
     */
    public function fetchFullMessage(int $uid): ?array {
        $res = $this->command("UID FETCH {$uid} (UID FLAGS RFC822.SIZE INTERNALDATE BODY.PEEK[])");
        $parsed = $this->parseFetchItems($res['items']);
        return $parsed[$uid] ?? (count($parsed) ? reset($parsed) : null);
    }

    /**
     * Updates IMAP flags (+FLAGS.SILENT or -FLAGS.SILENT).
     */
    public function storeFlags(array $uids, array $flags, bool $add = true): void {
        if (empty($uids) || empty($flags)) return;
        $set  = implode(',', array_map('intval', $uids));
        $op   = $add ? '+FLAGS.SILENT' : '-FLAGS.SILENT';
        $fStr = implode(' ', $flags);
        $this->command("UID STORE {$set} {$op} ({$fStr})");
    }

    /**
     * Moves UIDs from currently selected folder to target folder.
     */
    public function moveMessages(array $uids, string $targetFolder): void {
        if (empty($uids)) return;
        $set = implode(',', array_map('intval', $uids));
        $dst = $this->quote($targetFolder);

        if ($this->hasCapability('MOVE')) {
            $this->command("UID MOVE {$set} {$dst}");
        } else {
            $this->command("UID COPY {$set} {$dst}");
            $this->storeFlags($uids, ['\Deleted'], true);
            $this->expunge($uids);
        }
    }

    /**
     * Permanently deletes UIDs from currently selected folder.
     */
    public function deleteMessages(array $uids): void {
        if (empty($uids)) return;
        $this->storeFlags($uids, ['\Deleted'], true);
        $this->expunge($uids);
    }

    public function expunge(array $uids = []): void {
        if (!empty($uids) && $this->hasCapability('UIDPLUS')) {
            $set = implode(',', array_map('intval', $uids));
            $this->command("UID EXPUNGE {$set}");
        } else {
            $this->command('EXPUNGE');
        }
    }

    /**
     * Appends a raw RFC 5322 message to a folder (e.g., Sent or Drafts).
     */
    public function appendMessage(string $remoteFolder, string $rawMime, array $flags = ['\Seen']): bool {
        // Normalize CRLF
        $rawMime = str_replace(["\r\n", "\r"], "\n", $rawMime);
        $rawMime = str_replace("\n", "\r\n", $rawMime);

        $tag  = $this->nextTag();
        $size = strlen($rawMime);
        $fStr = '(' . implode(' ', $flags) . ')';
        $cmd  = "{$tag} APPEND " . $this->quote($remoteFolder) . " {$fStr} {{$size}}\r\n";

        $this->write($cmd);
        $cont = $this->readLine();
        if (strpos($cont, '+') !== 0) {
            throw new RuntimeException('IMAP APPEND rejected: ' . trim($cont));
        }

        $this->write($rawMime . "\r\n");

        // Wait for tagged completion
        while (true) {
            $line = $this->readLine();
            if (strpos($line, $tag . ' ') === 0) {
                $status = strtoupper(substr($line, strlen($tag) + 1, 2));
                if ($status !== 'OK') {
                    throw new RuntimeException('IMAP APPEND failed: ' . trim($line));
                }
                return true;
            }
        }
    }

    // ─────────────────────────────────────────────────────────────────────────
    // Core IMAP Wire Protocol Engine (Literal-Safe Reader)
    // ─────────────────────────────────────────────────────────────────────────

    private function nextTag(): string {
        $this->tagCounter++;
        return 'A' . str_pad((string)$this->tagCounter, 4, '0', STR_PAD_LEFT);
    }

    private function quote(string $str): string {
        $escaped = str_replace(['\\', '"'], ['\\\\', '\\"'], $str);
        return '"' . $escaped . '"';
    }

    private function write(string $data): void {
        if (!$this->socket) {
            throw new RuntimeException('IMAP socket is not connected.');
        }
        $len = strlen($data);
        $written = 0;
        while ($written < $len) {
            $n = @fwrite($this->socket, substr($data, $written));
            if ($n === false || $n === 0) {
                throw new RuntimeException('Failed writing to IMAP socket.');
            }
            $written += $n;
        }
    }

    private function readLine(): string {
        $line = @fgets($this->socket, 65536);
        if ($line === false) {
            $meta = stream_get_meta_data($this->socket);
            if (!empty($meta['timed_out'])) {
                throw new RuntimeException('IMAP server read timed out.');
            }
            throw new RuntimeException('IMAP server closed connection unexpectedly.');
        }
        return $line;
    }

    private function readBytes(int $length): string {
        $buf = '';
        $remaining = $length;
        while ($remaining > 0) {
            $chunk = @fread($this->socket, min(65536, $remaining));
            if ($chunk === false || $chunk === '') {
                $meta = stream_get_meta_data($this->socket);
                if (!empty($meta['timed_out'])) {
                    throw new RuntimeException('IMAP literal read timed out.');
                }
                throw new RuntimeException('IMAP stream ended mid-literal.');
            }
            $buf .= $chunk;
            $remaining -= strlen($chunk);
        }
        return $buf;
    }

    /**
     * Executes a tagged IMAP command, collecting untagged lines and literal-attached FETCH items.
     */
    private function command(string $command): array {
        $tag = $this->nextTag();
        $this->write("{$tag} {$command}\r\n");

        $lines = [];
        $items = [];

        while (true) {
            $line = $this->readLine();

            // Check tagged completion
            if (strpos($line, $tag . ' ') === 0) {
                $rest = trim(substr($line, strlen($tag) + 1));
                if (stripos($rest, 'OK') !== 0) {
                    throw new RuntimeException("IMAP error ({$rest})");
                }
                return ['status' => $rest, 'lines' => $lines, 'items' => $items];
            }

            // Detect trailing literal {N}\r\n and consume exact byte count + continuation lines
            if (preg_match('/\{(\d+)\}\r?\n$/', $line, $lm)) {
                $literals = [];
                $metaHeader = $line;

                while (preg_match('/\{(\d+)\}\r?\n$/', $line, $lm2)) {
                    $litLen = (int)$lm2[1];
                    $litData = $this->readBytes($litLen);
                    $literals[] = $litData;
                    $line = $this->readLine();
                    $metaHeader .= ' ' . $line;
                }

                $items[] = [
                    'meta'     => $metaHeader,
                    'literals' => $literals,
                ];
                $lines[] = $metaHeader;
            } else {
                $lines[] = $line;
                if (preg_match('/^\*\s+\d+\s+FETCH\s+\(/i', $line)) {
                    $items[] = [
                        'meta'     => $line,
                        'literals' => [],
                    ];
                }
            }
        }
    }

    private function parseFetchItems(array $items): array {
        $out = [];
        foreach ($items as $entry) {
            $meta = $entry['meta'];
            if (!preg_match('/\bUID\s+(\d+)/i', $meta, $um)) {
                continue;
            }
            $uid = (int)$um[1];

            $flags = [
                'seen'     => false,
                'flagged'  => false,
                'answered' => false,
                'draft'    => false,
                'deleted'  => false,
            ];
            if (preg_match('/\bFLAGS\s+\(([^)]*)\)/i', $meta, $fm)) {
                $fl = strtolower($fm[1]);
                $flags['seen']     = strpos($fl, '\seen') !== false;
                $flags['flagged']  = strpos($fl, '\flagged') !== false;
                $flags['answered'] = strpos($fl, '\answered') !== false;
                $flags['draft']    = strpos($fl, '\draft') !== false;
                $flags['deleted']  = strpos($fl, '\deleted') !== false;
            }

            $size = 0;
            if (preg_match('/\bRFC822\.SIZE\s+(\d+)/i', $meta, $sm)) {
                $size = (int)$sm[1];
            }

            $internalDate = null;
            if (preg_match('/\bINTERNALDATE\s+"([^"]+)"/i', $meta, $dm)) {
                $internalDate = $dm[1];
            }

            $raw = $entry['literals'][0] ?? '';

            $out[$uid] = [
                'uid'           => $uid,
                'flags'         => $flags,
                'size'          => $size,
                'internal_date' => $internalDate,
                'raw'           => $raw,
            ];
        }
        return $out;
    }

    /**
     * Decodes IMAP Modified UTF-7 folder names (RFC 3501 Section 5.1.3) to UTF-8.
     */
    public static function decodeModifiedUtf7(string $str): string {
        if (strpos($str, '&') === false) {
            return $str;
        }
        return preg_replace_callback('/&([A-Za-z0-9+,]*)-/', function ($m) {
            if ($m[1] === '') {
                return '&';
            }
            $b64 = str_replace(',', '/', $m[1]);
            $pad = strlen($b64) % 4;
            if ($pad) {
                $b64 .= str_repeat('=', 4 - $pad);
            }
            $utf16 = base64_decode($b64, true);
            if ($utf16 === false) {
                return $m[0];
            }
            if (function_exists('mb_convert_encoding')) {
                return mb_convert_encoding($utf16, 'UTF-8', 'UTF-16BE');
            }
            return $m[0];
        }, $str);
    }
}
