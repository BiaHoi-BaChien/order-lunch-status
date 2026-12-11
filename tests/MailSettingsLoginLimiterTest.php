<?php

declare(strict_types=1);

require_once __DIR__ . '/../src/MailSettingsLoginLimiter.php';

$testRoot = sys_get_temp_dir() . '/mail-settings-login-limiter-test-' . bin2hex(random_bytes(8));
mkdir($testRoot, 0700);
$stateDirectory = $testRoot . '/state';
$statePath = $stateDirectory . '/limiter.json';
if (PHP_OS_FAMILY === 'Windows') {
    try {
        (new MailSettingsLoginLimiter($statePath))->attempt('pre-provision', static fn (): bool => false, 999);
        throw new RuntimeException('Expected an unprovisioned Windows state directory to be rejected');
    } catch (RuntimeException $e) {
        assertSame('Windows のログイン試行状態保存先を事前に作成してください', $e->getMessage());
    }
    mkdir($stateDirectory);
}

try {
    $limiter = new MailSettingsLoginLimiter($statePath, 3, 60, 120, 10, 30);
    $client = '203.0.113.10';
    $checks = 0;
    $wrongPassword = static function () use (&$checks): bool {
        $checks++;
        return false;
    };
    $mustNotVerify = static fn (): bool => throw new RuntimeException('Blocked attempt reached password verification');

    assertSame(failed(1), $limiter->attempt($client, $wrongPassword, 1000));
    if (PHP_OS_FAMILY !== 'Windows') {
        clearstatcache(true, $statePath);
        assertSame(0700, fileperms($stateDirectory) & 0777);
        assertSame(0600, fileperms($statePath) & 0777);
    }
    $stateBeforePreflight = file_get_contents($statePath);
    $limiter->preflight();
    assertSame($stateBeforePreflight, file_get_contents($statePath));
    assertSame([], glob($stateDirectory . '/.preflight-*.json') ?: []);
    assertSame([], glob($stateDirectory . '/.owner-*') ?: []);
    if (PHP_OS_FAMILY !== 'Windows') {
        chmod($statePath, 0644);
        try {
            $limiter->preflight();
            throw new RuntimeException('Expected preflight to reject a non-private existing state file');
        } catch (RuntimeException $e) {
            assertSame('ログイン試行状態ファイルが安全ではありません', $e->getMessage());
        } finally {
            chmod($statePath, 0600);
        }
        assertSame($stateBeforePreflight, file_get_contents($statePath));
    }
    for ($i = 0; $i < 7; $i++) {
        assertSame(blocked(1), $limiter->attempt($client, $mustNotVerify, 1000));
    }
    assertSame(1, $checks);
    assertSame(failed(2), $limiter->attempt($client, $wrongPassword, 1001));
    assertSame(blocked(2), $limiter->attempt($client, $mustNotVerify, 1001));
    assertSame(failed(120), $limiter->attempt($client, $wrongPassword, 1003));
    assertSame(blocked(120), $limiter->attempt($client, $mustNotVerify, 1003));
    assertSame(blocked(1), $limiter->attempt($client, $mustNotVerify, 1122));
    assertSame(3, $checks);
    assertSame(succeeded(), $limiter->attempt($client, static fn (): bool => true, 1123));

    // An existing state file retains both scopes; success clears only this client.
    file_put_contents($statePath, json_encode([
        'clients' => [hash('sha256', $client) => ['failures' => [1199], 'blocked_until' => 1200]],
        'global' => ['failures' => [1199], 'blocked_until' => 0],
    ], JSON_THROW_ON_ERROR));
    $restored = new MailSettingsLoginLimiter($statePath, 3, 60, 120, 10, 30);
    assertSame(blocked(1), $restored->attempt($client, $mustNotVerify, 1199));
    assertSame(succeeded(), $restored->attempt($client, static fn (): bool => true, 1200));
    $state = json_decode((string) file_get_contents($statePath), true, 512, JSON_THROW_ON_ERROR);
    assertSame(false, isset($state['clients'][hash('sha256', $client)]));
    assertSame([1199], $state['global']['failures']);

    $globalLimiter = new MailSettingsLoginLimiter($statePath, 10, 60, 120, 3, 30);
    assertSame(failed(1), $globalLimiter->attempt('198.51.100.1', $wrongPassword, 2000));
    assertSame(failed(1), $globalLimiter->attempt('198.51.100.2', $wrongPassword, 2000));
    assertSame(failed(30), $globalLimiter->attempt('198.51.100.3', $wrongPassword, 2000));
    assertSame(blocked(30), $globalLimiter->attempt('198.51.100.99', $mustNotVerify, 2000));
    assertSame(blocked(1), $globalLimiter->attempt('198.51.100.99', $mustNotVerify, 2029));
    assertSame(succeeded(), $globalLimiter->attempt('198.51.100.99', static fn (): bool => true, 2030));

    // A verifier failure must propagate, release the lock and never authenticate.
    try {
        $globalLimiter->attempt('198.51.100.99', static fn (): bool => throw new LogicException('Verifier unavailable'), 2100);
        throw new RuntimeException('Expected verifier failure');
    } catch (LogicException) {
    }
    assertSame(failed(1), $globalLimiter->attempt('198.51.100.99', $wrongPassword, 2100));

    $finishedAt = 0;
    $slowFailure = $globalLimiter->attempt('198.51.100.100', static function () use (&$finishedAt): bool {
        usleep(1100000);
        $finishedAt = time();
        return false;
    });
    assertSame(failed(1), $slowFailure);
    $state = json_decode((string) file_get_contents($statePath), true, 512, JSON_THROW_ON_ERROR);
    assertSame(true, $state['clients'][hash('sha256', '198.51.100.100')]['blocked_until'] >= $finishedAt + 1);

    $invalidStateDirectory = $testRoot . '/invalid-state';
    $invalidStatePath = $invalidStateDirectory . '/limiter.json';
    mkdir($invalidStateDirectory, 0700);
    mkdir($invalidStatePath, 0700);
    try {
        (new MailSettingsLoginLimiter($invalidStatePath))->attempt('203.0.113.20', $wrongPassword, 2200);
        throw new RuntimeException('Expected a non-regular state file to be rejected');
    } catch (RuntimeException $e) {
        assertSame('ログイン試行状態ファイルが安全ではありません', $e->getMessage());
    }

    $targetPath = $testRoot . '/target.env';
    $symlinkDirectory = $testRoot . '/symlink-state';
    $symlinkPath = $symlinkDirectory . '/limiter.json';
    mkdir($symlinkDirectory, 0700);
    file_put_contents($targetPath, "SECRET=value\n");
    if (@symlink($targetPath, $symlinkPath)) {
        $symlinkLimiter = new MailSettingsLoginLimiter($symlinkPath);
        try {
            $symlinkLimiter->preflight();
            throw new RuntimeException('Expected preflight to reject a symlink state file');
        } catch (RuntimeException $e) {
            assertSame('ログイン試行状態ファイルが安全ではありません', $e->getMessage());
        }
        try {
            $symlinkLimiter->attempt('203.0.113.20', $wrongPassword, 2200);
            throw new RuntimeException('Expected symlink state file to be rejected');
        } catch (RuntimeException $e) {
            assertSame('ログイン試行状態ファイルが安全ではありません', $e->getMessage());
        }
        assertSame("SECRET=value\n", file_get_contents($targetPath));
    }

    if (PHP_OS_FAMILY !== 'Windows') {
        $unsafeParent = $testRoot . '/unsafe-parent';
        mkdir($unsafeParent, 0777);
        chmod($unsafeParent, 0777);
        try {
            (new MailSettingsLoginLimiter($unsafeParent . '/limiter/state.json'))
                ->attempt('203.0.113.21', $wrongPassword, 2200);
            throw new RuntimeException('Expected a writable parent directory to be rejected');
        } catch (RuntimeException $e) {
            assertSame('ログイン試行状態の親ディレクトリが安全ではありません', $e->getMessage());
        }
        rmdir($unsafeParent);

        chmod($statePath, 0644);
        try {
            (new MailSettingsLoginLimiter($statePath))->attempt('203.0.113.22', $wrongPassword, 2200);
            throw new RuntimeException('Expected a non-private state file to be rejected');
        } catch (RuntimeException $e) {
            assertSame('ログイン試行状態ファイルが安全ではありません', $e->getMessage());
        } finally {
            chmod($statePath, 0600);
        }
    }

    echo "Mail settings login limiter test passed\n";
} finally {
    @unlink($statePath);
    @rmdir($testRoot . '/invalid-state/limiter.json');
    @rmdir($testRoot . '/invalid-state');
    @unlink($testRoot . '/symlink-state/limiter.json');
    @unlink($testRoot . '/target.env');
    @rmdir($testRoot . '/symlink-state');
    @rmdir($stateDirectory);
    @rmdir($testRoot);
}

function failed(int $delay): array
{
    return ['authenticated' => false, 'limited' => false, 'retry_after' => $delay];
}

function blocked(int $delay): array
{
    return ['authenticated' => false, 'limited' => true, 'retry_after' => $delay];
}

function succeeded(): array
{
    return ['authenticated' => true, 'limited' => false, 'retry_after' => 0];
}

function assertSame(mixed $expected, mixed $actual): void
{
    if ($expected !== $actual) {
        throw new RuntimeException('Assertion failed: expected=' . var_export($expected, true) . ', actual=' . var_export($actual, true));
    }
}
