<?php

/**
 * #1108: customer email lookup must be normalized and support legacy mixed-case
 * rows on case-sensitive collations (utf8mb4_bin / utf8mb4_0900_as_cs).
 *
 * Covers ForgotPassword, ResendVerification, AuthManager::isEmailTaken() and
 * CustomerProfileController::isEmailAvailable() with an exact-match customer stub.
 *
 * Run: php tests/CustomerEmailLookupNormalizationTest.php
 */

declare(strict_types=1);

namespace MODX\Revolution\Processors {
    if (!class_exists(Processor::class, false)) {
        /**
         * Minimal MODX processor base: properties + connector envelope.
         */
        class Processor
        {
            /** @var mixed */
            public $modx;

            /** @var array<string, mixed> */
            protected array $properties;

            /**
             * @param mixed $modx
             * @param array<string, mixed> $properties
             */
            public function __construct($modx, array $properties = [])
            {
                $this->modx = $modx;
                $this->properties = $properties;
            }

            /**
             * @param mixed $default
             * @return mixed
             */
            public function getProperty($key, $default = null)
            {
                return $this->properties[$key] ?? $default;
            }

            /**
             * @param mixed $object
             */
            public function success($message = '', $object = null): array
            {
                return ['success' => true, 'message' => $message, 'object' => $object];
            }

            /**
             * @param mixed $object
             */
            public function failure($message = '', $object = null): array
            {
                return ['success' => false, 'message' => $message, 'object' => $object];
            }
        }
    }
}

namespace {
    require __DIR__ . '/../vendor/autoload.php';
    require __DIR__ . '/support/xpdo_stub.php';
    require __DIR__ . '/support/xpdo_om_stub.php';
    require __DIR__ . '/stubs/ModxStub.php';
    require __DIR__ . '/stubs/FakeMsCustomer.php';

    use MiniShop3\Controllers\Api\Web\CustomerProfileController;
    use MiniShop3\Model\msCustomer;
    use MiniShop3\Model\msCustomerToken;
    use MiniShop3\Processors\Api\Customer\ForgotPassword;
    use MiniShop3\Processors\Api\Customer\ResendVerification;
    use MiniShop3\Router\HttpStatus;
    use MiniShop3\Services\Customer\AuthManager;
    use MiniShop3\Tests\Stubs\FakeMsCustomer;
    use MODX\Revolution\modX;

    $fail = static function (string $message): never {
        fwrite(STDERR, "FAIL: {$message}\n");
        exit(1);
    };

    $assertSame = static function ($expected, $actual, string $label) use ($fail): void {
        if ($actual !== $expected) {
            $fail(sprintf(
                "%s:\nexpected: %s\nactual:   %s",
                $label,
                var_export($expected, true),
                var_export($actual, true)
            ));
        }
    };

    /**
     * Minimal xPDOQuery double: records where()/limit() for the getObject stub.
     */
    final class EmailQueryStub
    {
        /** @var list<mixed> */
        public array $conditions = [];

        /** @var array{0: string, 1: string}|null */
        public ?array $sortby = null;

        public ?int $limit = null;

        /**
         * @param mixed $conditions
         * @param mixed $binding
         */
        public function where($conditions, $conjunction = null, $binding = null, $condGroup = 0): self
        {
            $this->conditions[] = $conditions;

            return $this;
        }

        public function sortby(string $column, string $direction = 'ASC'): self
        {
            $this->sortby = [$column, $direction];

            return $this;
        }

        public function limit(int $limit): self
        {
            $this->limit = $limit;

            return $this;
        }
    }

    /**
     * modX stub with EXACT (case-sensitive) email matching, like utf8mb4_bin.
     */
    final class CaseSensitiveModx extends modX
    {
        /** @var array<int, msCustomer> */
        public array $customers = [];

        public ?EmailQueryStub $lastQuery = null;

        public function __construct()
        {
            parent::__construct();

            $this->services = new class {
                public ?object $rateLimiter = null;
                public ?object $authManager = null;
                public ?object $emailVerification = null;

                public function has(string $key): bool
                {
                    return $this->get($key) !== null;
                }

                public function get(string $key): mixed
                {
                    return match ($key) {
                        'ms3_rate_limiter' => $this->rateLimiter,
                        'ms3_auth_manager' => $this->authManager,
                        'ms3_email_verification_service' => $this->emailVerification,
                        default => null,
                    };
                }
            };
        }

        public function newQuery($className, $criteria = null, $cacheFlag = true): EmailQueryStub
        {
            return $this->lastQuery = new EmailQueryStub();
        }

        /**
         * @param mixed $string
         * @param mixed $parameter_type
         */
        public function quote($string, $parameter_type = \PDO::PARAM_STR): string
        {
            return "'" . str_replace("'", "''", (string) $string) . "'";
        }

        /**
         * @param mixed $criteria Array criteria or EmailQueryStub
         */
        public function getObject($className, $criteria = '', bool $cacheFlag = true): ?object
        {
            if ($className !== msCustomer::class) {
                return null;
            }

            $email = null;
            $excludeId = null;
            $caseInsensitive = false;

            if ($criteria instanceof EmailQueryStub) {
                $caseInsensitive = true;
                foreach ($criteria->conditions as $condition) {
                    if (is_string($condition) && preg_match("/^LOWER\\(email\\) = '(.*)'$/s", $condition, $match)) {
                        $email = str_replace("''", "'", $match[1]);
                    } elseif (is_array($condition)) {
                        if (isset($condition['id:!='])) {
                            $excludeId = (int) $condition['id:!='];
                        }
                        if (isset($condition['email'])) {
                            $email = (string) $condition['email'];
                        }
                    }
                }
                if ($criteria->sortby === ['id', 'ASC']) {
                    ksort($this->customers);
                }
            } elseif (is_array($criteria)) {
                $email = isset($criteria['email']) ? (string) $criteria['email'] : null;
                $excludeId = isset($criteria['id:!=']) ? (int) $criteria['id:!='] : null;
            }

            foreach ($this->customers as $customer) {
                $stored = (string) $customer->get('email');
                if ($email !== null) {
                    $matches = $caseInsensitive ? strtolower($stored) === $email : $stored === $email;
                    if (!$matches) {
                        continue;
                    }
                }
                if ($excludeId !== null && (int) $customer->get('id') === $excludeId) {
                    continue;
                }

                return $customer;
            }

            return null;
        }
    }

    /**
     * Rate limiter double: real per-bucket counting, records identifiers.
     */
    final class RecordingRateLimiter
    {
        /** @var array<string, int> */
        public array $attempts = [];

        /** @var list<array{action: string, identifier: string}> */
        public array $calls = [];

        public function check(string $action, string $identifier, int $maxAttempts, int $windowSeconds): bool
        {
            $this->calls[] = ['action' => $action, 'identifier' => $identifier];
            $key = $action . '|' . $identifier;
            $this->attempts[$key] = ($this->attempts[$key] ?? 0) + 1;

            return $this->attempts[$key] <= $maxAttempts;
        }

        /**
         * @return list<string>
         */
        public function identifiers(string $action): array
        {
            $identifiers = [];
            foreach ($this->calls as $call) {
                if ($call['action'] === $action) {
                    $identifiers[] = $call['identifier'];
                }
            }

            return $identifiers;
        }
    }

    /**
     * Real lookup logic, short-circuited token side effects.
     */
    final class RecordingAuthManager extends AuthManager
    {
        /** @var list<string> */
        public array $emailLookups = [];

        public function findCustomerByEmail(string $email, ?int $excludeCustomerId = null): ?msCustomer
        {
            $this->emailLookups[] = $email;

            return parent::findCustomerByEmail($email, $excludeCustomerId);
        }

        public function revokeTokens(msCustomer $customer, ?string $type = null): int
        {
            return 0;
        }

        public function createToken(msCustomer $customer, string $type = 'api', int $ttl = 86400): ?msCustomerToken
        {
            return new class extends msCustomerToken {
                public function get($k, $format = null, $formatTemplate = null)
                {
                    return $k === 'token' ? 'reset-token-1108' : null;
                }
            };
        }
    }

    final class RecordingForgotPassword extends ForgotPassword
    {
        /** @var list<array{id: int, email: string, token: string}> */
        public array $sent = [];

        protected function sendResetEmail(msCustomer $customer, string $token, int $ttl): bool
        {
            $this->sent[] = [
                'id' => (int) $customer->get('id'),
                'email' => (string) $customer->get('email'),
                'token' => $token,
            ];

            return true;
        }
    }

    final class RecordingEmailVerification
    {
        /** @var list<int> */
        public array $resent = [];

        public function resendVerificationEmail(msCustomer $customer): array
        {
            $this->resent[] = (int) $customer->get('id');

            return ['success' => true, 'message' => 'verification sent'];
        }
    }

    $_SERVER['REMOTE_ADDR'] = '127.0.0.1';

    $modx = new CaseSensitiveModx();
    $authManager = new RecordingAuthManager($modx);
    $emailVerification = new RecordingEmailVerification();

    $modx->services->authManager = $authManager;
    $modx->services->emailVerification = $emailVerification;

    $freshLimiter = static function () use ($modx): RecordingRateLimiter {
        $limiter = new RecordingRateLimiter();
        $modx->services->rateLimiter = $limiter;

        return $limiter;
    };

    $active = static fn(int $id, string $email): FakeMsCustomer => new FakeMsCustomer([
        'id' => $id,
        'email' => $email,
        'is_active' => true,
        'is_blocked' => false,
        'blocked_until' => null,
    ]);

    // Legacy row stored before normalization, on a case-sensitive collation
    $modx->customers[7] = $active(7, 'User@Example.COM');
    $modx->customers[8] = $active(8, 'canonical@example.com');

    // --- 1. Issue reproduction: canonical input must find the legacy row ---
    $rateLimiter = $freshLimiter();
    $processor = new RecordingForgotPassword($modx, ['email' => 'user@example.com']);
    $result = $processor->process();

    $assertSame(true, $result['success'] ?? null, 'forgot legacy: processor succeeds');
    $assertSame(1, count($processor->sent), 'forgot legacy: reset email sent');
    $assertSame(7, $processor->sent[0]['id'] ?? null, 'forgot legacy: email goes to the legacy customer');
    $assertSame('reset-token-1108', $processor->sent[0]['token'] ?? null, 'forgot legacy: token passed');
    $assertSame(['user@example.com'], $authManager->emailLookups, 'forgot legacy: lookup via AuthManager');
    $assertSame(
        ['user@example.com'],
        $rateLimiter->identifiers('forgot_password_email'),
        'forgot legacy: cooldown key normalized'
    );
    $assertSame(['id', 'ASC'], $modx->lastQuery->sortby ?? null, 'forgot legacy: deterministic ORDER BY id ASC');

    // --- 2. Cooldown is one bucket for every case variant ---
    $processor = new RecordingForgotPassword($modx, ['email' => 'User@EXAMPLE.com']);
    $result = $processor->process();

    $assertSame(false, $result['success'] ?? null, 'cooldown shared: second variant blocked');
    $assertSame(HttpStatus::TOO_MANY_REQUESTS, $result['object']['code'] ?? null, 'cooldown shared: 429 code');
    $assertSame(0, count($processor->sent), 'cooldown shared: no second email');

    $identifiers = $rateLimiter->identifiers('forgot_password_email');
    $assertSame(2, count($identifiers), 'cooldown shared: both checks recorded');
    $assertSame($identifiers[0], $identifiers[1], 'cooldown shared: one bucket for both variants');

    // --- 3. Canonical row is found from a mixed-case input ---
    $freshLimiter();
    $processor = new RecordingForgotPassword($modx, ['email' => 'Canonical@Example.Com']);
    $processor->process();

    $assertSame(1, count($processor->sent), 'canonical row: sent');
    $assertSame(8, $processor->sent[0]['id'] ?? null, 'canonical row: right customer');

    // --- 4. Unknown email keeps the anti-enumeration silent success ---
    $freshLimiter();
    $processor = new RecordingForgotPassword($modx, ['email' => 'nobody@example.com']);
    $result = $processor->process();

    $assertSame(true, $result['success'] ?? null, 'unknown email: silent success');
    $assertSame(0, count($processor->sent), 'unknown email: nothing sent');

    // --- 5. ResendVerification uses the same lookup ---
    $processor = new ResendVerification($modx, ['email' => 'user@example.com']);
    $result = $processor->process();

    $assertSame(true, $result['success'] ?? null, 'resend verification: succeeds');
    $assertSame([7], $emailVerification->resent, 'resend verification: legacy row found');

    // --- 6. AuthManager::isEmailTaken with own-id exclusion ---
    $auth = new AuthManager($modx);

    $assertSame(true, $auth->isEmailTaken('user@example.com'), 'taken: canonical input, legacy row');
    $assertSame(true, $auth->isEmailTaken('User@Example.COM'), 'taken: exact legacy input');
    $assertSame(false, $auth->isEmailTaken('user@example.com', 7), 'taken: own address excluded');
    $assertSame(true, $auth->isEmailTaken('Canonical@example.com', 7), 'taken: other customer canonical');
    $assertSame(false, $auth->isEmailTaken('nobody@example.com'), 'taken: unknown address');

    // Case duplicates: the fallback picks deterministically (lowest id), not an arbitrary row
    $modx->customers[9] = $active(9, 'DUP@EXAMPLE.COM');
    $modx->customers[5] = $active(5, 'Dup@Example.com');
    $duplicate = $auth->findCustomerByEmailIncludingLegacyCase('dup@example.com');
    $assertSame(5, (int) ($duplicate?->get('id') ?? 0), 'case duplicates: lowest id wins');
    $assertSame(['id', 'ASC'], $modx->lastQuery->sortby ?? null, 'case duplicates: ORDER BY id ASC');

    // --- 7. CustomerProfileController::isEmailAvailable via a no-DI probe ---
    $probe = new class($modx) extends CustomerProfileController {
        public function __construct(modX $modx)
        {
            $this->modx = $modx;
        }

        public function available(msCustomer $customer, string $email): bool
        {
            return $this->isEmailAvailable($customer, $email);
        }
    };

    $assertSame(true, $probe->available($modx->customers[7], 'user@example.com'), 'profile: own legacy address available');
    $assertSame(false, $probe->available($modx->customers[7], 'canonical@example.com'), 'profile: other canonical rejected');
    $assertSame(true, $probe->available($modx->customers[8], 'canonical@example.com'), 'profile: own canonical available');
    $assertSame(false, $probe->available($modx->customers[8], 'USER@EXAMPLE.COM'), 'profile: legacy other rejected');

    fwrite(STDOUT, "OK CustomerEmailLookupNormalizationTest\n");
    exit(0);
}