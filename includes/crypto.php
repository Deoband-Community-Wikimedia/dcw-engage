<?php
/** Field-level encryption */

class Crypto {
    private const CIPHER = 'aes-256-gcm';
    private const VERSION = "\x01";
    private const IV_BYTES = 12;
    private const TAG_BYTES = 16;

    /** @return string raw bytes, ready for VARBINARY storage */
    public static function encrypt(string $plaintext): string {
        $key = self::key();
        $iv = random_bytes(self::IV_BYTES);
        $tag = '';

        $ciphertext = openssl_encrypt(
            $plaintext, self::CIPHER, $key, OPENSSL_RAW_DATA, $iv, $tag, '', self::TAG_BYTES
        );

        if ($ciphertext === false || strlen($tag) !== self::TAG_BYTES) {
            throw new \RuntimeException('Encryption failed.');
        }

        return self::VERSION . $iv . $tag . $ciphertext;
    }

    /** @param string $stored raw bytes as produced by encrypt() */
    public static function decrypt(string $stored): string {
        $minLength = 1 + self::IV_BYTES + self::TAG_BYTES;

        if (strlen($stored) < $minLength || $stored[0] !== self::VERSION) {
            throw new \RuntimeException('Failed to decrypt field: unrecognised or truncated data.');
        }

        $iv = substr($stored, 1, self::IV_BYTES);
        $tag = substr($stored, 1 + self::IV_BYTES, self::TAG_BYTES);
        $ciphertext = substr($stored, $minLength);

        $plaintext = openssl_decrypt(
            $ciphertext, self::CIPHER, self::key(), OPENSSL_RAW_DATA, $iv, $tag
        );

        if ($plaintext === false) {
            // Wrong key, corrupted data, or tampering (GCM authenticates the ciphertext).
            throw new \RuntimeException('Failed to decrypt field: key mismatch or corrupted ciphertext.');
        }

        return $plaintext;
    }

    /** Why a configured key cannot be used, or null if it can: 'missing' or 'invalid'. */
    public static function validateEncodedKey($encoded): ?string {
        if (!is_string($encoded) || $encoded === '') {
            return 'missing';
        }
        $decoded = base64_decode($encoded, true);
        if ($decoded === false || strlen($decoded) !== 32) {
            return 'invalid';
        }
        return null;
    }

    /** Problem with the key in config.php, as validateEncodedKey() reports it, or null when it is usable. */
    public static function keyProblem(): ?string {
        $configFile = __DIR__ . '/config.php';
        if (!is_file($configFile)) {
            return 'missing';
        }
        $config = require $configFile;
        return self::validateEncodedKey(is_array($config) ? ($config['security']['field_encryption_key'] ?? null) : null);
    }

    /** A keyed hash of $data for one $purpose (for example "2fa-recovery"), as hex. */
    public static function hmac(string $purpose, string $data): string {
        return hash_hmac('sha256', $data, hash_hmac('sha256', 'dcw-engage:' . $purpose, self::key(), true));
    }

    /** Tests only: use this raw 32-byte key instead of the one in config.php (null goes back to config.php). */
    public static function useKeyForTests(?string $raw): void {
        self::$testKey = $raw;
    }

    private static ?string $testKey = null;

    private static function key(): string {
        static $key = null;

        if (self::$testKey !== null) {
            return self::$testKey;
        }

        if ($key === null) {
            if (!function_exists('openssl_encrypt')) {
                throw new \RuntimeException('The PHP openssl extension is required for field encryption.');
            }

            $config = require __DIR__ . '/config.php';
            $encoded = $config['security']['field_encryption_key'] ?? null;

            $problem = self::validateEncodedKey($encoded);
            if ($problem === 'missing') {
                throw new \RuntimeException(
                    "Missing config: security.field_encryption_key. Generate one with " .
                    "php -r \"echo base64_encode(random_bytes(32)), PHP_EOL;\" " .
                    "and add it to config.php before storing or reading any bank details."
                );
            }
            if ($problem === 'invalid') {
                throw new \RuntimeException(
                    "Invalid security.field_encryption_key: must be base64 of exactly 32 bytes."
                );
            }

            $key = base64_decode($encoded, true);
        }

        return $key;
    }
}
