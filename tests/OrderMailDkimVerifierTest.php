<?php

declare(strict_types=1);

use Dachs\MailAuth\DkimDnsResolver;

require_once __DIR__ . '/../src/vendor/autoload.php';
require_once __DIR__ . '/../src/GmailMessageAuthenticator.php';
require_once __DIR__ . '/../src/OrderMailDkimVerifier.php';

// Public interoperability vectors from RFC 8463, Appendix A (no private keys needed).
$ed25519Signature = <<<'HEADER'
DKIM-Signature: v=1; a=ed25519-sha256; c=relaxed/relaxed;
 d=football.example.com; i=@football.example.com;
 q=dns/txt; s=brisbane; t=1528637909; h=from : to :
 subject : date : message-id : from : subject : date;
 bh=2jUSOH9NhtVGCQWNr9BrIAPreKQjO6Sn7XIkfJVOzv8=;
 b=/gCrinpcQOoIfuHNQIbq4pgh9kyIK3AQUdt9OdqQehSwhEIug4D11Bus
 Fa3bT3FY5OsU7ZbnKELq+eXdp1Q1Dw==
HEADER;
$rsaSignature = <<<'HEADER'
DKIM-Signature: v=1; a=rsa-sha256; c=relaxed/relaxed;
 d=football.example.com; i=@football.example.com;
 q=dns/txt; s=test; t=1528637909; h=from : to : subject :
 date : message-id : from : subject : date;
 bh=2jUSOH9NhtVGCQWNr9BrIAPreKQjO6Sn7XIkfJVOzv8=;
 b=F45dVWDfMbQDGHJFlXUNB2HKfbCeLRyhDXgFpEL8GwpsRe0IeIixNTe3
 DhCVlUrSjV4BwcVcOF6+FF3Zo9Rpo1tFOeS9mPYQTnGdaSGsgeefOsk2Jz
 dA+L10TeYt9BgDfQNZtKdN1WO//KgIqXP7OdEFE4LjFYNcUxZQ4FADY+8=
HEADER;
$message = <<<'MESSAGE'
From: Joe SixPack <joe@football.example.com>
To: Suzie Q <suzie@shopping.example.net>
Subject: Is dinner ready?
Date: Fri, 11 Jul 2003 21:00:37 -0700 (PDT)
Message-ID: <20030712040037.46341.5F8J@football.example.com>

Hi.

We lost the game.  Are you hungry yet?

Joe.
MESSAGE;

$records = [
    'brisbane._domainkey.football.example.com' => 'v=DKIM1; k=ed25519; p=11qYAYKxCrfVS/7TyWQHOg7hcvPapiMlrwIaaPcHURo=',
    'test._domainkey.football.example.com' => 'v=DKIM1; k=rsa; p=MIGfMA0GCSqGSIb3DQEBAQUAA4GNADCBiQKBgQDkHlOQoBTzWR'
        . 'iGs5V6NpP3idY6Wk08a5qhdR6wy5bdOKb2jLQiY/J16JYi0Qvx/byYzCNb3W91y3FutAC'
        . 'DfzwQ/BC/e/8uBsCR+yz1Lxj+PL6lHvqMKrM3rG4hstT5QjvHO9PzoxZyVYLzBfO2EeC3'
        . 'Ip3G+2kryOTIKT+l/K4w3QIDAQAB',
];

$resolver = new class($records) implements DkimDnsResolver {
    public array $lookups = [];
    public ?string $temporaryFailure = null;

    public function __construct(public array $records) {}

    public function txt(string $host): array
    {
        $this->lookups[] = $host;
        if ($this->temporaryFailure === $host) {
            throw new RuntimeException('Temporary DNS error');
        }
        return isset($this->records[$host]) ? [$this->records[$host]] : [];
    }
};

$verifier = new OrderMailDkimVerifier($resolver);
$address = 'joe@football.example.com';
$ed25519Mail = $ed25519Signature . "\n" . $message;
$rsaMail = $rsaSignature . "\n" . $message;
$verifier->assertVerified($rsaMail, $address);
// An unavailable Ed25519 verifier must not block a valid RSA signature.
$verifier->assertVerified($ed25519Signature . "\n" . $rsaMail, $address);

foreach ([
    $message,
    str_replace('Is dinner ready?', 'Dinner', $rsaMail),
    str_replace('s=test;', 's=brisbane;', $rsaMail), // RSA signature with an Ed25519 key
    str_replace('s=brisbane;', 's=test;', $ed25519Mail),
    str_replace('b=/gCr', 'b=', $ed25519Mail), // truncated signature
    $ed25519Mail . "\nChanged body",
    str_replace('v=1;', 'v=1; l=1;', $ed25519Mail),
    str_replace('s=brisbane;', 's=brisbane; s=brisbane;', $ed25519Mail),
    "Content-Type: text/plain\n" . $rsaMail,
    "From: Joe SixPack <joe@football.example.com>\n" . $rsaMail,
    str_replace('joe@football.example.com', 'other@football.example.com', $ed25519Mail),
] as $invalidMail) {
    expectMailRejection(static fn () => $verifier->assertVerified($invalidMail, $address));
}

// Apply the same DNS key policy before selecting either Ed25519 verifier.
$edHost = 'brisbane._domainkey.football.example.com';
foreach ([
    'v=DKIM1; k=ed25519; p=',
    'v=DKIM1; k=ed25519; p=YQ==',
    $records[$edHost] . '; t=y',
    $records[$edHost] . '; h=sha1',
] as $invalidRecord) {
    $resolver->records[$edHost] = $invalidRecord;
    expectMailRejection(static fn () => $verifier->assertVerified($ed25519Mail, $address));
}
$resolver->records[$edHost] = $records[$edHost];

$resolver->lookups = [];
$otherDomain = str_replace('d=football.example.com', 'd=shopping.example.net', $rsaMail);
expectMailRejection(static fn () => $verifier->assertVerified($otherDomain, $address));
if ($resolver->lookups !== []) {
    throw new RuntimeException('An unrelated signing domain triggered a DNS lookup');
}

$resolver->temporaryFailure = 'test._domainkey.football.example.com';
expectRetryableError(static fn () => $verifier->assertVerified($rsaMail, $address), 'Temporary DNS error');
$resolver->temporaryFailure = null;
unset($resolver->records['test._domainkey.football.example.com']);
expectMailRejection(static fn () => $verifier->assertVerified($rsaMail, $address));

if (!function_exists('sodium_crypto_sign_verify_detached')
    && (!defined('OPENSSL_KEYTYPE_ED25519') || !function_exists('openssl_pkey_new'))) {
    expectRetryableError(static fn () => $verifier->assertVerified($ed25519Mail, $address), 'Ed25519');
    echo "Order mail DKIM verifier test passed (RSA only)\n";
    return;
}

$verifier->assertVerified($ed25519Mail, $address);
expectMailRejection(static fn () => $verifier->assertVerified(
    str_replace('Is dinner ready?', 'Dinner', $ed25519Mail), $address
));
$resolver->temporaryFailure = 'test._domainkey.football.example.com';
$verifier->assertVerified($rsaSignature . "\n" . $ed25519Mail, $address);
$resolver->temporaryFailure = null;

// Fixed test signatures let the same MIME and chunk-boundary cases run without Sodium.
$resolver->records['shop._domainkey.football.example.com'] = 'v=DKIM1; k=ed25519; p=GlpEY00zTtW4JMrJa4Kr65oZCUVfDktTn5Md7T4bD3k=';
$line = str_repeat('x', 32765);
$body = "\r\n" . $line . "     \t order     \r\n" . str_repeat("\r\n", 12000);
$headers = [
    'From: "Joe, SixPack" <joe@football.example.com>',
    'Subject: Order confirmation',
    'MIME-Version: 1.0',
    'Content-Type: text/plain; charset=utf-8',
    'Content-Transfer-Encoding: 7bit',
];
foreach ([
    'simple' => [
        "\r\n" . $line . "     \t order     \r\n",
        '2+31wvz8N4lJg+ZJHC6rMyKB7KA7xN/eUuERMyRckjgHoFs6pyeLKIKgWWcv2YP3Ner+ICPmT08bEcJadKnoCQ==',
    ],
    'relaxed' => [
        "\r\n" . $line . " order\r\n",
        '/tnx4W4gGfDzmd8myKBmMxmPFVH8hi8v0busWGQoMKS66ayQBBEcRPZz6vwvPMJ3XhPr/Bf4LSIYGhnqR6OdCw==',
    ],
] as $mode => [$canonicalBody, $encoded]) {
    $signatureHeader = 'DKIM-Signature: v=1; a=ed25519-sha256; c=' . $mode . '/' . $mode
        . '; d=football.example.com; s=shop; x_note=part-b=value; b=;'
        . ' h=from:subject:mime-version:content-type:content-transfer-encoding; bh='
        . base64_encode(hash('sha256', $canonicalBody, true));
    // FWS around the signature value is removed from the signed bytes. Text in other tags is retained.
    $wireHeader = str_replace('; b=;', "; b=\r\n \t" . $encoded . " \t;", $signatureHeader);
    $signedOrder = $wireHeader . "\r\n" . implode("\r\n", $headers) . "\r\n\r\n" . $body;
    $verifier->assertVerified($signedOrder, $address);
    expectMailRejection(static fn () => $verifier->assertVerified(
        str_replace('charset=utf-8', 'charset=iso-8859-1', $signedOrder), $address
    ));
}

echo "Order mail DKIM verifier test passed\n";

function expectRetryableError(Closure $check, string $reason): void
{
    try {
        $check();
    } catch (GmailMessageRejectedException $e) {
        throw new LogicException('A temporary failure must not quarantine the message', 0, $e);
    } catch (RuntimeException $e) {
        if (!str_contains($e->getMessage(), $reason)) {
            throw $e;
        }
        return;
    }
    throw new LogicException('Expected a retryable verification error');
}

function expectMailRejection(Closure $check): void
{
    try {
        $check();
    } catch (GmailMessageRejectedException) {
        return;
    }
    throw new LogicException('Expected the order email to be rejected');
}
