<?php

/**
 * #931: no API or storefront response may carry exception details.
 *
 * Run: php tests/ApiDebugLeakTest.php
 */

declare(strict_types=1);

$fail = static function (string $message): never {
    fwrite(STDERR, "FAIL: {$message}\n");
    exit(1);
};

$root = dirname(__DIR__, 4);
$api = (string) file_get_contents($root . '/assets/components/minishop3/api.php');
if (!str_contains($api, 'ApiDebugPolicy::class')) {
    $fail('api.php must gate debug output through ApiDebugPolicy (#931)');
}
if (!str_contains($api, "class_exists(\$policyClass, false)")) {
    $fail('api.php must load the policy defensively before the autoloader exists (#931)');
}
if (str_contains($api, "getOption('debug'")) {
    $fail('api.php must not expose details based on the global MODX debug setting (#931)');
}
if (!str_contains($api, "'message' => 'Internal server error'")) {
    $fail('api.php must keep the generic error message (#931)');
}

$policy = (string) file_get_contents($root . '/core/components/minishop3/src/Utils/ApiDebugPolicy.php');
foreach (['hasSessionContext', 'contextTokens', "'web'", 'modx.mgr.user.token'] as $needle) {
    if (!str_contains($policy, $needle)) {
        $fail("ApiDebugPolicy must verify a genuine manager login and reject web requests: missing {$needle} (#931)");
    }
}

// Scan every PHP source file, not a hand-maintained list: a new controller
// must not silently become a leak (#931 review).
$files = [];
foreach (['/core/components/minishop3/src', '/core/components/minishop3/elements/snippets'] as $relative) {
    $directory = $root . $relative;
    if (!is_dir($directory)) {
        $fail("Missing {$directory}");
    }
    $iterator = new RecursiveIteratorIterator(new RecursiveDirectoryIterator($directory, FilesystemIterator::SKIP_DOTS));
    foreach ($iterator as $file) {
        if ($file->isFile() && $file->getExtension() === 'php') {
            $files[] = $file->getPathname();
        }
    }
}
$files[] = $root . '/core/components/minishop3/config/routes/manager.php';
$files[] = $root . '/assets/components/minishop3/api.php';

$leakPattern = "/(?:Response::error|->failure|->error)\s*\(\s*[^;]{0,120}->getMessage\(\)/";
$concatPattern = "/['\"][^'\"\n]{0,120}['\"]\s*\.\s*\\\$[a-zA-Z_]+->getMessage\(\)/";

foreach ($files as $path) {
    $source = (string) file_get_contents($path);
    $lines = explode("\n", $source);
    foreach ($lines as $index => $line) {
        if (!str_contains($line, 'getMessage()')) {
            continue;
        }
        // Logging / lexicon-key / comment lines are safe: details stay server-side.
        if (preg_match('/(->log\s*\(|LOG_LEVEL|getLexiconKey|getTraceAsString|\/\/|^\s*\*)/', $line) === 1) {
            continue;
        }
        $nearby = implode("\n", array_slice($lines, max(0, $index - 3), 4));
        if (preg_match('/(->log\s*\(|LOG_LEVEL)/', $nearby) === 1) {
            continue;
        }
        if (preg_match($leakPattern, $line) === 1 || preg_match($concatPattern, $line) === 1) {
            $fail(str_replace($root . '/', '', $path) . ' returns exception text to clients (#931)');
        }
    }
}

foreach (['ru', 'en'] as $language) {
    $lexiconPath = $root . "/core/components/minishop3/lexicon/{$language}/setting.inc.php";
    $lexicon = (string) file_get_contents($lexiconPath);
    if (!str_contains($lexicon, 'setting_ms3_api_debug_desc')) {
        $fail("{$language} lexicon missing ms3_api_debug description (#931)");
    }
    $managerWord = $language === 'ru' ? 'менеджеру' : 'manager';
    if (!str_contains($lexicon, $managerWord)) {
        $fail("{$language} ms3_api_debug description must state that output is manager-only (#931)");
    }
}

fwrite(STDOUT, "OK ApiDebugLeakTest (#931)\n");
exit(0);
