<?php

namespace MiniShop3\Services\Customer;

use MiniShop3\Controllers\Auth\AuthProviderInterface;
use MiniShop3\Controllers\Auth\PasswordAuthProvider;
use MiniShop3\Model\msCustomer;
use MiniShop3\Model\msCustomerToken;
use MiniShop3\Services\Cart\CartDraftContext;
use MiniShop3\Services\Order\OrderAddressManager;
use MiniShop3\Services\Order\OrderDraftManager;
use MiniShop3\Services\TokenService;
use MiniShop3\Utils\CookieHelper;
use MiniShop3\Utils\SessionHelper;
use MODX\Revolution\modX;

/**
 * AuthManager - central authentication service
 *
 * Manages registration and usage of authentication providers.
 * Pattern: Strategy + Registry.
 *
 * Example usage:
 * ```php
 * $authManager = $modx->services->get('ms3_auth_manager');
 *
 * // Register provider
 * $authManager->registerProvider(new PasswordAuthProvider($modx));
 * $authManager->registerProvider(new SmsAuthProvider($modx));
 *
 * // Authenticate (automatically selects suitable provider)
 * $customer = $authManager->authenticate([
 *     'email' => 'user@example.com',
 *     'password' => 'secret123'
 * ]);
 *
 * if ($customer) {
 *     $token = $authManager->createToken($customer, 'api', 86400);
 * }
 * ```
 *
 * @package MiniShop3\Services
 */
class AuthManager
{
    /** @var modX */
    protected modX $modx;

    /** @var AuthProviderInterface[] Registered authentication providers */
    protected array $providers = [];

    /** Last authenticate() failure: invalid_credentials|blocked|inactive|none */
    protected string $lastAuthFailure = 'none';

    /**
     * @param modX $modx
     */
    public function __construct(modX $modx)
    {
        $this->modx = $modx;

        $this->registerProvider(new PasswordAuthProvider($modx));
    }

    /**
     * Reason of the last failed authenticate() call.
     */
    public function getLastAuthFailure(): string
    {
        return $this->lastAuthFailure;
    }

    /**
     * Register authentication provider
     *
     * @param AuthProviderInterface $provider
     * @return void
     */
    public function registerProvider(AuthProviderInterface $provider): void
    {
        $name = $provider->getName();
        $this->providers[$name] = $provider;

        $this->modx->log(
            modX::LOG_LEVEL_INFO,
            "[AuthManager] Registered auth provider: {$name}"
        );
    }

    /**
     * Get provider by name
     *
     * @param string $name Provider name (password, sms, oauth_google, etc.)
     * @return AuthProviderInterface|null
     */
    public function getProvider(string $name): ?AuthProviderInterface
    {
        return $this->providers[$name] ?? null;
    }

    /**
     * Get all registered providers
     *
     * @return AuthProviderInterface[]
     */
    public function getProviders(): array
    {
        return $this->providers;
    }

    /**
     * Authenticate with automatic provider selection
     *
     * Iterates through registered providers, finds the first one that
     * supports the provided credentials (via supports() method), and invokes it.
     *
     * @param array $credentials Authentication data
     * @return msCustomer|null Customer on success, null on error
     */
    public function authenticate(array $credentials): ?msCustomer
    {
        $this->lastAuthFailure = 'invalid_credentials';

        foreach ($this->providers as $provider) {
            if ($provider->supports($credentials)) {
                $this->modx->log(
                    modX::LOG_LEVEL_DEBUG,
                    "[AuthManager] Using provider: {$provider->getName()}"
                );

                $customer = $provider->authenticate($credentials);

                if ($customer) {
                    if (CustomerAccess::isAccessDenied($customer)) {
                        $inactive = !$customer->get('is_active');
                        $this->lastAuthFailure = $inactive ? 'inactive' : 'blocked';
                        $blockedUntil = $customer->get('blocked_until');
                        $this->modx->log(
                            modX::LOG_LEVEL_WARN,
                            $inactive
                                ? "[AuthManager] Customer #{$customer->id} is not active"
                                : "[AuthManager] Customer #{$customer->id} is blocked"
                                    . ($blockedUntil ? " until {$blockedUntil}" : ' (permanent)')
                        );

                        return null;
                    }

                    if (CustomerAccess::isLockoutExpired($customer)) {
                        CustomerAccess::liftTimedLockout($customer);
                    }

                    $customer->set('last_login_at', date('Y-m-d H:i:s'));
                    $customer->set('failed_login_attempts', 0);
                    if (!$customer->save()) {
                        $this->modx->log(
                            modX::LOG_LEVEL_ERROR,
                            "[AuthManager] Failed to persist last_login for customer #{$customer->id}"
                        );
                    }

                    $this->lastAuthFailure = 'none';
                    $this->modx->log(
                        modX::LOG_LEVEL_INFO,
                        "[AuthManager] Customer #{$customer->id} authenticated via {$provider->getName()}"
                    );

                    return $customer;
                }
            }
        }

        $this->modx->log(
            modX::LOG_LEVEL_WARN,
            "[AuthManager] No provider found for credentials or authentication failed"
        );

        return null;
    }

    /**
     * Bind authenticated customer to a fresh API token, session, cookie, and draft order.
     *
     * Always mints a new token (anti session-fixation). Guest/own previous token may
     * transfer the draft cart, then the old token row is removed so a planted cookie
     * cannot keep access after login.
     *
     * @return array{token: string, expires_at: string}|null
     */
    public function establishCustomerSession(msCustomer $customer): ?array
    {
        SessionHelper::ensureActive();

        $ttl = (int)$this->modx->getOption('ms3_customer_token_ttl', null, 86400);

        /** @var TokenService $tokenService */
        $tokenService = $this->modx->services->get('ms3_token_service');
        $previousToken = $tokenService->getBindableTokenString();

        $previousTokenObj = null;
        if ($previousToken !== '') {
            // Hash-first lookup, then legacy plaintext fallback (transition, #927).
            $previousTokenObj = $this->modx->getObject(msCustomerToken::class, [
                'token_hash' => hash('sha256', $previousToken),
                'type' => msCustomerToken::TYPE_API,
            ]);
            if (!$previousTokenObj) {
                $previousTokenObj = $this->modx->getObject(msCustomerToken::class, [
                    'token' => $previousToken,
                    'type' => msCustomerToken::TYPE_API,
                ]);
            }
        }

        // Always rotate API token on login/register (do not upgrade a planted guest token).
        $tokenObj = $tokenService->persistApiToken((int)$customer->id, null, $ttl);
        if (!$tokenObj) {
            return null;
        }

        $tokenString = (string)$tokenObj->get('token');

        /** @var OrderDraftManager $draftManager */
        $draftManager = $this->modx->services->get('ms3_order_draft_manager');

        $previousCustomerId = $previousTokenObj
            ? (int)$previousTokenObj->get('customer_id')
            : -1;

        if (
            $previousToken !== ''
            && $previousToken !== $tokenString
            && self::canTransferCartFromToken($previousCustomerId, (int)$customer->id)
        ) {
            if (!$draftManager->transferDraftToToken($previousToken, $tokenString, (int)$customer->id)) {
                $this->modx->log(
                    modX::LOG_LEVEL_WARN,
                    "[AuthManager] transferDraftToToken failed for customer #{$customer->id}"
                );
            }
        } elseif (!$draftManager->bindDraftToCustomer($tokenString, (int)$customer->id)) {
            $this->modx->log(
                modX::LOG_LEVEL_WARN,
                "[AuthManager] bindDraftToCustomer failed for customer #{$customer->id}"
            );
        }

        // Always drop the previous browser token so a planted/old cookie cannot keep access.
        if ($previousTokenObj && $previousToken !== $tokenString) {
            $previousTokenObj->remove();
        }

        if (session_status() === PHP_SESSION_ACTIVE) {
            session_regenerate_id(true);
        }

        $this->prefillOrderDraftFromCustomer($customer, $tokenString, $draftManager);

        return [
            'token' => $tokenString,
            'expires_at' => $tokenObj->get('expires_at'),
        ];
    }

    /**
     * Copy empty profile fields from the authenticated customer into their draft order.
     *
     * Failures are logged and must not block login/register.
     */
    private function prefillOrderDraftFromCustomer(
        msCustomer $customer,
        string $token,
        OrderDraftManager $draftManager
    ): void {
        if ($token === '' || !$this->modx->services->has('ms3_order_address_manager')) {
            return;
        }

        try {
            $pageCtx = $this->modx->context->key ?? CartDraftContext::DEFAULT_CONTEXT;
            $ctx = CartDraftContext::resolve($this->modx, $pageCtx);
            $draft = $draftManager->findDraftByToken($token, $ctx);
            if (!$draft) {
                return;
            }

            /** @var OrderAddressManager $addressManager */
            $addressManager = $this->modx->services->get('ms3_order_address_manager');
            $addressManager->prefillProfileFieldsFromCustomer($draft, $customer);
        } catch (\Throwable $e) {
            $this->modx->log(
                modX::LOG_LEVEL_ERROR,
                '[AuthManager] prefillOrderDraftFromCustomer failed for customer #'
                . (int) $customer->get('id') . ': ' . $e->getMessage()
            );
        }
    }

    /**
     * Bind API token after verified identity (email verify, etc.).
     *
     * @return array{token: string, expires_at: string|null}|null
     */
    public function establishApiSession(msCustomer $customer): ?array
    {
        return $this->establishCustomerSession($customer);
    }

    /**
     * End storefront session: revoke API tokens, mint guest token, refresh session id.
     *
     * Used by Web API Logout and snippet `?action=logout` so cookie restore cannot re-auth.
     *
     * @return bool false when anonymous token could not be persisted
     */
    public function logoutCurrentCustomer(): bool
    {
        SessionHelper::ensureActive();

        /** @var TokenService $tokenService */
        $tokenService = $this->modx->services->get('ms3_token_service');
        $tokenService->restoreSessionFromCookie();

        $customerId = (int)($_SESSION['ms3']['customer_id'] ?? 0);
        if ($customerId > 0) {
            /** @var msCustomer|null $customer */
            $customer = $this->modx->getObject(msCustomer::class, $customerId);
            if ($customer) {
                $this->revokeTokens($customer, msCustomerToken::TYPE_API);
                $this->modx->log(
                    modX::LOG_LEVEL_INFO,
                    "[AuthManager] Customer #{$customer->id} logged out"
                );
            }
        } else {
            $orphanToken = $tokenService->getBindableTokenString();
            if ($orphanToken !== '') {
                // Hash-first lookup, then legacy plaintext fallback (transition, #927).
                $tokenObj = $this->modx->getObject(msCustomerToken::class, [
                    'token_hash' => hash('sha256', $orphanToken),
                    'type' => msCustomerToken::TYPE_API,
                ]);
                if (!$tokenObj) {
                    $tokenObj = $this->modx->getObject(msCustomerToken::class, [
                        'token' => $orphanToken,
                        'type' => msCustomerToken::TYPE_API,
                    ]);
                }
                if ($tokenObj) {
                    $tokenObj->remove();
                }
            }
        }

        if (isset($_SESSION['ms3'])) {
            unset(
                $_SESSION['ms3']['customer_id'],
                $_SESSION['ms3']['customer_token'],
                $_SESSION['ms3']['customer_token_expires']
            );
        }
        CookieHelper::clearTokenCookie($this->modx);

        $guest = $tokenService->persistApiToken(0);
        if (!$guest) {
            $this->modx->log(
                modX::LOG_LEVEL_ERROR,
                '[AuthManager] logoutCurrentCustomer failed to mint anonymous token'
            );
            return false;
        }

        if (session_status() === PHP_SESSION_ACTIVE) {
            session_regenerate_id(true);
        }

        return true;
    }

    /**
     * After API tokens were revoked, drop local PHP session/cookie if it belonged to that customer.
     */
    public function invalidateLocalSessionForCustomer(msCustomer $customer): void
    {
        SessionHelper::ensureActive();

        if ((int)($_SESSION['ms3']['customer_id'] ?? 0) !== (int)$customer->id) {
            return;
        }

        if (isset($_SESSION['ms3'])) {
            unset(
                $_SESSION['ms3']['customer_id'],
                $_SESSION['ms3']['customer_token'],
                $_SESSION['ms3']['customer_token_expires']
            );
        }
        CookieHelper::clearTokenCookie($this->modx);

        /** @var TokenService $tokenService */
        $tokenService = $this->modx->services->get('ms3_token_service');
        $tokenService->persistApiToken(0);

        if (session_status() === PHP_SESSION_ACTIVE) {
            session_regenerate_id(true);
        }
    }

    /**
     * Whether cart/draft may be moved from a previous API token onto the new login token.
     *
     * @param int $tokenCustomerId -1 when no token row exists
     */
    public static function canTransferCartFromToken(int $tokenCustomerId, int $loggingInCustomerId): bool
    {
        if ($tokenCustomerId < 0) {
            return false;
        }

        return $tokenCustomerId === 0 || $tokenCustomerId === $loggingInCustomerId;
    }

    /**
     * @deprecated Use canTransferCartFromToken(); kept for call-site compatibility in tests.
     */
    public static function canReuseApiToken(int $tokenCustomerId, int $loggingInCustomerId): bool
    {
        return self::canTransferCartFromToken($tokenCustomerId, $loggingInCustomerId);
    }

    /**
     * Canonical email normalization for lookup and storage.
     */
    public static function normalizeEmail(string $email): string
    {
        return strtolower(trim($email));
    }

    /**
     * Lookup customer by normalized email, then legacy mixed-case exact match.
     *
     * Cheap path: no case-insensitive scan. Use findCustomerByEmailIncludingLegacyCase()
     * where a miss must not silently lose the customer (#1108).
     *
     * @param int|null $excludeCustomerId Ignore this customer (profile email change)
     */
    public function findCustomerByEmail(string $email, ?int $excludeCustomerId = null): ?msCustomer
    {
        $normalized = self::normalizeEmail($email);
        if ($normalized === '') {
            return null;
        }

        /** @var msCustomer|null $customer */
        $customer = $this->modx->getObject(
            msCustomer::class,
            $this->withExcludedCustomer(['email' => $normalized], $excludeCustomerId)
        );
        if ($customer) {
            return $customer;
        }

        $raw = trim($email);
        if ($raw !== '' && $raw !== $normalized) {
            /** @var msCustomer|null $legacy */
            $legacy = $this->modx->getObject(
                msCustomer::class,
                $this->withExcludedCustomer(['email' => $raw], $excludeCustomerId)
            );
            if ($legacy) {
                return $legacy;
            }
        }

        return null;
    }

    /**
     * findCustomerByEmail() plus a last-resort case-insensitive match (#1108).
     *
     * Needed where a legacy `User@Example.COM` row must be found from the
     * canonical address on a case-sensitive collation: password recovery,
     * verification resend, profile email availability. The fallback scans by
     * LOWER(email) (no index), so do not use it on brute-force paths.
     */
    public function findCustomerByEmailIncludingLegacyCase(
        string $email,
        ?int $excludeCustomerId = null
    ): ?msCustomer {
        return $this->findCustomerByEmail($email, $excludeCustomerId)
            ?? $this->findCustomerByEmailCaseInsensitive(self::normalizeEmail($email), $excludeCustomerId);
    }

    /**
     * Add the current-customer exclusion to an email lookup criteria.
     *
     * @param array<string, mixed> $criteria
     * @return array<string, mixed>
     */
    private function withExcludedCustomer(array $criteria, ?int $excludeCustomerId): array
    {
        if ($excludeCustomerId !== null) {
            $criteria['id:!='] = $excludeCustomerId;
        }

        return $criteria;
    }

    /**
     * Last-resort case-insensitive match for rows stored before normalization (#1108).
     *
     * On a case-sensitive collation the canonical address cannot find a legacy
     * `User@Example.COM` row by exact comparison. LOWER(email) cannot use the email
     * index, so this runs only after every exact lookup misses.
     *
     * Duplicates that differ only by case are ordered by id ASC: the result is
     * deterministic (oldest row) instead of whatever the storage returns first.
     *
     * @param string $normalized Output of normalizeEmail()
     */
    protected function findCustomerByEmailCaseInsensitive(
        string $normalized,
        ?int $excludeCustomerId = null
    ): ?msCustomer {
        $query = $this->modx->newQuery(msCustomer::class);
        $query->where('LOWER(email) = ' . $this->modx->quote($normalized));
        if ($excludeCustomerId !== null) {
            $query->where(['id:!=' => $excludeCustomerId]);
        }
        $query->sortby('id', 'ASC');
        $query->limit(1);

        /** @var msCustomer|null $customer */
        $customer = $this->modx->getObject(msCustomer::class, $query);

        return $customer ?: null;
    }

    /**
     * Whether some other customer already owns the email address.
     *
     * Includes the legacy case-insensitive fallback (#1108).
     */
    public function isEmailTaken(string $email, ?int $excludeCustomerId = null): bool
    {
        return $this->findCustomerByEmailIncludingLegacyCase($email, $excludeCustomerId) !== null;
    }

    /**
     * Create token for customer
     *
     * @param msCustomer $customer
     * @param string $type Token type (api, refresh, magic_link, email_verification, password_reset)
     * @param int $ttl TTL in seconds (default 24 hours)
     * @return msCustomerToken|null
     */
    public function createToken(msCustomer $customer, string $type = 'api', int $ttl = 86400): ?msCustomerToken
    {
        if ($type === msCustomerToken::TYPE_API) {
            /** @var TokenService $tokenService */
            $tokenService = $this->modx->services->get('ms3_token_service');

            return $tokenService->persistApiToken((int)$customer->id, null, $ttl);
        }

        /** @var msCustomerToken $token */
        $token = $this->modx->newObject(msCustomerToken::class);

        $tokenString = bin2hex(random_bytes(32));
        $expiresAt = date('Y-m-d H:i:s', time() + $ttl);

        $token->set('customer_id', $customer->id);
        // Store only the hash; plaintext is held in memory for this request (#927).
        $token->set('token_hash', hash('sha256', $tokenString));
        $token->set('token', '');
        $token->set('type', $type);
        $token->set('expires_at', $expiresAt);

        if ($token->save()) {
            $token->setPlainToken($tokenString);
            $this->modx->log(
                modX::LOG_LEVEL_INFO,
                "[AuthManager] Created {$type} token for customer #{$customer->id}, expires: {$expiresAt}"
            );
            return $token;
        }

        $this->modx->log(
            modX::LOG_LEVEL_ERROR,
            "[AuthManager] Failed to create token for customer #{$customer->id}"
        );

        return null;
    }

    /**
     * Validate token and get customer
     *
     * Looks up by SHA-256 hash first (`token_hash`). Falls back to plaintext
     * `token` column for transition period (old tokens).
     *
     * @param string $tokenString Token string
     * @param string $type Token type (api, refresh, magic_link, email_verification, password_reset)
     * @return msCustomer|null
     */
    public function validateToken(string $tokenString, string $type = 'api'): ?msCustomer
    {
        // After #927 the legacy `token` column is empty for all new rows and is
        // no longer UNIQUE. An empty input must never match an arbitrary row.
        if ($tokenString === '') {
            return null;
        }

        // 1. Try hash lookup (new tokens)
        $token = $this->modx->getObject(msCustomerToken::class, [
            'token_hash' => hash('sha256', $tokenString),
            'type' => $type,
        ]);

        // 2. Fallback to plaintext token (transition period / old tokens)
        if (!$token) {
            $token = $this->modx->getObject(msCustomerToken::class, [
                'token' => $tokenString,
                'type' => $type,
            ]);
        }

        if (!$token) {
            $this->modx->log(
                modX::LOG_LEVEL_DEBUG,
                "[AuthManager] Token not found (type: {$type})"
            );
            return null;
        }

        if ($token->isExpired()) {
            $this->modx->log(
                modX::LOG_LEVEL_DEBUG,
                "[AuthManager] Token expired (type: {$type})"
            );
            $token->remove();
            return null;
        }

        if (in_array($type, ['magic_link', 'email_verification']) && $token->get('used_at')) {
            $this->modx->log(
                modX::LOG_LEVEL_DEBUG,
                "[AuthManager] Token already used (type: {$type})"
            );
            return null;
        }

        /** @var msCustomer $customer */
        $customer = $token->getOne('Customer');

        if (!$customer) {
            $this->modx->log(
                modX::LOG_LEVEL_ERROR,
                "[AuthManager] Customer not found for token (type: {$type})"
            );
            return null;
        }

        $token->setPlainToken($tokenString);

        if (in_array($type, ['magic_link', 'email_verification'])) {
            $token->set('used_at', date('Y-m-d H:i:s'));
            $token->save();
        }

        return $customer;
    }

    /**
     * Revoke all customer tokens of specific type
     *
     * @param msCustomer $customer
     * @param string|null $type Token type (null = all types)
     * @return int Number of revoked tokens
     */
    public function revokeTokens(msCustomer $customer, ?string $type = null): int
    {
        $criteria = ['customer_id' => $customer->id];
        if ($type) {
            $criteria['type'] = $type;
        }

        $tokens = $this->modx->getCollection(msCustomerToken::class, $criteria);
        $count = 0;

        foreach ($tokens as $token) {
            if ($token->remove()) {
                $count++;
            }
        }

        $this->modx->log(
            modX::LOG_LEVEL_INFO,
            "[AuthManager] Revoked {$count} tokens for customer #{$customer->id}" . ($type ? " (type: {$type})" : '')
        );

        return $count;
    }

    /**
     * Clean up expired tokens (for cron)
     *
     * @return int Number of deleted tokens
     */
    public function cleanupExpiredTokens(): int
    {
        $now = date('Y-m-d H:i:s');

        $tokens = $this->modx->getCollection(msCustomerToken::class, [
            'expires_at:<' => $now,
        ]);

        $count = 0;
        foreach ($tokens as $token) {
            if ($token->remove()) {
                $count++;
            }
        }

        if ($count > 0) {
            $this->modx->log(
                modX::LOG_LEVEL_INFO,
                "[AuthManager] Cleaned up {$count} expired tokens"
            );
        }

        return $count;
    }

    /**
     * Handle failed login attempt
     *
     * Increments failed attempts counter, blocks customer when limit exceeded
     *
     * @param msCustomer $customer
     * @return void
     */
    public function handleFailedLogin(msCustomer $customer): void
    {
        if (CustomerAccess::isLockoutExpired($customer)) {
            CustomerAccess::liftTimedLockout($customer);
            $customer->set('failed_login_attempts', 0);
        }

        // Permanent manager block must keep empty blocked_until so ForgotPassword
        // still treats the account as manually blocked (#747), not as a timed lockout.
        if ((bool) $customer->get('is_blocked') && !CustomerAccess::hasTimedLockout($customer)) {
            return;
        }

        $maxAttempts = (int)$this->modx->getOption('ms3_customer_max_login_attempts', null, 5);
        $blockDuration = (int)$this->modx->getOption('ms3_customer_block_duration', null, 3600);

        $attempts = $customer->get('failed_login_attempts') + 1;
        $customer->set('failed_login_attempts', $attempts);

        if ($attempts >= $maxAttempts) {
            $blockedUntil = date('Y-m-d H:i:s', time() + $blockDuration);
            $customer->set('is_blocked', true);
            $customer->set('blocked_until', $blockedUntil);

            $this->modx->log(
                modX::LOG_LEVEL_WARN,
                "[AuthManager] Customer #{$customer->id} blocked until {$blockedUntil} due to {$attempts} failed attempts"
            );
        }

        if (!$customer->save()) {
            $this->modx->log(
                modX::LOG_LEVEL_ERROR,
                "[AuthManager] Failed to persist failed_login_attempts for customer #{$customer->id}"
            );
        }
    }

    /**
     * Record failed login by normalized/legacy email when the account exists.
     */
    public function handleFailedLoginByEmail(string $email): void
    {
        $customer = $this->findCustomerByEmail($email);
        if ($customer) {
            $this->handleFailedLogin($customer);
        }
    }
}
