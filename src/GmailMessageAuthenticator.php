<?php

declare(strict_types=1);

final class GmailMessageRejectedException extends RuntimeException
{
}

final class GmailMessageAuthenticator
{
    private readonly Closure $verifySignature;

    /** @param Closure(string, string): void|null $verifySignature */
    public function __construct(private readonly GmailClient $gmail, ?Closure $verifySignature = null)
    {
        $this->verifySignature = $verifySignature ?? (new OrderMailDkimVerifier())->assertVerified(...);
    }

    /** @param array<string, mixed> $message */
    public function assertAuthentic(array $message, string $expectedSender): void
    {
        $allowed = [];
        foreach (preg_split('/[|｜]/u', $expectedSender) ?: [] as $alias) {
            if (trim($alias) === '') {
                continue;
            }
            $address = self::mailboxAddress($alias);
            if ($address === null) {
                throw new RuntimeException('設定されたメール送信元アドレスの形式が不正です');
            }
            $allowed[] = $address;
        }
        if ($allowed === []) {
            throw new RuntimeException('メール送信元アドレスが未設定です');
        }

        $headers = $message['payload']['headers'] ?? null;
        if (!is_array($headers)) {
            throw new RuntimeException('Gmail API応答にメールヘッダーがありません');
        }
        $from = [];
        foreach ($headers as $header) {
            if (is_array($header) && strcasecmp((string) ($header['name'] ?? ''), 'From') === 0) {
                $from[] = self::mailboxAddress((string) ($header['value'] ?? ''));
            }
        }
        if (count($from) !== 1 || $from[0] === null || !in_array($from[0], $allowed, true)) {
            throw new GmailMessageRejectedException('メール送信元を許可された1件のアドレスに特定できません');
        }

        $id = $message['id'] ?? null;
        if (!is_string($id) || $id === '') {
            throw new RuntimeException('Gmail API応答にメッセージIDがありません');
        }
        ($this->verifySignature)($this->gmail->getRawMessage($id), $from[0]);
    }

    /** Accept one plain address or one address with a display name. */
    public static function mailboxAddress(string $value): ?string
    {
        $value = preg_replace('/\r\n[ \t]+/', ' ', $value) ?? '';
        if (preg_match('/[\x00-\x08\x0a-\x1f\x7f]/', $value)) {
            return null;
        }
        $value = trim($value);
        if (preg_match('/\A(?:"(?:[^"\\\\]|\\\\.)*"|[^",;:<>@()\\\\]*)[ \t]*<([^<> \t]+)>\z/', $value, $parts)) {
            $value = $parts[1];
        }
        return filter_var($value, FILTER_VALIDATE_EMAIL) !== false ? strtolower($value) : null;
    }
}
