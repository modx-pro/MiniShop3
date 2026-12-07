<?php

/**
 * #1111: a CORS wildcard must occupy a whole DNS label.
 *
 * `https://example.com*` used to match `https://example.com-evil`; with
 * allow_credentials=true the middleware reflected the foreign origin with
 * Access-Control-Allow-Credentials: true.
 *
 * Run: php tests/CorsWildcardLabelTest.php
 */

declare(strict_types=1);

require __DIR__ . '/../vendor/autoload.php';

use MiniShop3\Middleware\CorsMiddleware;
use MiniShop3\Utils\CorsConfig;

$fail = static function (string $message): never {
    fwrite(STDERR, "FAIL: {$message}\n");
    exit(1);
};

$assertTrue = static function (bool $actual, string $label) use ($fail): void {
    if (!$actual) {
        $fail($label . ': expected true');
    }
};

$assertFalse = static function (bool $actual, string $label) use ($fail): void {
    if ($actual) {
        $fail($label . ': expected false');
    }
};

// --- Pure matching rules ---

$glued = 'https://example.com*';
$assertFalse(
    CorsConfig::originMatchesWildcardPattern('https://example.com-evil', $glued),
    'glued star must not match another registrable domain'
);
$assertFalse(
    CorsConfig::originMatchesWildcardPattern('https://example.com.attacker.tld', $glued),
    'glued star must not match attacker subdomain'
);
$assertFalse(
    CorsConfig::originMatchesWildcardPattern('https://example.com', $glued),
    'glued star must not match the bare host'
);
$assertFalse(
    CorsConfig::isOriginAllowed('https://example.com-evil', [$glued]),
    'isOriginAllowed must reject glued star'
);
$assertFalse(
    CorsConfig::originMatchesWildcardPattern('https://example.com.evil', 'https://example.com.*'),
    'trailing star must not match a parent domain'
);
$assertFalse(
    CorsConfig::isOriginAllowed('https://example.com.evil', ['https://example.com.*']),
    'isOriginAllowed must reject trailing star'
);
$assertFalse(
    CorsConfig::originMatchesWildcardPattern('https://evil@shop.example.com', 'https://*.example.com'),
    'wildcard label must contain only DNS characters'
);

$assertFalse(
    CorsConfig::originMatchesWildcardPattern('https://shop.example.com', 'https://shop*.example.com'),
    'partial-label star must be rejected'
);
$assertFalse(
    CorsConfig::originMatchesWildcardPattern('https://shop.example.com', 'https://*.example.com*'),
    'second glued star must invalidate the pattern'
);

$assertTrue(
    CorsConfig::originMatchesWildcardPattern('https://shop.example.com', 'https://*.example.com'),
    'whole-label star keeps working'
);
$assertTrue(
    CorsConfig::originMatchesWildcardPattern('https://api.shop.example.com', 'https://*.*.example.com'),
    'multi-label whole stars keep working'
);
$assertTrue(
    CorsConfig::isOriginAllowed('https://shop.example.com', ['https://*.example.com']),
    'isOriginAllowed keeps whole-label matching'
);
$assertTrue(
    CorsConfig::isOriginAllowed('https://exact.example.com', ['https://exact.example.com']),
    'exact origin allowlist unchanged'
);

// Exact repro call from the issue: no explicit allow_credentials argument.
$issueConfig = CorsConfig::normalizeCorsConfig(['allowed_origins' => ['https://example.com*']]);
$assertTrue($issueConfig['allow_credentials'], 'issue repro: credentials stay true for the allowlist');
$assertFalse(
    CorsConfig::isOriginAllowed('https://example.com-evil', $issueConfig['allowed_origins']),
    'issue repro: evil origin not allowed after normalization'
);

// --- Middleware headers ---

final class HeaderCapturingCorsMiddleware extends CorsMiddleware
{
    /** @var list<string> */
    public array $headers = [];

    protected function emitHeader(string $header): void
    {
        $this->headers[] = $header;
    }

    /**
     * @return list<string>
     */
    public function headersFor(string $method, string $origin): array
    {
        $this->headers = [];
        $_SERVER['REQUEST_METHOD'] = $method;
        $_SERVER['HTTP_ORIGIN'] = $origin;
        $this->handle([]);

        return $this->headers;
    }
}

$hasHeader = static function (array $headers, string $prefix): bool {
    foreach ($headers as $header) {
        if (str_starts_with($header, $prefix)) {
            return true;
        }
    }

    return false;
};

$middleware = new HeaderCapturingCorsMiddleware([
    'allowed_origins' => [$glued],
    'allow_credentials' => true,
]);

$evilHeaders = $middleware->headersFor('GET', 'https://example.com-evil');
$assertFalse($hasHeader($evilHeaders, 'Access-Control-Allow-Origin:'), 'evil origin: no Allow-Origin header');
$assertFalse($hasHeader($evilHeaders, 'Access-Control-Allow-Credentials:'), 'evil origin: no Allow-Credentials header');
$assertFalse($hasHeader($evilHeaders, 'Vary:'), 'evil origin: no Vary header');

$preflightHeaders = $middleware->headersFor('OPTIONS', 'https://example.com-evil');
$assertFalse($hasHeader($preflightHeaders, 'Access-Control-Allow-Origin:'), 'evil preflight: no Allow-Origin header');
$assertFalse($hasHeader($preflightHeaders, 'Access-Control-Allow-Credentials:'), 'evil preflight: no credentials');

$allowedMiddleware = new HeaderCapturingCorsMiddleware([
    'allowed_origins' => ['https://*.example.com'],
    'allow_credentials' => true,
]);

$goodHeaders = $allowedMiddleware->headersFor('GET', 'https://shop.example.com');
$assertTrue($hasHeader($goodHeaders, 'Access-Control-Allow-Origin: https://shop.example.com'), 'allowed origin reflected');
$assertTrue($hasHeader($goodHeaders, 'Access-Control-Allow-Credentials: true'), 'allowed origin gets credentials');
$assertTrue($hasHeader($goodHeaders, 'Vary: Origin'), 'allowed origin sets Vary: Origin');

fwrite(STDOUT, "OK CorsWildcardLabelTest\n");
exit(0);