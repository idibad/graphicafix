<?php
/**
 * core/mail/MailCrypto.php
 * Authenticated AES-256-GCM encryption for storing Hostinger mailbox passwords at rest.
 */

class MailCrypto {
    private const CIPHER = 'aes-256-gcm';
    private const IV_LEN = 12;
    private const TAG_LEN = 16;

    /**
     * Derives a 32-byte binary key from MAIL_ENCRYPTION_KEY in .env.
     * Falls back cleanly to a deterministic key derived from DB credentials if unset,
     * while strongly recommending MAIL_ENCRYPTION_KEY in .env.
     */
    private static function getKey(): string {
        $raw = $_ENV['MAIL_ENCRYPTION_KEY']
            ?? ($_SERVER['MAIL_ENCRYPTION_KEY']
            ?? (getenv('MAIL_ENCRYPTION_KEY') ?: ''));
        $raw = trim((string)$raw);

        if ($raw !== '') {
            if (preg_match('/^[0-9a-fA-F]{64}$/', $raw)) {
                return hex2bin($raw);
            }
            return hash('sha256', $raw, true);
        }

        // Fallback if MAIL_ENCRYPTION_KEY not yet set in .env
        $seed = ($_ENV['DB_DATABASE'] ?? 'graphicafix') . '|' . ($_ENV['DB_USERNAME'] ?? 'root') . '|gfx_mail_v1_salt';
        return hash('sha256', $seed, true);
    }

    public static function encrypt(string $plaintext): string {
        if ($plaintext === '') {
            return '';
        }
        $key = self::getKey();
        $iv  = random_bytes(self::IV_LEN);
        $tag = '';
        $ciphertext = openssl_encrypt(
            $plaintext,
            self::CIPHER,
            $key,
            OPENSSL_RAW_DATA,
            $iv,
            $tag,
            '',
            self::TAG_LEN
        );
        if ($ciphertext === false || strlen($tag) !== self::TAG_LEN) {
            throw new RuntimeException('Failed to encrypt mailbox credential.');
        }
        return 'v1:' . base64_encode($iv . $tag . $ciphertext);
    }

    public static function decrypt(string $encoded): string {
        if ($encoded === '') {
            return '';
        }
        if (strpos($encoded, 'v1:') !== 0) {
            throw new RuntimeException('Unsupported credential format.');
        }
        $blob = base64_decode(substr($encoded, 3), true);
        if ($blob === false || strlen($blob) <= (self::IV_LEN + self::TAG_LEN)) {
            throw new RuntimeException('Corrupted encrypted credential payload.');
        }
        $iv         = substr($blob, 0, self::IV_LEN);
        $tag        = substr($blob, self::IV_LEN, self::TAG_LEN);
        $ciphertext = substr($blob, self::IV_LEN + self::TAG_LEN);
        $key        = self::getKey();

        $plaintext = openssl_decrypt(
            $ciphertext,
            self::CIPHER,
            $key,
            OPENSSL_RAW_DATA,
            $iv,
            $tag
        );
        if ($plaintext === false) {
            throw new RuntimeException('Unable to decrypt mailbox credential (check MAIL_ENCRYPTION_KEY).');
        }
        return $plaintext;
    }
}
