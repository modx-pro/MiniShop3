<?php

namespace MiniShop3\Middleware;

/**
 * Request-scoped authentication outcome shared by middleware in one HTTP request.
 *
 * TokenMiddleware resolves and validates the token, RateLimitMiddleware reads the
 * verified customer id to pick a bucket, and TokenFinalizeMiddleware performs the
 * deferred side effects (401 response or guest token mint) only after the limit
 * passed. A client-supplied MS3TOKEN header alone never gets here (#576, #1136).
 */
final class RequestIdentity
{
    private int $customerId = 0;

    private ?string $errorCode = null;

    private ?string $errorMessage = null;

    private bool $mintRequired = false;

    /**
     * Remember a token that passed TokenService::resolveApiToken().
     */
    public function markVerified(int $customerId): void
    {
        $this->customerId = max(0, $customerId);
        $this->errorCode = null;
        $this->errorMessage = null;
        $this->mintRequired = false;
    }

    public function getCustomerId(): int
    {
        return $this->customerId;
    }

    public function markRejected(string $errorCode, string $errorMessage): void
    {
        $this->customerId = 0;
        $this->errorCode = $errorCode;
        $this->errorMessage = $errorMessage;
        $this->mintRequired = false;
    }

    public function getErrorCode(): ?string
    {
        return $this->errorCode;
    }

    public function getErrorMessage(): ?string
    {
        return $this->errorMessage;
    }

    public function markMintRequired(): void
    {
        $this->customerId = 0;
        $this->errorCode = null;
        $this->errorMessage = null;
        $this->mintRequired = true;
    }

    public function isMintRequired(): bool
    {
        return $this->mintRequired;
    }
}
