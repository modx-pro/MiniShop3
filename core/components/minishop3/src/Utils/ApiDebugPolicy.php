<?php

declare(strict_types=1);

namespace MiniShop3\Utils;

use MODX\Revolution\modX;

/**
 * Policy for exposing exception details in API responses (#931).
 *
 * The global MODX `debug` setting is not enough: it is often left enabled
 * accidentally and must never disclose file paths, line numbers or traces to
 * anonymous Web API clients. Both the dedicated MiniShop3 setting and a real
 * manager login are required.
 *
 * MODX can synthesise mgr context tokens from legacy `$_SESSION['mgrValidated']`
 * and attribute them to the *current* (web) user. A genuine mgr login always
 * carries `$_SESSION['modx.mgr.user.token']`, so that token is required too.
 * Requests handled in the web context are always denied.
 */
final class ApiDebugPolicy
{
    public static function allowed(modX $modx): bool
    {
        if (!$modx->getOption('ms3_api_debug', null, false)) {
            return false;
        }

        $context = $modx->context !== null ? (string) $modx->context->get('key') : '';
        if ($context === '' || $context === 'web') {
            return false;
        }

        // A legacy mgrValidated flag alone must never count as a manager login.
        if (empty($_SESSION['modx.mgr.user.token'])) {
            return false;
        }

        $managerId = (int) ($_SESSION['modx.user.contextTokens']['mgr'] ?? 0);
        $user = $modx->user;
        if ($managerId <= 0 || $user === null || (int) $user->get('id') !== $managerId) {
            return false;
        }

        return $user->isAuthenticated('mgr') && $user->hasSessionContext('mgr');
    }
}
