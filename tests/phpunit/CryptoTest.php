<?php
use PHPUnit\Framework\TestCase;

final class CryptoTest extends TestCase
{
    protected function setUp(): void { Crypto::useKeyForTests(str_repeat('a', 32)); }
    protected function tearDown(): void { Crypto::useKeyForTests(null); }

    public function testRoundTripWithAFreshIvEachTime(): void
    {
        $one = Crypto::encrypt('123456789012');
        $this->assertNotSame($one, Crypto::encrypt('123456789012'));
        $this->assertStringNotContainsString('123456789012', $one);
        $this->assertSame('123456789012', Crypto::decrypt($one));
    }

    public function testTamperedValueIsRefused(): void
    {
        $stored = Crypto::encrypt('secret');
        $stored[strlen($stored) - 1] = chr(ord($stored[strlen($stored) - 1]) ^ 1);
        $this->expectException(RuntimeException::class);
        Crypto::decrypt($stored);
    }

    public function testAnotherKeyCannotDecrypt(): void
    {
        $stored = Crypto::encrypt('secret');
        Crypto::useKeyForTests(str_repeat('b', 32));
        $this->expectException(RuntimeException::class);
        Crypto::decrypt($stored);
    }

    public function testTruncatedValueIsRefused(): void
    {
        $this->expectException(RuntimeException::class);
        Crypto::decrypt("\x01short");
    }

    public function testHmacDependsOnPurpose(): void
    {
        $this->assertSame(Crypto::hmac('one', 'x'), Crypto::hmac('one', 'x'));
        $this->assertNotSame(Crypto::hmac('one', 'x'), Crypto::hmac('two', 'x'));
    }

    public function testKeyValidation(): void
    {
        $this->assertSame('missing', Crypto::validateEncodedKey(''));
        $this->assertSame('invalid', Crypto::validateEncodedKey(base64_encode('too short')));
        $this->assertNull(Crypto::validateEncodedKey(base64_encode(random_bytes(32))));
    }
}
