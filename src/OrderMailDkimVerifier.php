<?php

declare(strict_types=1);

use Dachs\MailAuth\DkimCanonicalizer;
use Dachs\MailAuth\DkimDnsResolver;
use Dachs\MailAuth\DkimMessageParser;
use Dachs\MailAuth\DkimPublicKeyParser;
use Dachs\MailAuth\DkimSignatureHeaderParser;

final class OrderMailDkimVerifier
{
    // These top-level fields influence order routing, body decoding, dates or attachment selection.
    private const PROTECTED_HEADERS = [
        'from', 'subject', 'date', 'mime-version', 'content-type',
        'content-transfer-encoding', 'content-disposition', 'content-id',
    ];

    public function __construct(private readonly ?DkimDnsResolver $resolver = null)
    {
    }

    public function assertVerified(string $raw, string $expectedAddress): void
    {
        $autoload = __DIR__ . '/vendor/autoload.php';
        if (!is_file($autoload)) {
            throw new RuntimeException('DKIM検証ライブラリがインストールされていません');
        }
        require_once $autoload;
        if (!class_exists(DkimMessageParser::class) || !function_exists('openssl_verify')
            || ($this->resolver === null && !function_exists('dns_get_record'))) {
            throw new RuntimeException('DKIM検証に必要なPHP機能を利用できません');
        }

        $expectedAddress = strtolower($expectedAddress);
        if (filter_var($expectedAddress, FILTER_VALIDATE_EMAIL) === false) {
            throw new RuntimeException('DKIM検証の送信元設定が不正です');
        }
        $expectedDomain = substr(strrchr($expectedAddress, '@'), 1);
        // Parse only bounded header bytes; raw mail may contain a large encoded attachment.
        $prefix = substr($raw, 0, 262148);
        if (preg_match('/\r?\n\r?\n/', $prefix, $separator, PREG_OFFSET_CAPTURE) !== 1) {
            throw new GmailMessageRejectedException('DKIM検証のメールヘッダーが不正です');
        }
        [$blankLine, $headerEnd] = $separator[0];
        $headerText = substr($prefix, 0, $headerEnd);
        if (substr_count($headerText, "\n") > 4096 || preg_match('/^\s|\r(?!\n)/', $headerText)) {
            throw new GmailMessageRejectedException('DKIM検証のメールヘッダーが不正です');
        }
        $message = (new DkimMessageParser())->parse($headerText);
        $message['raw'] = $raw;
        $message['bodyOffset'] = $headerEnd + strlen($blankLine);
        $headerBlock = $message['headers'];
        if ($headerBlock === '' || strlen($headerBlock) > 262144 || count($message['fields']) > 1000
            || preg_match('/[\x00-\x08\x0b\x0c\x0e-\x1f\x7f]/', $headerBlock)
            || preg_match('/(?:^|\r\n)(?![ \t]|[!-9;-~]+:)/', $headerBlock)) {
            throw new GmailMessageRejectedException('DKIM検証のメールヘッダーが不正です');
        }

        $protected = [];
        $signatures = [];
        foreach ($message['fields'] as $field) {
            $name = strtolower($field['name']);
            if ($name === 'dkim-signature') {
                $signatures[] = $field;
            } elseif (in_array($name, self::PROTECTED_HEADERS, true)) {
                if (isset($protected[$name])) {
                    throw new GmailMessageRejectedException('注文メールのヘッダーが重複しています');
                }
                $protected[$name] = trim(DkimSignatureHeaderParser::unfold($field['value']));
            }
        }
        if (GmailMessageAuthenticator::mailboxAddress($protected['from'] ?? '') !== $expectedAddress
            || ($protected['subject'] ?? '') === '' || count($signatures) > 10) {
            throw new GmailMessageRejectedException('DKIM検証の送信元・件名または署名数が不正です');
        }

        $temporaryError = null;
        $bodyHashes = [];
        foreach ($signatures as $signature) {
            try {
                if ($this->verifySignature($message, $signature, array_keys($protected), $expectedDomain, $bodyHashes)) {
                    return;
                }
            } catch (RuntimeException $e) {
                // Another signature may use a different selector or a supported algorithm.
                $temporaryError = $e;
            }
        }
        if ($temporaryError !== null) {
            throw $temporaryError;
        }
        throw new GmailMessageRejectedException('送信元ドメインの有効な注文メールDKIM署名を確認できません');
    }

    private function verifySignature(array $message, array $signature, array $required, string $domain, array &$bodyHashes): bool
    {
        $tags = $this->uniqueTags($signature['value']);
        if (($tags['v'] ?? '') !== '1' || array_key_first($tags) !== 'v'
            || strtolower($tags['d'] ?? '') !== $domain || isset($tags['l'])
            || !in_array($tags['a'] ?? '', ['rsa-sha256', 'ed25519-sha256'], true)
            || ($tags['q'] ?? 'dns/txt') !== 'dns/txt'
            || !isset($tags['s'], $tags['h'], $tags['bh'], $tags['b'])) {
            return false;
        }
        $selector = $tags['s'];
        $host = $selector . '._domainkey.' . $domain;
        if (strlen($host) > 253 || filter_var($selector, FILTER_VALIDATE_DOMAIN, FILTER_FLAG_HOSTNAME) === false
            || str_ends_with($selector, '.') || !$this->validTimes($tags)) {
            return false;
        }
        $identity = $tags['i'] ?? '@' . $domain;
        $at = strrpos($identity, '@');
        if ($at === false || strtolower(substr($identity, $at + 1)) !== $domain) {
            return false;
        }
        $signed = (new DkimSignatureHeaderParser())->signedHeaderNames($tags['h']);
        if (count($signed) > 128 || array_diff($required, $signed) !== [] || in_array('dkim-signature', $signed, true)) {
            return false;
        }
        $canonicalizer = new DkimCanonicalizer();
        [$headerMode, $bodyMode] = $canonicalizer->modes($tags['c'] ?? 'simple/simple');
        if ($headerMode === null || $bodyMode === null) {
            return false;
        }
        if (!array_key_exists($bodyMode, $bodyHashes)) {
            $bodyHashes[$bodyMode] = $this->bodyDigest($message['raw'], $message['bodyOffset'], $bodyMode);
        }
        $signatureBytes = base64_decode($tags['b'], true);
        if ($signatureBytes === false || $signatureBytes === '' || $bodyHashes[$bodyMode] === null
            || base64_decode($tags['bh'], true) !== $bodyHashes[$bodyMode]) {
            return false;
        }

        $records = $this->resolver === null ? $this->lookupTxt($host) : $this->resolver->txt($host);
        $keyTags = count($records) === 1 ? $this->uniqueTags($records[0]) : [];
        $parser = new DkimPublicKeyParser();
        if (($keyTags['p'] ?? '') === '' || $parser->policyError($keyTags, $tags['a'], $identity) !== null
            || in_array('y', explode(':', strtolower($keyTags['t'] ?? '')), true)) {
            return false;
        }
        $signedData = $this->signedHeaderData($message['fields'], $signature, $signed, $headerMode);
        if ($tags['a'] === 'ed25519-sha256') {
            return $this->verifyEd25519($signedData, $signatureBytes, $keyTags['p']);
        }

        $key = $parser->parse($records[0]);
        if ($key === null) {
            return false;
        }
        $publicKey = openssl_pkey_get_public($key['pem']);
        $details = $publicKey === false ? false : openssl_pkey_get_details($publicKey);
        if ($details === false || $details['type'] !== OPENSSL_KEYTYPE_RSA || $details['bits'] < 1024
            || strlen($signatureBytes) !== intdiv($details['bits'] + 7, 8)) {
            return false;
        }
        return $this->verifyOpenSsl($signedData, $signatureBytes, $publicKey, OPENSSL_ALGO_SHA256);
    }

    private function verifyEd25519(string $signedData, string $signature, string $encodedKey): bool
    {
        // The library's Ed25519 key parser uses Sodium constants even when verifying with OpenSSL.
        $rawKey = base64_decode($encodedKey, true);
        if ($rawKey === false || strlen($rawKey) !== 32 || strlen($signature) !== 64) {
            return false;
        }

        // RFC 8463 §3 signs the SHA-256 digest of the canonicalized headers.
        $digest = hash('sha256', $signedData, true);
        if (function_exists('sodium_crypto_sign_verify_detached')) {
            return sodium_crypto_sign_verify_detached($signature, $digest, $rawKey);
        }
        if (!defined('OPENSSL_KEYTYPE_ED25519') || !function_exists('openssl_pkey_new')) {
            throw new RuntimeException('Ed25519のDKIM署名検証にはSodiumまたはEd25519対応のOpenSSLが必要です');
        }
        $publicKey = openssl_pkey_new(['ed25519' => ['pub_key' => $rawKey]]);
        if ($publicKey === false) {
            throw new RuntimeException('OpenSSLでEd25519のDKIM公開鍵を読み込めません');
        }
        // PHP 8.4+ uses algorithm 0 for Ed25519 so OpenSSL does not hash the digest again.
        return $this->verifyOpenSsl($digest, $signature, $publicKey, 0);
    }

    private function verifyOpenSsl(string $data, string $signature, OpenSSLAsymmetricKey $publicKey, int $algorithm): bool
    {
        $verified = openssl_verify($data, $signature, $publicKey, $algorithm);
        if ($verified === -1 || $verified === false) {
            throw new RuntimeException('OpenSSLで注文メール署名を検証できません');
        }
        return $verified === 1;
    }

    private function signedHeaderData(array $fields, array $signature, array $names, string $mode): string
    {
        $byName = [];
        foreach ($fields as $field) {
            $byName[strtolower($field['name'])][] = $field;
        }
        $canonicalizer = new DkimCanonicalizer();
        $lines = [];
        foreach ($names as $name) {
            // Repeated h= entries select matching fields from the bottom upwards (RFC 6376 §5.4.2).
            if (!empty($byName[$name])) {
                $field = array_pop($byName[$name]);
                $lines[] = $canonicalizer->canonicalizeHeader($field['name'], $field['value'], $mode);
            }
        }
        // RFC 6376 §3.7.1: empty only the b tag's value, including all its surrounding FWS.
        $value = preg_replace('/((?:^|;)[ \t\r\n]*b[ \t\r\n]*=)[^;]*/', '$1', $signature['value'], 1);
        $lines[] = $canonicalizer->canonicalizeHeader($signature['name'], $value, $mode);
        return implode("\r\n", $lines);
    }

    /** @return array<string, string> Empty for malformed or repeated tags. */
    private function uniqueTags(string $value): array
    {
        $tags = [];
        $value = trim(DkimSignatureHeaderParser::unfold($value));
        if (str_ends_with($value, ';')) {
            $value = substr($value, 0, -1);
        }
        foreach (explode(';', $value) as $entry) {
            if (preg_match('/^\s*([a-zA-Z][a-zA-Z0-9_]*)\s*=\s*(.*?)\s*$/D', $entry, $matches) !== 1
                || isset($tags[$matches[1]]) || strtolower($matches[1]) !== $matches[1]) {
                return [];
            }
            $tags[$matches[1]] = $matches[2];
        }
        return $tags;
    }

    /** RFC 6376 body canonicalization, hashing long lines and trailing blank lines in bounded memory. */
    private function bodyDigest(string $raw, int $offset, string $mode): ?string
    {
        $context = hash_init('sha256');
        $size = strlen($raw);
        $blankLines = 0;
        $hasContent = false;
        while ($offset < $size) {
            $newline = strpos($raw, "\n", $offset);
            $lineEnd = $newline === false ? $size : $newline;
            if ($newline !== false && $lineEnd > $offset && $raw[$lineEnd - 1] === "\r") {
                $lineEnd--;
            }
            $lineHasContent = false;
            $pendingSpace = false;
            while ($offset < $lineEnd) {
                $length = min(32768, $lineEnd - $offset);
                $part = substr($raw, $offset, $length);
                $offset += $length;
                if (str_contains($part, "\r")) {
                    return null;
                }
                if ($mode === 'relaxed') {
                    $part = preg_replace('/[ \t]+/', ' ', $part);
                    if ($pendingSpace) {
                        $part = ' ' . ltrim($part, ' ');
                    }
                    $pendingSpace = str_ends_with($part, ' ');
                    $part = rtrim($part, ' ');
                }
                if ($part === '') {
                    continue;
                }
                while ($blankLines > 0) {
                    $count = min($blankLines, 4096);
                    hash_update($context, str_repeat("\r\n", $count));
                    $blankLines -= $count;
                }
                hash_update($context, $part);
                $lineHasContent = true;
            }
            if ($lineHasContent) {
                hash_update($context, "\r\n");
                $hasContent = true;
            } else {
                $blankLines++;
            }
            $offset = $newline === false ? $size : $newline + 1;
        }
        if (!$hasContent && $mode === 'simple') {
            hash_update($context, "\r\n");
        }
        return hash_final($context, true);
    }

    private function validTimes(array $tags): bool
    {
        foreach (['t', 'x'] as $name) {
            if (isset($tags[$name]) && (!ctype_digit($tags[$name]) || strlen($tags[$name]) > 12)) {
                return false;
            }
        }
        return !isset($tags['x']) || ((int) $tags['x'] > time() && (int) $tags['x'] > (int) ($tags['t'] ?? 0));
    }

    /** @return list<string> */
    private function lookupTxt(string $host): array
    {
        $records = @dns_get_record($host . '.', DNS_TXT);
        if ($records === false) {
            throw new RuntimeException('DKIM公開鍵のDNS照会を一時的に実行できません');
        }
        $values = [];
        foreach ($records as $record) {
            if (($record['type'] ?? '') === 'TXT') {
                $values[] = isset($record['entries']) ? implode('', $record['entries']) : $record['txt'];
            }
        }
        return $values;
    }
}
