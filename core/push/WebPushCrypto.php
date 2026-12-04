<?php
/**
 * core/push/WebPushCrypto.php
 * Self-contained RFC 8291 (aes128gcm) + RFC 8292 (VAPID ES256) Web Push cryptography.
 * Uses only PHP built-in OpenSSL & Hash extensions — zero external dependencies,
 * compatible with iOS/macOS APNs Web Push, Android/Chrome FCM, Firefox Autopush, and Edge WNS.
 */

class WebPushCrypto {
    // ASN.1 SPKI DER prefix for uncompressed EC P-256 (prime256v1) 65-byte public key
    private const P256_SPKI_PREFIX_HEX = '3059301306072a8648ce3d020106082a8648ce3d030107034200';

    public static function base64UrlEncode(string $binary): string {
        return rtrim(strtr(base64_encode($binary), '+/', '-_'), '=');
    }

    public static function base64UrlDecode(string $encoded): string {
        $remainder = strlen($encoded) % 4;
        if ($remainder !== 0) {
            $encoded .= str_repeat('=', 4 - $remainder);
        }
        $decoded = base64_decode(strtr($encoded, '-_', '+/'), true);
        return $decoded === false ? '' : $decoded;
    }

    /**
     * Resolves an OpenSSL config file path if the system default fails (common on Windows XAMPP).
     */
    private static function createEcKeyPair() {
        $cfg = [
            'curve_name'       => 'prime256v1',
            'private_key_type' => OPENSSL_KEYTYPE_EC,
        ];
        $key = @openssl_pkey_new($cfg);
        if ($key !== false) {
            return $key;
        }

        $candidates = array_filter([
            getenv('OPENSSL_CONF') ?: null,
            dirname(PHP_BINARY) . '/extras/ssl/openssl.cnf',
            dirname(PHP_BINARY) . '/openssl.cnf',
            'C:/xampp2/php/extras/ssl/openssl.cnf',
            'C:/xampp/php/extras/ssl/openssl.cnf',
            'C:/xampp2/apache/conf/openssl.cnf',
            'C:/xampp/apache/conf/openssl.cnf',
        ]);

        foreach ($candidates as $path) {
            if (is_file($path)) {
                $cfg['config'] = $path;
                $key = @openssl_pkey_new($cfg);
                if ($key !== false) {
                    return $key;
                }
            }
        }

        throw new RuntimeException('Unable to generate EC P-256 key pair: ' . (openssl_error_string() ?: 'OpenSSL error'));
    }

    /**
     * Generates a fresh VAPID P-256 key pair in base64url format.
     *
     * @return array{public_key: string, private_key: string}
     */
    public static function generateVapidKeys(): array {
        $key = self::createEcKeyPair();
        $details = openssl_pkey_get_details($key);
        if (!$details || empty($details['ec']['x']) || empty($details['ec']['y']) || empty($details['ec']['d'])) {
            throw new RuntimeException('Failed to extract EC key details for VAPID.');
        }

        $x = str_pad($details['ec']['x'], 32, "\x00", STR_PAD_LEFT);
        $y = str_pad($details['ec']['y'], 32, "\x00", STR_PAD_LEFT);
        $d = str_pad($details['ec']['d'], 32, "\x00", STR_PAD_LEFT);

        $rawPublic = "\x04" . $x . $y;
        return [
            'public_key'  => self::base64UrlEncode($rawPublic),
            'private_key' => self::base64UrlEncode($d),
        ];
    }

    /**
     * Converts a 65-byte uncompressed P-256 public key (0x04 || X || Y) to PEM SPKI format.
     */
    public static function rawPublicKeyToPem(string $rawPublic): string {
        if (strlen($rawPublic) !== 65 || $rawPublic[0] !== "\x04") {
            throw new InvalidArgumentException('Invalid uncompressed P-256 public key.');
        }
        $der = hex2bin(self::P256_SPKI_PREFIX_HEX) . $rawPublic;
        return "-----BEGIN PUBLIC KEY-----\n"
            . chunk_split(base64_encode($der), 64, "\n")
            . "-----END PUBLIC KEY-----\n";
    }

    /**
     * Converts a raw 32-byte private key + 65-byte uncompressed public key to SEC1 EC PRIVATE KEY PEM.
     */
    public static function rawKeyPairToPrivatePem(string $rawPublic, string $rawPrivate): string {
        if (strlen($rawPublic) !== 65 || $rawPublic[0] !== "\x04") {
            throw new InvalidArgumentException('Invalid VAPID public key length.');
        }
        if (strlen($rawPrivate) !== 32) {
            throw new InvalidArgumentException('Invalid VAPID private key length.');
        }

        // RFC 5915 ECPrivateKey DER for prime256v1 (OID 1.2.840.10045.3.1.7)
        $inner = "\x02\x01\x01"
            . "\x04\x20" . $rawPrivate
            . hex2bin('a00a06082a8648ce3d030107')
            . hex2bin('a144034200') . $rawPublic;

        $der = "\x30" . chr(strlen($inner)) . $inner;
        return "-----BEGIN EC PRIVATE KEY-----\n"
            . chunk_split(base64_encode($der), 64, "\n")
            . "-----END EC PRIVATE KEY-----\n";
    }

    /**
     * Converts an OpenSSL ASN.1 DER ECDSA signature into raw 64-byte IEEE P1363 (R || S) format for JWT ES256.
     */
    public static function derSignatureToRaw64(string $der): string {
        $len = strlen($der);
        if ($len < 8 || ord($der[0]) !== 0x30) {
            throw new RuntimeException('Invalid DER ECDSA signature.');
        }

        $offset = 2;
        if (ord($der[1]) & 0x80) {
            $offset += (ord($der[1]) & 0x7f);
        }

        if ($offset >= $len || ord($der[$offset]) !== 0x02) {
            throw new RuntimeException('Invalid DER signature (missing R integer).');
        }
        $rLen = ord($der[$offset + 1]);
        $r = substr($der, $offset + 2, $rLen);
        $offset += 2 + $rLen;

        if ($offset >= $len || ord($der[$offset]) !== 0x02) {
            throw new RuntimeException('Invalid DER signature (missing S integer).');
        }
        $sLen = ord($der[$offset + 1]);
        $s = substr($der, $offset + 2, $sLen);

        $r = ltrim($r, "\x00");
        $s = ltrim($s, "\x00");
        if (strlen($r) > 32 || strlen($s) > 32) {
            throw new RuntimeException('ECDSA signature component exceeds 32 bytes.');
        }

        return str_pad($r, 32, "\x00", STR_PAD_LEFT) . str_pad($s, 32, "\x00", STR_PAD_LEFT);
    }

    /**
     * Builds the RFC 8292 `Authorization: vapid t=<jwt>, k=<pubkey>` header for a push endpoint.
     */
    public static function buildVapidAuthHeader(
        string $endpoint,
        string $subject,
        string $vapidPublicB64,
        string $vapidPrivateB64,
        int $expirationSeconds = 43200
    ): string {
        $parts = parse_url($endpoint);
        if (empty($parts['scheme']) || empty($parts['host'])) {
            throw new InvalidArgumentException('Invalid push subscription endpoint URL.');
        }
        $aud = $parts['scheme'] . '://' . $parts['host'];
        if (!empty($parts['port'])) {
            $aud .= ':' . $parts['port'];
        }

        // Apple APNs strictly requires exp <= 24h from now
        $exp = time() + max(60, min($expirationSeconds, 43200));

        $header = self::base64UrlEncode(json_encode(['typ' => 'JWT', 'alg' => 'ES256'], JSON_UNESCAPED_SLASHES));
        $claims = self::base64UrlEncode(json_encode([
            'aud' => $aud,
            'exp' => $exp,
            'sub' => $subject,
        ], JSON_UNESCAPED_SLASHES));

        $signingInput = $header . '.' . $claims;

        $rawPub  = self::base64UrlDecode($vapidPublicB64);
        $rawPriv = self::base64UrlDecode($vapidPrivateB64);
        $privPem = self::rawKeyPairToPrivatePem($rawPub, $rawPriv);

        $privKey = openssl_pkey_get_private($privPem);
        if ($privKey === false) {
            throw new RuntimeException('Failed to load VAPID private key: ' . (openssl_error_string() ?: ''));
        }

        $derSig = '';
        if (!openssl_sign($signingInput, $derSig, $privKey, OPENSSL_ALGO_SHA256)) {
            throw new RuntimeException('Failed to sign VAPID JWT: ' . (openssl_error_string() ?: ''));
        }

        $rawSig = self::derSignatureToRaw64($derSig);
        $jwt = $signingInput . '.' . self::base64UrlEncode($rawSig);

        return 'vapid t=' . $jwt . ', k=' . $vapidPublicB64;
    }

    /**
     * Encrypts a Web Push payload according to RFC 8291 (`aes128gcm` content encoding).
     * Optional deterministic overrides ($salt, $asPrivateKey) exist for RFC 8291 test vector verification.
     */
    public static function encryptPayload(
        string $payload,
        string $userPublicB64,
        string $userAuthB64,
        ?string $overrideSalt = null,
        $overrideLocalKey = null
    ): string {
        $uaPublic   = self::base64UrlDecode($userPublicB64);
        $authSecret = self::base64UrlDecode($userAuthB64);

        if (strlen($uaPublic) !== 65 || $uaPublic[0] !== "\x04") {
            throw new InvalidArgumentException('Invalid subscriber p256dh public key.');
        }
        if (strlen($authSecret) !== 16) {
            throw new InvalidArgumentException('Invalid subscriber auth secret.');
        }

        $uaPublicPem = self::rawPublicKeyToPem($uaPublic);
        $uaPubRes = openssl_pkey_get_public($uaPublicPem);
        if ($uaPubRes === false) {
            throw new RuntimeException('Unable to load subscriber public key.');
        }

        // Ephemeral server P-256 key pair
        $asKey = $overrideLocalKey ?: self::createEcKeyPair();
        $asDetails = openssl_pkey_get_details($asKey);
        if (!$asDetails || empty($asDetails['ec']['x']) || empty($asDetails['ec']['y'])) {
            throw new RuntimeException('Failed to read ephemeral server EC public key.');
        }
        $asPublic = "\x04"
            . str_pad($asDetails['ec']['x'], 32, "\x00", STR_PAD_LEFT)
            . str_pad($asDetails['ec']['y'], 32, "\x00", STR_PAD_LEFT);

        // ECDH shared secret
        $ecdhSecret = openssl_pkey_derive($uaPubRes, $asKey, 32);
        if ($ecdhSecret === false) {
            throw new RuntimeException('ECDH key derivation failed: ' . (openssl_error_string() ?: ''));
        }
        $ecdhSecret = str_pad($ecdhSecret, 32, "\x00", STR_PAD_LEFT);

        $salt = $overrideSalt !== null ? $overrideSalt : random_bytes(16);
        if (strlen($salt) !== 16) {
            throw new InvalidArgumentException('Salt must be 16 bytes.');
        }

        // RFC 8291 Section 3.3: Key derivation with auth secret
        $prkKey  = hash_hmac('sha256', $ecdhSecret, $authSecret, true);
        $keyInfo = "WebPush: info\x00" . $uaPublic . $asPublic;
        $ikm     = substr(hash_hmac('sha256', $keyInfo . "\x01", $prkKey, true), 0, 32);

        // RFC 8188 / RFC 8291 Section 3.4: CEK & Nonce derivation
        $prk       = hash_hmac('sha256', $ikm, $salt, true);
        $cekInfo   = "Content-Encoding: aes128gcm\x00";
        $cek       = substr(hash_hmac('sha256', $cekInfo . "\x01", $prk, true), 0, 16);
        $nonceInfo = "Content-Encoding: nonce\x00";
        $nonce     = substr(hash_hmac('sha256', $nonceInfo . "\x01", $prk, true), 0, 12);

        // Plaintext with RFC 8188 final record delimiter (0x02)
        $paddedPlaintext = $payload . "\x02";

        $tag = '';
        $ciphertext = openssl_encrypt(
            $paddedPlaintext,
            'aes-128-gcm',
            $cek,
            OPENSSL_RAW_DATA,
            $nonce,
            $tag,
            '',
            16
        );
        if ($ciphertext === false || strlen($tag) !== 16) {
            throw new RuntimeException('AES-128-GCM encryption failed.');
        }

        // RFC 8188 header: salt (16) || rs (4, uint32be = 4096) || idlen (1 = 65) || keyid (65)
        $header = $salt . pack('N', 4096) . chr(65) . $asPublic;
        return $header . $ciphertext . $tag;
    }
}
