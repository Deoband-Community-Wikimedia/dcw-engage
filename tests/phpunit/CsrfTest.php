<?php
use PHPUnit\Framework\TestCase;

final class CsrfTest extends TestCase
{
    protected function setUp(): void { $_SESSION = []; }

    public function testOnlyTheSessionTokenIsAccepted(): void
    {
        $this->assertFalse(CSRF::validate('anything'), 'no token issued yet');
        $token = CSRF::generate();
        $this->assertSame($token, CSRF::generate());
        $this->assertTrue(CSRF::validate($token));
        $this->assertFalse(CSRF::validate(''));
        $this->assertFalse(CSRF::validate(str_repeat('0', 64)));
        $this->assertStringContainsString($token, CSRF::getInputField());
    }

    public function testSubmitTokenWorksOnce(): void
    {
        $token = CSRF::issueSubmitToken();
        $this->assertTrue(CSRF::consumeSubmitToken($token));
        $this->assertFalse(CSRF::consumeSubmitToken($token));
    }

    public function testForgedSubmitTokenIsRefused(): void
    {
        $this->assertFalse(CSRF::consumeSubmitToken('abc.def'));
        $this->assertFalse(CSRF::consumeSubmitToken(null));
        $token = CSRF::issueSubmitToken();
        $_SESSION = [];
        $this->assertFalse(CSRF::consumeSubmitToken($token), 'another session');
    }
}
