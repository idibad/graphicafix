<?php
/**
 * core/mail/MimeParser.php
 * Pure-PHP RFC 5322 / MIME email parser (headers, RFC 2047 decoding, charsets,
 * multipart text/html extraction, inline CID & regular attachments, thread keys).
 */

class MimeParser {
    /**
     * Parses a raw header block into lowercase-keyed array of unfolded decoded values.
     */
    public static function parseHeaders(string $rawHeaders): array {
        $rawHeaders = str_replace(["\r\n", "\r"], "\n", $rawHeaders);
        // Unfold RFC 5322 folded headers (newline followed by space/tab)
        $unfolded = preg_replace("/\n[ \t]+/", ' ', $rawHeaders);
        $lines = explode("\n", $unfolded);

        $headers = [];
        foreach ($lines as $line) {
            if ($line === '' || strpos($line, ':') === false) {
                continue;
            }
            [$key, $val] = explode(':', $line, 2);
            $k = strtolower(trim($key));
            $v = trim($val);
            if (!isset($headers[$k])) {
                $headers[$k] = $v;
            } elseif (is_array($headers[$k])) {
                $headers[$k][] = $v;
            } else {
                $headers[$k] = [$headers[$k], $v];
            }
        }
        return $headers;
    }

    public static function headerString(array $headers, string $key): string {
        $val = $headers[strtolower($key)] ?? '';
        if (is_array($val)) {
            return (string)($val[0] ?? '');
        }
        return (string)$val;
    }

    /**
     * Decodes RFC 2047 MIME encoded-words (=?charset?B/Q?...?=) into UTF-8.
     */
    public static function decodeMimeHeader(string $str): string {
        if ($str === '') return '';
        // Remove whitespace between adjacent encoded-words per RFC 2047
        $str = preg_replace('/\?=\s+=\?/', '?==?', $str);

        $decoded = preg_replace_callback(
            '/=\?([^?]+)\?([BbQq])\?([^?]*)\?=/',
            function ($m) {
                $charset  = strtoupper(trim($m[1]));
                $encoding = strtoupper($m[2]);
                $text     = $m[3];
                if ($encoding === 'B') {
                    $raw = base64_decode($text, true);
                    if ($raw === false) $raw = $text;
                } else {
                    $raw = quoted_printable_decode(str_replace('_', ' ', $text));
                }
                return self::toUtf8($raw, $charset);
            },
            $str
        );

        return trim(self::toUtf8((string)$decoded, 'UTF-8'));
    }

    public static function toUtf8(string $str, string $charset = 'UTF-8'): string {
        if ($str === '') return '';
        $cs = strtoupper(trim($charset));
        if ($cs === '' || $cs === 'UTF-8' || $cs === 'UTF8' || $cs === 'US-ASCII' || $cs === 'ASCII') {
            return mb_check_encoding($str, 'UTF-8') ? $str : (mb_convert_encoding($str, 'UTF-8', 'ISO-8859-1') ?: $str);
        }
        if (function_exists('mb_convert_encoding')) {
            $converted = @mb_convert_encoding($str, 'UTF-8', $cs);
            if ($converted !== false) {
                return $converted;
            }
        }
        if (function_exists('iconv')) {
            $converted = @iconv($cs, 'UTF-8//IGNORE', $str);
            if ($converted !== false) {
                return $converted;
            }
        }
        return $str;
    }

    /**
     * Parses a header address list ("Alice <a@b.com>, bob@c.com") into [['name'=>..., 'email'=>...]].
     */
    public static function parseAddressList(string $headerValue): array {
        if (trim($headerValue) === '') return [];
        $decoded = self::decodeMimeHeader($headerValue);

        // Split on commas outside quotes/angle brackets
        $parts = [];
        $buf = '';
        $inQuote = false;
        $inAngle = false;
        $len = strlen($decoded);
        for ($i = 0; $i < $len; $i++) {
            $ch = $decoded[$i];
            if ($ch === '"' && ($i === 0 || $decoded[$i - 1] !== '\\')) {
                $inQuote = !$inQuote;
            } elseif ($ch === '<' && !$inQuote) {
                $inAngle = true;
            } elseif ($ch === '>' && !$inQuote) {
                $inAngle = false;
            } elseif ($ch === ',' && !$inQuote && !$inAngle) {
                $parts[] = trim($buf);
                $buf = '';
                continue;
            }
            $buf .= $ch;
        }
        if (trim($buf) !== '') {
            $parts[] = trim($buf);
        }

        $out = [];
        foreach ($parts as $p) {
            if ($p === '') continue;
            $name  = '';
            $email = '';
            if (preg_match('/^(.*)<([^>]+)>/', $p, $m)) {
                $name  = trim($m[1], " \t\"'");
                $email = trim($m[2]);
            } elseif (preg_match('/[A-Za-z0-9._%+\-]+@[A-Za-z0-9.\-]+\.[A-Za-z]{2,}/', $p, $m)) {
                $email = trim($m[0]);
                $name  = trim(str_replace($email, '', $p), " \t\"'()");
            }
            if ($email !== '') {
                $out[] = ['name' => $name, 'email' => $email];
            }
        }
        return $out;
    }

    /**
     * Parses a full raw RFC 5322 email into structured metadata, bodies, and attachments.
     */
    public static function parseFullMessage(string $rawEmail, ?string $fallbackDate = null): array {
        [$headerBlock, $bodyBlock] = self::splitHeaderBody($rawEmail);
        $headers = self::parseHeaders($headerBlock);

        $fromList = self::parseAddressList(self::headerString($headers, 'from'));
        $toList   = self::parseAddressList(self::headerString($headers, 'to'));
        $ccList   = self::parseAddressList(self::headerString($headers, 'cc'));
        $bccList  = self::parseAddressList(self::headerString($headers, 'bcc'));
        $replyTo  = self::parseAddressList(self::headerString($headers, 'reply-to'));

        $fromName  = $fromList[0]['name'] ?? '';
        $fromEmail = $fromList[0]['email'] ?? '';
        if ($fromName === '' && $fromEmail !== '') {
            $fromName = explode('@', $fromEmail)[0];
        }

        $subject = self::decodeMimeHeader(self::headerString($headers, 'subject'));
        if ($subject === '') {
            $subject = '(No Subject)';
        }

        $msgId      = trim(self::headerString($headers, 'message-id'));
        $inReplyTo  = trim(self::headerString($headers, 'in-reply-to'));
        $references = trim(self::headerString($headers, 'references'));

        $dateStr = self::headerString($headers, 'date') ?: ($fallbackDate ?? '');
        $ts = $dateStr !== '' ? @strtotime($dateStr) : false;
        if ($ts === false || $ts <= 0) {
            $ts = $fallbackDate ? (@strtotime($fallbackDate) ?: time()) : time();
        }
        $emailDate = date('Y-m-d H:i:s', $ts);

        $result = [
            'body_text'   => '',
            'body_html'   => '',
            'attachments' => [],
        ];

        self::extractParts($headers, $bodyBlock, '1', $result);

        // Derive plain text snippet
        $plainSource = trim($result['body_text']);
        if ($plainSource === '' && trim($result['body_html']) !== '') {
            $plainSource = self::htmlToSnippetSource($result['body_html']);
        }
        $snippet = preg_replace('/\s+/u', ' ', trim($plainSource));
        if (mb_strlen($snippet, 'UTF-8') > 240) {
            $snippet = mb_substr($snippet, 0, 237, 'UTF-8') . '...';
        }

        $threadKey = self::computeThreadKey($msgId, $inReplyTo, $references, $subject);

        return [
            'message_id_header' => mb_substr($msgId, 0, 255, 'UTF-8'),
            'in_reply_to'       => mb_substr($inReplyTo, 0, 255, 'UTF-8'),
            'references_header' => $references,
            'thread_key'        => $threadKey,
            'from_name'         => mb_substr($fromName, 0, 190, 'UTF-8'),
            'from_email'        => mb_substr($fromEmail, 0, 190, 'UTF-8'),
            'to'                => $toList,
            'cc'                => $ccList,
            'bcc'               => $bccList,
            'reply_to'          => $replyTo[0]['email'] ?? null,
            'subject'           => mb_substr($subject, 0, 500, 'UTF-8'),
            'snippet'           => mb_substr($snippet, 0, 300, 'UTF-8'),
            'body_text'         => $result['body_text'],
            'body_html'         => $result['body_html'],
            'attachments'       => $result['attachments'],
            'email_date'        => $emailDate,
        ];
    }

    /**
     * Header-only parser for fast initial sync if needed.
     */
    public static function parseHeaderOnly(string $rawHeaders, ?string $fallbackDate = null): array {
        return self::parseFullMessage($rawHeaders . "\r\n\r\n", $fallbackDate);
    }

    public static function computeThreadKey(string $msgId, string $inReplyTo, string $references, string $subject): string {
        // Normalize subject first (strip Re:, Fwd:, FW:, etc.)
        $normSubj = trim(preg_replace('/^(\s*(re|fwd|fw)\s*(\[\d+\])?:\s*)+/i', '', trim($subject)));
        $normSubj = strtolower(preg_replace('/\s+/', ' ', $normSubj));

        // Prefer root Message-ID from References or In-Reply-To for RFC-accurate threading
        if ($references !== '' && preg_match('/<[^>]+>/', $references, $m)) {
            return substr(sha1(strtolower(trim($m[0]))), 0, 32);
        }
        if ($inReplyTo !== '' && preg_match('/<[^>]+>/', $inReplyTo, $m)) {
            return substr(sha1(strtolower(trim($m[0]))), 0, 32);
        }
        if ($normSubj !== '' && $normSubj !== '(no subject)') {
            return substr(sha1('subj:' . $normSubj), 0, 32);
        }
        return substr(sha1('msg:' . ($msgId ?: uniqid('', true))), 0, 32);
    }

    private static function splitHeaderBody(string $raw): array {
        $pos = strpos($raw, "\r\n\r\n");
        if ($pos !== false) {
            return [substr($raw, 0, $pos), substr($raw, $pos + 4)];
        }
        $pos = strpos($raw, "\n\n");
        if ($pos !== false) {
            return [substr($raw, 0, $pos), substr($raw, $pos + 2)];
        }
        return [$raw, ''];
    }

    private static function parseContentType(string $ctHeader): array {
        if ($ctHeader === '') {
            return ['type' => 'text/plain', 'params' => ['charset' => 'UTF-8']];
        }
        $parts = explode(';', $ctHeader);
        $type  = strtolower(trim(array_shift($parts)));
        $params = [];
        foreach ($parts as $p) {
            if (strpos($p, '=') === false) continue;
            [$k, $v] = explode('=', $p, 2);
            $k = strtolower(trim($k));
            $v = trim($v, " \t\r\n\"'");
            $params[$k] = $v;
        }
        return ['type' => $type ?: 'text/plain', 'params' => $params];
    }

    private static function extractParts(array $headers, string $body, string $partNumber, array &$result): void {
        $ctRaw  = self::headerString($headers, 'content-type');
        $ct     = self::parseContentType($ctRaw);
        $mime   = $ct['type'];
        $params = $ct['params'];

        $dispRaw  = self::headerString($headers, 'content-disposition');
        $disp     = self::parseContentType($dispRaw);
        $dispType = strtolower($disp['type']);

        // Handle multipart containers recursively
        if (strpos($mime, 'multipart/') === 0 && !empty($params['boundary'])) {
            $boundary = $params['boundary'];
            $delim = '--' . $boundary;
            $chunks = explode($delim, $body);
            // Discard preamble before first boundary
            array_shift($chunks);

            $idx = 0;
            foreach ($chunks as $chunk) {
                $trimmed = ltrim($chunk, "\r\n");
                if ($trimmed === '' || strpos($trimmed, '--') === 0) {
                    continue;
                }
                // Strip trailing CRLF right before next boundary
                $chunkClean = preg_replace("/\r?\n$/", '', $trimmed);
                [$subH, $subB] = self::splitHeaderBody($chunkClean);
                $subHeaders = self::parseHeaders($subH);
                $idx++;
                $subNum = $partNumber . '.' . $idx;
                self::extractParts($subHeaders, $subB, $subNum, $result);
            }
            return;
        }

        // Decode transfer encoding
        $cte = strtolower(trim(self::headerString($headers, 'content-transfer-encoding')));
        $decodedBody = $body;
        if ($cte === 'base64') {
            $bin = base64_decode(preg_replace('/\s+/', '', $body), true);
            if ($bin !== false) {
                $decodedBody = $bin;
            }
        } elseif ($cte === 'quoted-printable') {
            $decodedBody = quoted_printable_decode($body);
        }

        $filename = '';
        if (!empty($disp['params']['filename'])) {
            $filename = self::decodeMimeHeader($disp['params']['filename']);
        } elseif (!empty($params['name'])) {
            $filename = self::decodeMimeHeader($params['name']);
        }

        $contentId = trim(self::headerString($headers, 'content-id'), " \t<>");
        $isAttachment = ($dispType === 'attachment') || ($filename !== '' && !in_array($mime, ['text/plain', 'text/html'], true));
        $isInlineCid  = ($contentId !== '' && strpos($mime, 'image/') === 0);

        if ($isAttachment || $isInlineCid) {
            if ($filename === '') {
                $ext = explode('/', $mime)[1] ?? 'bin';
                $ext = preg_replace('/[^a-zA-Z0-9]/', '', $ext) ?: 'bin';
                $filename = ($isInlineCid ? 'inline_' : 'attachment_') . str_replace('.', '_', $partNumber) . '.' . $ext;
            }
            $result['attachments'][] = [
                'part_number' => $partNumber,
                'filename'    => mb_substr($filename, 0, 255, 'UTF-8'),
                'mime_type'   => mb_substr($mime, 0, 120, 'UTF-8'),
                'size_bytes'  => strlen($decodedBody),
                'content_id'  => $contentId !== '' ? mb_substr($contentId, 0, 255, 'UTF-8') : null,
                'is_inline'   => $isInlineCid ? 1 : 0,
                'content'     => $decodedBody,
            ];
            return;
        }

        $charset = $params['charset'] ?? 'UTF-8';
        if ($mime === 'text/html') {
            $html = self::toUtf8($decodedBody, $charset);
            $result['body_html'] .= ($result['body_html'] !== '' ? "\n" : '') . $html;
        } elseif ($mime === 'text/plain' || strpos($mime, 'text/') === 0) {
            $txt = self::toUtf8($decodedBody, $charset);
            $result['body_text'] .= ($result['body_text'] !== '' ? "\n" : '') . $txt;
        }
    }

    private static function htmlToSnippetSource(string $html): string {
        $html = preg_replace('/<style\b[^>]*>.*?<\/style>/is', ' ', $html);
        $html = preg_replace('/<script\b[^>]*>.*?<\/script>/is', ' ', $html);
        $html = preg_replace('/<head\b[^>]*>.*?<\/head>/is', ' ', $html);
        $html = preg_replace('/<(br|\/p|\/div|\/tr|\/li)[^>]*>/i', ' ', $html);
        return html_entity_decode(strip_tags($html), ENT_QUOTES | ENT_HTML5, 'UTF-8');
    }
}
