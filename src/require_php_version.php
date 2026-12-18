<?php

declare(strict_types=1);

if (PHP_VERSION_ID < 80500) {
    $message = 'PHP 8.5 以上が必要です。';
    if (PHP_SAPI === 'cli') {
        fwrite(STDERR, $message . '現在のバージョンは ' . PHP_VERSION . ' です。' . PHP_EOL);
    } else {
        http_response_code(500);
        header('Content-Type: text/plain; charset=UTF-8');
        echo $message;
    }
    exit(1);
}
