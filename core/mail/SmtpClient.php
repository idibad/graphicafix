<?php
/**
 * core/mail/SmtpClient.php
 * Pure-PHP RFC 5321 SMTP client (SSL 465 & STARTTLS 587) + RFC 5322 MIME builder.
 * Zero external extensions beyond openssl. Built for Hostinger / Titan Mail.
 */

class SmtpClient {
    private string $host;
    private int $port;
    private string $encryption; // ssl | tls | none
    private string $username;
    private string $password;
    private int $timeout;
    /** @var resource|null */
    private $socket = null;
    private array $transcript = [];

    public function __construct(
        string $host,
        int $port,
        string $encryption,
        string $username,
        string $password,
        int $timeout = 20
    ) {
        $this->host       = trim($host);
        $this->port       = $port > 0 ? $port : 465;
        $this->encryption = strtolower(trim($encryption ?: 'ssl'));
        $this->username   = trim($username);
        $this->password   = $password;
        $this->timeout    = $timeout;
    }

    public function getTranscript(): array {
        return $this->transcript;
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
            throw new RuntimeException("SMTP connection failed ({$this->host}:{$this->port}): [{$errno}] {$errstr}");
        }
        stream_set_timeout($this->socket, $this->timeout);

        $this->expect([220]);

        $ehloHost = preg_replace('/[^a-zA-Z0-9.-]/', '', $_SERVER['HTTP_HOST'] ?? 'graphicafix.com') ?: 'graphicafix.com';
        $caps = $this->command("EHLO {$ehloHost}", [250]);

        if ($this->encryption === 'tls') {
            $this->command("STARTTLS", [220]);
            $cryptoOk = @stream_socket_enable_crypto($this->socket, true, STREAM_CRYPTO_METHOD_TLSv1_2_CLIENT | STREAM_CRYPTO_METHOD_TLSv1_3_CLIENT);
            if (!$cryptoOk) {
                throw new RuntimeException('SMTP STARTTLS negotiation failed.');
            }
            $caps = $this->command("EHLO {$ehloHost}", [250]);
        }

        // Authenticate (prefer AUTH LOGIN, fallback AUTH PLAIN)
        if (stripos($caps, 'LOGIN') !== false || stripos($caps, 'AUTH') !== false) {
            try {
                $this->command('AUTH LOGIN', [334]);
                $this->command(base64_encode($this->username), [334], true);
                $this->command(base64_encode($this->password), [235], true);
            } catch (RuntimeException $e) {
                if (stripos($caps, 'PLAIN') !== false) {
                    $plain = base64_encode("\0" . $this->username . "\0" . $this->password);
                    $this->command("AUTH PLAIN {$plain}", [235], true);
                } else {
                    throw new RuntimeException('SMTP authentication failed: ' . $e->getMessage());
                }
            }
        }
    }

    public function disconnect(): void {
        if ($this->socket) {
            try {
                $this->write("QUIT\r\n");
                $this->readResponse();
            } catch (Throwable $e) {
                // Ignore disconnect errors
            }
            @fclose($this->socket);
            $this->socket = null;
        }
    }

    /**
     * Quick connection + auth verification for Mailbox Settings diagnostic.
     */
    public function testConnection(): array {
        try {
            $this->connect();
            $this->disconnect();
            return ['ok' => true, 'message' => "Connected & authenticated to {$this->host}:{$this->port} ({$this->encryption})."];
        } catch (Throwable $e) {
            $this->disconnect();
            return ['ok' => false, 'message' => $e->getMessage()];
        }
    }

    /**
     * Builds an RFC 5322 raw MIME message and sends it via SMTP.
     *
     * @param array $params [
     *   'from_email'   => string,
     *   'from_name'    => string,
     *   'to'           => array<array{email:string,name?:string}>,
     *   'cc'           => array<array{email:string,name?:string}>,
     *   'bcc'          => array<array{email:string,name?:string}>,
     *   'reply_to'     => string|null,
     *   'subject'      => string,
     *   'body_html'    => string,
     *   'body_text'    => string|null,
     *   'in_reply_to'  => string|null,
     *   'references'   => string|null,
     *   'attachments'  => array<array{filename:string,mime_type:string,content:string}>,
     * ]
     * @return array{message_id:string, raw_mime:string, raw_mime_for_sent:string}
     */
    public function send(array $params): array {
        $fromEmail = trim($params['from_email'] ?? $this->username);
        $fromName  = trim($params['from_name'] ?? '');
        $to        = self::normalizeAddressList($params['to'] ?? []);
        $cc        = self::normalizeAddressList($params['cc'] ?? []);
        $bcc       = self::normalizeAddressList($params['bcc'] ?? []);

        if (empty($to) && empty($cc) && empty($bcc)) {
            throw new InvalidArgumentException('At least one valid recipient is required.');
        }

        $domain = substr(strrchr($fromEmail, '@') ?: '@graphicafix.com', 1);
        $messageId = '<' . bin2hex(random_bytes(12)) . '.' . time() . '@' . $domain . '>';

        $built = self::buildMimeMessage($params, $fromEmail, $fromName, $to, $cc, $bcc, $messageId);

        $allRecipients = [];
        foreach (array_merge($to, $cc, $bcc) as $rcpt) {
            $allRecipients[strtolower($rcpt['email'])] = $rcpt['email'];
        }

        $wasConnected = ($this->socket !== null);
        if (!$wasConnected) {
            $this->connect();
        }

        try {
            $this->command("MAIL FROM:<{$fromEmail}>", [250]);
            foreach ($allRecipients as $rcptEmail) {
                $this->command("RCPT TO:<{$rcptEmail}>", [250, 251]);
            }
            $this->command('DATA', [354]);

            // RFC 5321 dot-stuffing: any line starting with '.' gets an extra '.'
            $normalized = str_replace(["\r\n", "\r"], "\n", $built['wire_mime']);
            $normalized = str_replace("\n", "\r\n", $normalized);
            $dotStuffed = preg_replace('/^\./m', '..', $normalized);
            if (substr($dotStuffed, -2) !== "\r\n") {
                $dotStuffed .= "\r\n";
            }

            $this->write($dotStuffed . ".\r\n");
            $this->expect([250]);
        } finally {
            if (!$wasConnected) {
                $this->disconnect();
            }
        }

        return [
            'message_id'        => $messageId,
            'raw_mime'          => $built['wire_mime'],
            'raw_mime_for_sent' => $built['sent_mime'],
        ];
    }

    public static function buildMimeMessage(
        array $params,
        string $fromEmail,
        string $fromName,
        array $to,
        array $cc,
        array $bcc,
        string $messageId
    ): array {
        $subject     = self::sanitizeHeaderValue((string)($params['subject'] ?? '(No Subject)'));
        $bodyHtml    = (string)($params['body_html'] ?? '');
        $bodyText    = isset($params['body_text']) && trim((string)$params['body_text']) !== ''
            ? (string)$params['body_text']
            : self::htmlToPlainText($bodyHtml);
        $attachments = $params['attachments'] ?? [];

        $baseHeaders = [];
        $baseHeaders[] = 'Date: ' . date('r');
        $baseHeaders[] = 'From: ' . self::formatAddress($fromEmail, $fromName);
        if (!empty($to)) {
            $baseHeaders[] = 'To: ' . implode(', ', array_map(fn($a) => self::formatAddress($a['email'], $a['name']), $to));
        }
        if (!empty($cc)) {
            $baseHeaders[] = 'Cc: ' . implode(', ', array_map(fn($a) => self::formatAddress($a['email'], $a['name']), $cc));
        }
        if (!empty($params['reply_to']) && filter_var($params['reply_to'], FILTER_VALIDATE_EMAIL)) {
            $baseHeaders[] = 'Reply-To: ' . trim($params['reply_to']);
        }
        $baseHeaders[] = 'Subject: ' . self::encodeHeader($subject);
        $baseHeaders[] = 'Message-ID: ' . $messageId;

        if (!empty($params['in_reply_to'])) {
            $irt = self::sanitizeHeaderValue((string)$params['in_reply_to']);
            $baseHeaders[] = 'In-Reply-To: ' . $irt;
        }
        if (!empty($params['references'])) {
            $refs = self::sanitizeHeaderValue((string)$params['references']);
            $baseHeaders[] = 'References: ' . $refs;
        }

        $baseHeaders[] = 'MIME-Version: 1.0';
        $baseHeaders[] = 'X-Mailer: ' . self::sanitizeHeaderValue((string)($params['x_mailer'] ?? 'Graphicafix Mailbox'));

        if (!empty($params['extra_headers']) && is_array($params['extra_headers'])) {
            $blocked = ['from', 'to', 'cc', 'bcc', 'subject', 'date', 'message-id', 'mime-version', 'content-type', 'content-transfer-encoding'];
            foreach ($params['extra_headers'] as $hName => $hVal) {
                $cleanName = preg_replace('/[^A-Za-z0-9-]/', '', (string)$hName);
                $cleanVal  = self::sanitizeHeaderValue((string)$hVal);
                if ($cleanName === '' || $cleanVal === '' || in_array(strtolower($cleanName), $blocked, true)) {
                    continue;
                }
                $baseHeaders[] = "{$cleanName}: {$cleanVal}";
            }
        }

        $altBoundary = 'gfx_alt_' . bin2hex(random_bytes(10));
        $altBody  = "--{$altBoundary}\r\n";
        $altBody .= "Content-Type: text/plain; charset=UTF-8\r\n";
        $altBody .= "Content-Transfer-Encoding: base64\r\n\r\n";
        $altBody .= chunk_split(base64_encode($bodyText), 76, "\r\n") . "\r\n";
        $altBody .= "--{$altBoundary}\r\n";
        $altBody .= "Content-Type: text/html; charset=UTF-8\r\n";
        $altBody .= "Content-Transfer-Encoding: base64\r\n\r\n";
        $altBody .= chunk_split(base64_encode($bodyHtml !== '' ? $bodyHtml : nl2br(htmlspecialchars($bodyText))), 76, "\r\n") . "\r\n";
        $altBody .= "--{$altBoundary}--\r\n";

        if (empty($attachments)) {
            $contentHeader = "Content-Type: multipart/alternative; boundary=\"{$altBoundary}\"";
            $bodyPayload   = $altBody;
        } else {
            $mixBoundary   = 'gfx_mix_' . bin2hex(random_bytes(10));
            $contentHeader = "Content-Type: multipart/mixed; boundary=\"{$mixBoundary}\"";

            $bodyPayload  = "--{$mixBoundary}\r\n";
            $bodyPayload .= "Content-Type: multipart/alternative; boundary=\"{$altBoundary}\"\r\n\r\n";
            $bodyPayload .= $altBody . "\r\n";

            foreach ($attachments as $att) {
                $fname = self::sanitizeFilename($att['filename'] ?? 'attachment.bin');
                $mime  = preg_replace('/[^a-zA-Z0-9.+\/-]/', '', $att['mime_type'] ?? 'application/octet-stream') ?: 'application/octet-stream';
                $raw   = (string)($att['content'] ?? '');
                $encFn = self::encodeHeader($fname);

                $bodyPayload .= "--{$mixBoundary}\r\n";
                $bodyPayload .= "Content-Type: {$mime}; name=\"{$encFn}\"\r\n";
                $bodyPayload .= "Content-Transfer-Encoding: base64\r\n";
                $bodyPayload .= "Content-Disposition: attachment; filename=\"{$encFn}\"\r\n\r\n";
                $bodyPayload .= chunk_split(base64_encode($raw), 76, "\r\n") . "\r\n";
            }
            $bodyPayload .= "--{$mixBoundary}--\r\n";
        }

        $wireHeaders = array_merge($baseHeaders, [$contentHeader]);
        $wireMime    = implode("\r\n", $wireHeaders) . "\r\n\r\n" . $bodyPayload;

        // For Sent folder copy, preserve Bcc header so sender sees who was Bcc'd
        $sentHeaders = $baseHeaders;
        if (!empty($bcc)) {
            $sentHeaders[] = 'Bcc: ' . implode(', ', array_map(fn($a) => self::formatAddress($a['email'], $a['name']), $bcc));
        }
        $sentHeaders[] = $contentHeader;
        $sentMime = implode("\r\n", $sentHeaders) . "\r\n\r\n" . $bodyPayload;

        return [
            'wire_mime' => $wireMime,
            'sent_mime' => $sentMime,
        ];
    }

    public static function normalizeAddressList($list): array {
        if (is_string($list)) {
            $list = preg_split('/[,;]+/', $list) ?: [];
        }
        if (!is_array($list)) {
            return [];
        }
        $out = [];
        $seen = [];
        foreach ($list as $item) {
            $email = '';
            $name  = '';
            if (is_array($item)) {
                $email = trim((string)($item['email'] ?? ''));
                $name  = trim((string)($item['name'] ?? ''));
            } elseif (is_string($item)) {
                $item = trim($item);
                if (preg_match('/^(.*)<([^>]+)>$/', $item, $m)) {
                    $name  = trim($m[1], " \t\"'");
                    $email = trim($m[2]);
                } else {
                    $email = $item;
                }
            }
            if ($email !== '' && filter_var($email, FILTER_VALIDATE_EMAIL)) {
                $key = strtolower($email);
                if (!isset($seen[$key])) {
                    $seen[$key] = true;
                    $out[] = ['email' => $email, 'name' => self::sanitizeHeaderValue($name)];
                }
            }
        }
        return $out;
    }

    private static function formatAddress(string $email, string $name = ''): string {
        $email = self::sanitizeHeaderValue($email);
        $name  = trim(self::sanitizeHeaderValue($name));
        if ($name === '') {
            return $email;
        }
        if (preg_match('/[^\x20-\x7E]/', $name)) {
            return self::encodeHeader($name) . " <{$email}>";
        }
        $escaped = str_replace(['\\', '"'], ['\\\\', '\\"'], $name);
        return "\"{$escaped}\" <{$email}>";
    }

    private static function encodeHeader(string $val): string {
        $val = self::sanitizeHeaderValue($val);
        if (!preg_match('/[^\x20-\x7E]/', $val)) {
            return $val;
        }
        return '=?UTF-8?B?' . base64_encode($val) . '?=';
    }

    private static function sanitizeHeaderValue(string $val): string {
        return trim(str_replace(["\r", "\n"], ' ', $val));
    }

    private static function sanitizeFilename(string $name): string {
        $name = str_replace(["\r", "\n", '"', '\\', '/'], '_', trim($name));
        return $name !== '' ? $name : 'attachment.bin';
    }

    public static function htmlToPlainText(string $html): string {
        if ($html === '') {
            return '';
        }
        $text = preg_replace('/<(br|\/p|\/div|\/li|\/tr|\/h[1-6])[^>]*>/i', "\n", $html);
        $text = preg_replace('/<style\b[^>]*>.*?<\/style>/is', '', $text);
        $text = preg_replace('/<script\b[^>]*>.*?<\/script>/is', '', $text);
        $text = strip_tags($text);
        $text = html_entity_decode($text, ENT_QUOTES | ENT_HTML5, 'UTF-8');
        $text = preg_replace("/\n{3,}/", "\n\n", $text);
        return trim($text);
    }

    private function command(string $cmd, array $expectedCodes, bool $maskInTranscript = false): string {
        $this->transcript[] = 'C: ' . ($maskInTranscript ? '***' : $cmd);
        $this->write($cmd . "\r\n");
        return $this->expect($expectedCodes);
    }

    private function write(string $data): void {
        if (!$this->socket) {
            throw new RuntimeException('SMTP socket is not connected.');
        }
        $len = strlen($data);
        $written = 0;
        while ($written < $len) {
            $n = @fwrite($this->socket, substr($data, $written));
            if ($n === false || $n === 0) {
                throw new RuntimeException('Failed writing to SMTP socket.');
            }
            $written += $n;
        }
    }

    private function readResponse(): array {
        $response = '';
        $code = 0;
        while (true) {
            $line = @fgets($this->socket, 4096);
            if ($line === false) {
                $meta = stream_get_meta_data($this->socket);
                if (!empty($meta['timed_out'])) {
                    throw new RuntimeException('SMTP server response timed out.');
                }
                throw new RuntimeException('SMTP server closed connection unexpectedly.');
            }
            $response .= $line;
            if (preg_match('/^(\d{3})([ -])/', $line, $m)) {
                $code = (int)$m[1];
                if ($m[2] === ' ') {
                    break;
                }
            } else {
                break;
            }
        }
        $this->transcript[] = 'S: ' . trim($response);
        return [$code, trim($response)];
    }

    private function expect(array $codes): string {
        [$code, $resp] = $this->readResponse();
        if (!in_array($code, $codes, true)) {
            throw new RuntimeException("Unexpected SMTP response [{$code}]: {$resp}");
        }
        return $resp;
    }
}
