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
$verifier->assertVerified($ed25519Mail, $address);
$verifier->assertVerified($rsaMail, $address);

foreach ([
    $message,
    str_replace('Is dinner ready?', 'Dinner', $rsaMail),
    $ed25519Mail . "\nChanged body",
    str_replace('v=1;', 'v=1; l=1;', $ed25519Mail),
    str_replace('s=brisbane;', 's=brisbane; s=brisbane;', $ed25519Mail),
    "Content-Type: text/plain\n" . $rsaMail,
    "From: Joe SixPack <joe@football.example.com>\n" . $rsaMail,
    str_replace('joe@football.example.com', 'other@football.example.com', $ed25519Mail),
] as $invalidMail) {
    expectMailRejection(static fn () => $verifier->assertVerified($invalidMail, $address));
}

$resolver->lookups = [];
$otherDomain = str_replace('d=football.example.com', 'd=shopping.example.net', $rsaMail);
expectMailRejection(static fn () => $verifier->assertVerified($otherDomain, $address));
if ($resolver->lookups !== []) {
    throw new RuntimeException('An unrelated signing domain triggered a DNS lookup');
}

$resolver->temporaryFailure = 'test._domainkey.football.example.com';
try {
    $verifier->assertVerified($rsaMail, $address);
    throw new LogicException('A transient DNS failure must stop this attempt');
} catch (GmailMessageRejectedException $e) {
    throw new LogicException('A transient DNS failure must be retried', 0, $e);
} catch (RuntimeException $e) {
    if ($e->getMessage() !== 'Temporary DNS error') {
        throw $e;
    }
}
$verifier->assertVerified($rsaSignature . "\n" . $ed25519Mail, $address);
$resolver->temporaryFailure = null;
unset($resolver->records['test._domainkey.football.example.com']);
expectMailRejection(static fn () => $verifier->assertVerified($rsaMail, $address));

// Generate an ordinary MIME order with a deterministic test-only key. The expected bytes
// below are independent of the verifier's body normalization, including across chunk boundaries.
$pair = sodium_crypto_sign_seed_keypair(hash('sha256', 'order mail test-only signing key', true));
$resolver->records['shop._domainkey.football.example.com'] = 'v=DKIM1; k=ed25519; p='
    . base64_encode(sodium_crypto_sign_publickey($pair));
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
    'simple' => "\r\n" . $line . "     \t order     \r\n",
    'relaxed' => "\r\n" . $line . " order\r\n",
] as $mode => $canonicalBody) {
    $signatureHeader = 'DKIM-Signature: v=1; a=ed25519-sha256; c=' . $mode . '/' . $mode
        . '; d=football.example.com; s=shop; x_note=part-b=value; b=;'
        . ' h=from:subject:mime-version:content-type:content-transfer-encoding; bh='
        . base64_encode(hash('sha256', $canonicalBody, true));
    $canonicalHeaders = [...$headers, $signatureHeader];
    if ($mode === 'relaxed') {
        foreach ($canonicalHeaders as &$header) {
            [$name, $value] = explode(': ', $header, 2);
            $header = strtolower($name) . ':' . $value;
        }
        unset($header);
    }
    $digest = hash('sha256', implode("\r\n", $canonicalHeaders), true);
    $encoded = base64_encode(sodium_crypto_sign_detached($digest, sodium_crypto_sign_secretkey($pair)));
    // FWS around the signature value is removed from the signed bytes. Text in other tags is retained.
    $wireHeader = str_replace('; b=;', "; b=\r\n \t" . $encoded . " \t;", $signatureHeader);
    $signedOrder = $wireHeader . "\r\n" . implode("\r\n", $headers) . "\r\n\r\n" . $body;
    $verifier->assertVerified($signedOrder, $address);
    expectMailRejection(static fn () => $verifier->assertVerified(
        str_replace('charset=utf-8', 'charset=iso-8859-1', $signedOrder), $address
    ));
}

echo "Order mail DKIM verifier test passed\n";

function expectMailRejection(Closure $check): void
{
    try {
        $check();
    } catch (GmailMessageRejectedException) {
        return;
    }
    throw new LogicException('Expected the order email to be rejected');
}
