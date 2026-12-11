<?php

declare(strict_types=1);

require_once __DIR__ . '/../src/GmailClient.php';
require_once __DIR__ . '/../src/GmailMessageAuthenticator.php';

final class Logger {}

$raw = "From: orders@example.com\r\nSubject: lunch\r\n\r\nOrder details\r\n";
$fullResponse = [
    'id' => 'order-id',
    'payload' => ['headers' => [
        ['name' => 'From', 'value' => '"Lunch, Orders" <orders@example.com>'],
    ]],
];
$rawResponse = ['id' => 'order-id', 'raw' => rtrim(strtr(base64_encode($raw), '+/', '-_'), '=')];
$calls = [];
$gmail = new GmailClient('me', '', '', new Logger(), null,
    static function (string $method, string $path) use (&$calls, &$fullResponse, &$rawResponse): array {
        $calls[] = $path;
        return match ($path) {
            '/messages/order-id?format=full' => $fullResponse,
            '/messages/order-id?format=raw' => $rawResponse,
            default => throw new LogicException('Unexpected Gmail request'),
        };
    }
);

$verified = [];
$auth = new GmailMessageAuthenticator($gmail, static function (string $original, string $sender) use (&$verified): void {
    $verified[] = [$original, $sender];
});
foreach (['a@example.com|orders@example.com', 'a@example.com｜orders@example.com'] as $aliases) {
    $auth->assertAuthentic($gmail->getMessage('order-id'), $aliases);
}
assertSame([[$raw, 'orders@example.com'], [$raw, 'orders@example.com']], $verified);
assertSame([
    '/messages/order-id?format=full', '/messages/order-id?format=raw',
    '/messages/order-id?format=full', '/messages/order-id?format=raw',
], $calls);

foreach ([[], ['other@example.com'], ['orders@example.com', 'orders@example.com'],
    ['Other <other@example.com>, Orders <orders@example.com>'], ["Orders\n<orders@example.com>"]] as $senders) {
    $calls = [];
    $fullResponse['payload']['headers'] = array_map(static fn (string $value): array => ['name' => 'From', 'value' => $value], $senders);
    expectException(GmailMessageRejectedException::class, static fn () => $auth->assertAuthentic($gmail->getMessage('order-id'), 'orders@example.com'));
    assertSame(['/messages/order-id?format=full'], $calls);
}

// A provider API response for a different ID or a missing/invalid raw payload is retryable.
$fullResponse['id'] = 'different-id';
expectException(RuntimeException::class, static fn () => $gmail->getMessage('order-id'));
$fullResponse['id'] = 'order-id';
$fullResponse['payload']['headers'] = [['name' => 'From', 'value' => 'orders@example.com']];
foreach ([['id' => 'different-id', 'raw' => 'YQ'], ['id' => 'order-id'], ['id' => 'order-id', 'raw' => '!']] as $invalid) {
    $rawResponse = $invalid;
    expectException(RuntimeException::class, static fn () => $auth->assertAuthentic($gmail->getMessage('order-id'), 'orders@example.com'));
}
expectException(RuntimeException::class, static fn () => $auth->assertAuthentic($fullResponse, 'invalid-config-value'));
assertSame(2, count($verified));

// A positive Authentication-Results header cannot replace verification of the original.
$rawResponse = ['id' => 'order-id', 'raw' => 'YQ'];
$fullResponse['payload']['headers'][] = ['name' => 'Authentication-Results', 'value' => 'mx.google.com; dkim=pass header.d=example.com'];
foreach ([new GmailMessageRejectedException('No valid signature'), new RuntimeException('DNS temporarily unavailable')] as $failure) {
    $auth = new GmailMessageAuthenticator($gmail, static fn () => throw $failure);
    expectException($failure::class, static fn () => $auth->assertAuthentic($gmail->getMessage('order-id'), 'orders@example.com'));
}

echo "GmailMessageAuthenticator test passed\n";

function expectException(string $class, Closure $callback): void
{
    try {
        $callback();
    } catch (Throwable $e) {
        assertSame($class, $e::class);
        return;
    }
    throw new RuntimeException("Expected {$class}");
}

function assertSame(mixed $expected, mixed $actual): void
{
    if ($expected !== $actual) {
        throw new RuntimeException('Assertion failed: ' . var_export($actual, true));
    }
}
