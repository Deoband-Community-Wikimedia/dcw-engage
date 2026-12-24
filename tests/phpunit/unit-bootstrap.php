<?php
/**
 * Setup for the tests in unit/: no database server, no config.php. Each runs in its own process, because several
 * stand in for classes such as DB or Mailer with their own.
 */
define('ENGAGE_TESTS_DIR', dirname(__DIR__));   // the paths in the tests are written from tests/

/** One named check, counted by PHPUnit as an assertion. */
function check(string $name, bool $ok): void
{
    \PHPUnit\Framework\Assert::assertTrue($ok, $name);
}
