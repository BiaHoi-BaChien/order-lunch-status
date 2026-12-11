<?php

declare(strict_types=1);

final class MailSettingsLoginLimiter
{
    private const FILE_TYPE_MASK = 0170000;
    private const DIRECTORY_TYPE = 0040000;
    private const REGULAR_FILE_TYPE = 0100000;
    private const PRIVATE_DIRECTORY_MODE = 0700;
    private const PRIVATE_FILE_MODE = 0600;

    public function __construct(
        private readonly string $statePath,
        private readonly int $maxClientFailures = 5,
        private readonly int $windowSeconds = 900,
        private readonly int $lockoutSeconds = 900,
        private readonly int $maxGlobalFailures = 50,
        private readonly int $globalLockoutSeconds = 60
    ) {
        if ($maxClientFailures < 1 || $windowSeconds < 1 || $lockoutSeconds < 1
            || $maxGlobalFailures < 1 || $globalLockoutSeconds < 1) {
            throw new InvalidArgumentException('Login limiter values must be positive integers');
        }
    }

    /** @return array{authenticated: bool, limited: bool, retry_after: int} */
    public function attempt(string $clientKey, callable $verify, ?int $now = null): array
    {
        // Keep admission, password verification and accounting under the same lock.
        return $this->withState($now, function (array &$state, int $checkedAt) use ($clientKey, $verify, $now): array {
            $clientId = $this->clientId($clientKey);
            $retryAfter = $this->retryAfterFromState($state, $clientId, $checkedAt);
            if ($retryAfter > 0) {
                return ['authenticated' => false, 'limited' => true, 'retry_after' => $retryAfter];
            }
            if ($verify() === true) {
                unset($state['clients'][$clientId]);

                return ['authenticated' => true, 'limited' => false, 'retry_after' => 0];
            }

            // Lock wait and password verification must not consume the new backoff.
            $failedAt = $now ?? time();
            $state = $this->pruneState($state, $failedAt);
            $state['clients'][$clientId] ??= ['failures' => [], 'blocked_until' => 0];
            $state['clients'][$clientId]['failures'][] = $failedAt;
            $state['global']['failures'][] = $failedAt;

            $clientFailures = count($state['clients'][$clientId]['failures']);
            $clientDelay = $clientFailures >= $this->maxClientFailures
                ? $this->lockoutSeconds
                : min(2 ** ($clientFailures - 1), 30);
            $state['clients'][$clientId]['blocked_until'] = $failedAt + $clientDelay;

            if (count($state['global']['failures']) >= $this->maxGlobalFailures) {
                $state['global']['blocked_until'] = $failedAt + $this->globalLockoutSeconds;
            }

            return [
                'authenticated' => false,
                'limited' => false,
                'retry_after' => $this->retryAfterFromState($state, $clientId, $failedAt),
            ];
        });
    }

    /**
     * Verify first-write and reopen access without reading or changing live counters.
     */
    public function preflight(): void
    {
        $expectedOwner = $this->prepareStateDirectory();
        $this->validateExistingStateFile($expectedOwner);

        $probePath = dirname($this->statePath) . DIRECTORY_SEPARATOR
            . '.preflight-' . bin2hex(random_bytes(16)) . '.json';
        $probe = new self($probePath);

        try {
            $created = $probe->attempt('__preflight__', static fn (): bool => false, 1000);
            $reopened = (new self($probePath))->attempt('__preflight__', static fn (): bool => true, 1001);
            if ($created['authenticated'] || $created['limited'] || !$reopened['authenticated']) {
                throw new RuntimeException('ログイン試行状態の事前確認に失敗しました');
            }
        } finally {
            $probe->removeStateFile();
        }
    }

    private function clientId(string $clientKey): string
    {
        return hash('sha256', $clientKey === '' ? 'unknown' : $clientKey);
    }

    private function retryAfterFromState(array $state, string $clientId, int $now): int
    {
        $blockedUntil = (int) ($state['global']['blocked_until'] ?? 0);
        if (isset($state['clients'][$clientId])) {
            $blockedUntil = max($blockedUntil, (int) ($state['clients'][$clientId]['blocked_until'] ?? 0));
        }

        return max(0, $blockedUntil - $now);
    }

    private function withState(?int $now, callable $callback): mixed
    {
        $expectedOwner = $this->prepareStateDirectory();
        $handle = $this->openStateFile($expectedOwner);

        try {
            if (!flock($handle, LOCK_EX)) {
                throw new RuntimeException('ログイン試行状態をロックできません');
            }
            $this->assertStateFile($handle, $expectedOwner);

            rewind($handle);
            $raw = stream_get_contents($handle);
            $decoded = is_string($raw) && $raw !== '' ? json_decode($raw, true) : null;
            $state = is_array($decoded) ? $decoded : [];
            $now ??= time();
            $state = $this->pruneState($state, $now);

            $result = $callback($state, $now);
            $json = json_encode($state, JSON_UNESCAPED_SLASHES);
            if ($json === false) {
                throw new RuntimeException('ログイン試行状態を生成できません');
            }

            rewind($handle);
            if (!ftruncate($handle, 0) || fwrite($handle, $json) === false || !fflush($handle)) {
                throw new RuntimeException('ログイン試行状態を保存できません');
            }

            return $result;
        } finally {
            flock($handle, LOCK_UN);
            fclose($handle);
        }
    }

    private function prepareStateDirectory(): ?int
    {
        $directory = dirname($this->statePath);
        $parent = dirname($directory);
        clearstatcache(true, $parent);
        $parentStat = @lstat($parent);
        if ($parentStat === false
            || (($parentStat['mode'] ?? 0) & self::FILE_TYPE_MASK) !== self::DIRECTORY_TYPE) {
            throw new RuntimeException('ログイン試行状態の親ディレクトリが安全ではありません');
        }

        if ($this->isWindows()) {
            $this->assertWindowsDirectChild($parent, dirname($parent));
        } elseif ((($parentStat['mode'] ?? 0) & 0022) !== 0) {
            throw new RuntimeException('ログイン試行状態の親ディレクトリが安全ではありません');
        }

        clearstatcache(true, $directory);
        $directoryStat = @lstat($directory);
        if ($directoryStat === false) {
            if ($this->isWindows()) {
                throw new RuntimeException('Windows のログイン試行状態保存先を事前に作成してください');
            }
            $oldUmask = umask(0077);
            try {
                @mkdir($directory, self::PRIVATE_DIRECTORY_MODE);
            } finally {
                umask($oldUmask);
            }
            clearstatcache(true, $directory);
            $directoryStat = @lstat($directory);
        }

        if ($directoryStat === false
            || (($directoryStat['mode'] ?? 0) & self::FILE_TYPE_MASK) !== self::DIRECTORY_TYPE) {
            throw new RuntimeException('ログイン試行状態の保存先が安全ではありません');
        }

        if ($this->isWindows()) {
            $this->assertWindowsDirectChild($directory, $parent);
            if (!is_writable($directory)) {
                throw new RuntimeException('ログイン試行状態の保存先に書き込めません');
            }

            // PHP cannot attest effective NTFS ACLs. Provision this private leaf below a trusted parent
            // whose ACL prevents other users from deleting or replacing it before rollout.
            return null;
        }

        $expectedOwner = (int) ($directoryStat['uid'] ?? -1);
        if (($directoryStat['mode'] & 0777) !== self::PRIVATE_DIRECTORY_MODE
            || $expectedOwner < 0
            || !is_writable($directory)) {
            throw new RuntimeException('ログイン試行状態の保存先が安全ではありません');
        }

        // The POSIX extension is optional. Without it, an exclusive probe identifies the real file creator.
        if (function_exists('posix_geteuid')) {
            $effectiveUserId = posix_geteuid();
            if ($expectedOwner !== $effectiveUserId) {
                throw new RuntimeException('ログイン試行状態の保存先所有者が PHP 実行ユーザーと一致しません');
            }
        } elseif ($expectedOwner !== $this->probePosixWriterOwner($directory)) {
            throw new RuntimeException('ログイン試行状態の保存先所有者が PHP 実行ユーザーと一致しません');
        }

        return $expectedOwner;
    }

    private function probePosixWriterOwner(string $directory): int
    {
        $probePath = $directory . DIRECTORY_SEPARATOR . '.owner-' . bin2hex(random_bytes(16));
        $oldUmask = umask(0177);
        try {
            $handle = @fopen($probePath, 'x+b');
        } finally {
            umask($oldUmask);
        }
        if ($handle === false) {
            throw new RuntimeException('ログイン試行状態の保存先所有者を確認できません');
        }

        try {
            $stat = fstat($handle);
            if ($stat === false
                || (($stat['mode'] ?? 0) & self::FILE_TYPE_MASK) !== self::REGULAR_FILE_TYPE
                || (($stat['mode'] ?? 0) & 0777) !== self::PRIVATE_FILE_MODE) {
                throw new RuntimeException('ログイン試行状態の保存先所有者を確認できません');
            }

            return (int) ($stat['uid'] ?? -1);
        } finally {
            fclose($handle);
            if (!@unlink($probePath)) {
                throw new RuntimeException('ログイン試行状態の所有者確認ファイルを削除できません');
            }
        }
    }

    /** @return resource */
    private function openStateFile(?int $expectedOwner)
    {
        clearstatcache(true, $this->statePath);
        $pathStat = @lstat($this->statePath);
        if ($pathStat === false) {
            $oldUmask = umask(0177);
            try {
                $handle = @fopen($this->statePath, 'x+b');
            } finally {
                umask($oldUmask);
            }
            if ($handle !== false) {
                try {
                    $this->assertPrivateRegularFile(fstat($handle), $expectedOwner);
                } catch (Throwable $exception) {
                    fclose($handle);
                    throw $exception;
                }

                return $handle;
            }

            // Another request may have created the state file first.
            clearstatcache(true, $this->statePath);
            $pathStat = @lstat($this->statePath);
        }

        $this->assertStatePath($pathStat, $expectedOwner);
        $handle = @fopen($this->statePath, 'r+b');
        if ($handle === false) {
            throw new RuntimeException('ログイン試行状態を開けません');
        }

        return $handle;
    }

    /** @param resource $handle */
    private function assertStateFile($handle, ?int $expectedOwner): void
    {
        $handleStat = fstat($handle);
        clearstatcache(true, $this->statePath);
        $pathStat = @lstat($this->statePath);
        $this->assertPrivateRegularFile($handleStat, $expectedOwner);
        $this->assertStatePath($pathStat, $expectedOwner);

        if (!$this->isWindows() && ((int) $handleStat['dev'] !== (int) $pathStat['dev']
            || (int) $handleStat['ino'] !== (int) $pathStat['ino'])) {
            throw new RuntimeException('ログイン試行状態の保存先が置き換えられました');
        }
    }

    private function validateExistingStateFile(?int $expectedOwner): void
    {
        clearstatcache(true, $this->statePath);
        $pathStat = @lstat($this->statePath);
        if ($pathStat === false) {
            return;
        }

        $this->assertStatePath($pathStat, $expectedOwner);
        $handle = @fopen($this->statePath, 'r+b');
        if ($handle === false) {
            throw new RuntimeException('ログイン試行状態を開けません');
        }

        try {
            if (!flock($handle, LOCK_EX)) {
                throw new RuntimeException('ログイン試行状態をロックできません');
            }
            $this->assertStateFile($handle, $expectedOwner);
        } finally {
            flock($handle, LOCK_UN);
            fclose($handle);
        }
    }

    private function assertStatePath(array|false $stat, ?int $expectedOwner): void
    {
        $this->assertPrivateRegularFile($stat, $expectedOwner);
        if ($this->isWindows()) {
            $this->assertWindowsDirectChild($this->statePath, dirname($this->statePath));
        }
    }

    private function assertPrivateRegularFile(array|false $stat, ?int $expectedOwner): void
    {
        if ($stat === false
            || (($stat['mode'] ?? 0) & self::FILE_TYPE_MASK) !== self::REGULAR_FILE_TYPE) {
            throw new RuntimeException('ログイン試行状態ファイルが安全ではありません');
        }

        if (!$this->isWindows() && ((int) ($stat['uid'] ?? -1) !== $expectedOwner
            || (($stat['mode'] ?? 0) & 0777) !== self::PRIVATE_FILE_MODE)) {
            throw new RuntimeException('ログイン試行状態ファイルが安全ではありません');
        }
    }

    private function assertWindowsDirectChild(string $path, string $parent): void
    {
        clearstatcache(true, $path);
        if (is_link($path)) {
            throw new RuntimeException('Windows のログイン試行状態保存先に再解析パスは使用できません');
        }

        $realParent = realpath($parent);
        $realPath = realpath($path);
        if ($realParent === false || $realPath === false) {
            throw new RuntimeException('Windows のログイン試行状態保存先を確認できません');
        }

        $expectedPath = rtrim($realParent, '\\/') . DIRECTORY_SEPARATOR . basename($path);
        if ($this->windowsPathKey($realPath) !== $this->windowsPathKey($expectedPath)) {
            throw new RuntimeException('Windows のログイン試行状態保存先に再解析パスは使用できません');
        }
    }

    private function windowsPathKey(string $path): string
    {
        return strtolower(str_replace('\\', '/', rtrim($path, '\\/')));
    }

    private function isWindows(): bool
    {
        return PHP_OS_FAMILY === 'Windows';
    }

    private function removeStateFile(): void
    {
        clearstatcache(true, $this->statePath);
        $pathStat = @lstat($this->statePath);
        if ($pathStat === false) {
            return;
        }

        $expectedOwner = $this->prepareStateDirectory();
        $this->assertStatePath($pathStat, $expectedOwner);
        if (!@unlink($this->statePath)) {
            throw new RuntimeException('ログイン試行状態の事前確認ファイルを削除できません');
        }
    }

    private function pruneState(array $state, int $now): array
    {
        $cutoff = $now - $this->windowSeconds;
        $global = is_array($state['global'] ?? null) ? $state['global'] : [];
        $global['failures'] = $this->recentFailures($global['failures'] ?? [], $cutoff);
        $global['blocked_until'] = max(0, (int) ($global['blocked_until'] ?? 0));

        $clients = [];
        foreach (is_array($state['clients'] ?? null) ? $state['clients'] : [] as $clientId => $client) {
            if (!is_string($clientId) || !is_array($client)) {
                continue;
            }
            $failures = $this->recentFailures($client['failures'] ?? [], $cutoff);
            $blockedUntil = max(0, (int) ($client['blocked_until'] ?? 0));
            if ($failures !== [] || $blockedUntil > $now) {
                $clients[$clientId] = ['failures' => $failures, 'blocked_until' => $blockedUntil];
            }
        }

        return ['global' => $global, 'clients' => $clients];
    }

    /**
     * @return list<int>
     */
    private function recentFailures(mixed $failures, int $cutoff): array
    {
        if (!is_array($failures)) {
            return [];
        }

        return array_values(array_filter(
            array_map(static fn (mixed $failure): int => (int) $failure, $failures),
            static fn (int $failure): bool => $failure > $cutoff
        ));
    }
}
