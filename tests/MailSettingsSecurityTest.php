<?php

declare(strict_types=1);

$source = (string) file_get_contents(__DIR__ . '/../mail_settings.php');
$limiterSource = (string) file_get_contents(__DIR__ . '/../src/MailSettingsLoginLimiter.php');
$gitignore = (string) file_get_contents(__DIR__ . '/../.gitignore');
$credentialsAccess = (string) file_get_contents(__DIR__ . '/../credentials/.htaccess');

assertContains('if (!$auth->isConfigured())', $source);
assertContains('session_regenerate_id(true)', $source);
assertContains("header('Location: mail_settings.php');", $source);
assertContains('MAIL_SETTINGS_LOGIN_LIMITER_PATH', $source);
assertContains('/credentials/mail-settings-login-limiter/state.json', $source);
assertNotContains('sys_get_temp_dir()', $source);
assertNotContains('function isAllowedClient', $source);
assertNotContains("\$_SERVER['REQUEST_URI']", $source);
assertContains("'x+b'", $limiterSource);
assertContains('fstat($handle)', $limiterSource);
assertContains('validateExistingStateFile', $limiterSource);
assertContains("function_exists('posix_geteuid')", $limiterSource);
assertContains("PHP_OS_FAMILY === 'Windows'", $limiterSource);
assertContains('assertWindowsDirectChild', $limiterSource);
assertNotContains('fchmod(', $limiterSource);
assertContains('/credentials/mail-settings-login-limiter/', $gitignore);
assertContains('Require all denied', $credentialsAccess);
assertContains('Deny from all', $credentialsAccess);

echo "MailSettings security test passed\n";

function assertContains(string $expected, string $actual): void
{
    if (!str_contains($actual, $expected)) {
        throw new RuntimeException("Assertion failed: {$expected} not found");
    }
}

function assertNotContains(string $unexpected, string $actual): void
{
    if (str_contains($actual, $unexpected)) {
        throw new RuntimeException("Assertion failed: {$unexpected} was found");
    }
}
