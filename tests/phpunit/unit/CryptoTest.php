<?php
use PHPUnit\Framework\TestCase;

/**
 * Tests for the key checks in includes/crypto.php. No framework, no database, no config.php needed:
 *
 * Exits with status 1 if any check fails. Meant to be ported to PHPUnit when that is added.
 */
/** @preserveGlobalState disabled */
final class CryptoTest extends TestCase
{
    public function testBehaviour(): void
    {
        global $failures, $checks, $passed, $failed;
        $failures = $checks = $passed = $failed = 0;
        require ENGAGE_TESTS_DIR . '/../includes/crypto.php';

        $failures = 0;
        $checks = 0;

        // --- a usable key: base64 of exactly 32 bytes ---------------------------------------------------------------
        check('32 random bytes, base64: accepted', Crypto::validateEncodedKey(base64_encode(random_bytes(32))) === null);

        // --- not set ------------------------------------------------------------------------------------------------
        check('null: missing', Crypto::validateEncodedKey(null) === 'missing');
        check('empty string: missing', Crypto::validateEncodedKey('') === 'missing');
        check('not a string (array): missing', Crypto::validateEncodedKey(['x']) === 'missing');
        check('not a string (int): missing', Crypto::validateEncodedKey(32) === 'missing');

        // --- set but unusable ---------------------------------------------------------------------------------------
        check('16 bytes: invalid', Crypto::validateEncodedKey(base64_encode(random_bytes(16))) === 'invalid');
        check('33 bytes: invalid', Crypto::validateEncodedKey(base64_encode(random_bytes(33))) === 'invalid');
        check('not base64: invalid', Crypto::validateEncodedKey('CHANGE-ME-generate-with-the-command-above') === 'invalid');
        check('a raw 32-character string: invalid', Crypto::validateEncodedKey(str_repeat('k', 32)) === 'invalid');

        // --- the template must never ship a usable key --------------------------------------------------------------
        // If someone pastes a real key into config.example.php, every copy of the repository would share it.
        $example = require ENGAGE_TESTS_DIR . '/../includes/config.example.php';
        check('config.example.php has a field_encryption_key entry', array_key_exists('field_encryption_key', $example['security'] ?? []));
        check('config.example.php does not contain a usable key',
            Crypto::validateEncodedKey($example['security']['field_encryption_key'] ?? null) !== null);
    }
}
