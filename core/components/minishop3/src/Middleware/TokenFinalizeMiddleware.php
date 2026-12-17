<?php

namespace MiniShop3\Middleware;

use MiniShop3\Router\Middleware\MiddlewareInterface;
use MiniShop3\Router\ApiErrorCode;
use MiniShop3\Router\HttpStatus;
use MiniShop3\Router\Response;
use MiniShop3\Services\TokenService;
use MODX\Revolution\modX;

/**
 * Applies the deferred token outcome after the rate limit.
 *
 * TokenMiddleware only resolves the token: it records a rejection or the need to
 * mint a guest token in RequestIdentity. This middleware runs after
 * RateLimitMiddleware and turns that record into a 401 or a minted token, so a
 * rate-limited request neither gets a fresh token nor leaks extra work (#1136).
 */
class TokenFinalizeMiddleware implements MiddlewareInterface
{
    private modX $modx;

    private RequestIdentity $identity;

    public function __construct(modX $modx, ?RequestIdentity $identity = null)
    {
        $this->modx = $modx;
        $this->identity = $identity ?? new RequestIdentity();
    }

    /**
     * @param array $params URL parameters from router
     * @return Response|null Return Response to stop execution, or null to continue
     */
    public function handle(array $params)
    {
        // CORS preflight must not mint tokens (#634).
        if (($_SERVER['REQUEST_METHOD'] ?? '') === 'OPTIONS') {
            return null;
        }

        $errorCode = $this->identity->getErrorCode();
        if ($errorCode !== null) {
            return Response::errorWithCode(
                $errorCode,
                $this->identity->getErrorMessage() ?? $errorCode,
                HttpStatus::UNAUTHORIZED
            );
        }

        if (!$this->identity->isMintRequired()) {
            return null;
        }

        /** @var TokenService $tokenService */
        $tokenService = $this->modx->services->get('ms3_token_service');
        $result = $tokenService->generateCustomerToken();

        if (!empty($result['token'])) {
            $_REQUEST['ms3_token'] = $result['token'];

            return null;
        }

        return Response::errorWithCode(
            ApiErrorCode::INTERNAL_ERROR,
            'ms3_customer_err_token_create',
            HttpStatus::INTERNAL_SERVER_ERROR
        );
    }
}
