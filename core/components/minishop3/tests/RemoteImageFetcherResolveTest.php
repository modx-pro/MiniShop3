<?php

/**
 * SSRF-защита RemoteImageFetcher: IPv6-адрес закрепляется в квадратных
 * скобках, а proxy из окружения не обходит закрепление (GHSA-c99w-66hx-684r).
 *
 * Запуск: php tests/RemoteImageFetcherResolveTest.php
 */

declare(strict_types=1);

require __DIR__ . '/../vendor/autoload.php';

use MiniShop3\Services\Product\RemoteImageFetcher;

$fail = static function (string $message): never {
    fwrite(STDERR, "FAIL: {$message}\n");
    exit(1);
};

$assertSame = static function (string $expected, string $actual, string $case) use ($fail): void {
    if ($actual !== $expected) {
        $fail($case . ': expected ' . var_export($expected, true) . ', got ' . var_export($actual, true));
    }
};

$assertSame(
    'example.com:80:127.0.0.1',
    RemoteImageFetcher::resolveEntry('example.com', 80, '127.0.0.1'),
    'IPv4 без скобок'
);
$assertSame(
    'example.com:443:[2001:db8::1]',
    RemoteImageFetcher::resolveEntry('example.com', 443, '2001:db8::1'),
    'IPv6 в квадратных скобках'
);
$assertSame(
    'example.com:443:[::1]',
    RemoteImageFetcher::resolveEntry('example.com', 443, '::1'),
    'loopback IPv6'
);

$source = (string) file_get_contents(__DIR__ . '/../src/Services/Product/RemoteImageFetcher.php');
if (!str_contains($source, "CURLOPT_PROXY => ''")) {
    $fail('RemoteImageFetcher должен отключать proxy из окружения');
}
if (!str_contains($source, "CURLOPT_NOPROXY => '*'")) {
    $fail('RemoteImageFetcher должен задавать CURLOPT_NOPROXY');
}

fwrite(STDOUT, "OK RemoteImageFetcherResolveTest\n");
