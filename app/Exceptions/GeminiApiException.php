<?php

declare(strict_types=1);

namespace App\Exceptions;

use RuntimeException;
use Throwable;

use function in_array;
use function str_contains;

final class GeminiApiException extends RuntimeException
{
    public function __construct(
        string $message,
        public readonly string $endpoint,
        public readonly ?int $statusCode = null,
        public readonly ?string $apiErrorCode = null,
        ?Throwable $previous = null,
    ) {
        parent::__construct($message, $statusCode ?? 0, $previous);
    }

    public function isAuthError(): bool
    {
        $normalizedCode = mb_strtoupper((string) $this->apiErrorCode);
        $normalizedMessage = mb_strtolower($this->getMessage());

        return in_array($this->statusCode, [401, 403], true)
            || in_array($normalizedCode, ['API_KEY_INVALID', 'PERMISSION_DENIED', 'UNAUTHENTICATED'], true)
            || str_contains($normalizedCode, 'API_KEY_INVALID')
            || str_contains($normalizedMessage, 'api_key_invalid')
            || str_contains($normalizedMessage, 'api key not valid');
    }

    public function isQuotaOrRateLimit(): bool
    {
        $normalizedCode = mb_strtoupper((string) $this->apiErrorCode);
        $normalizedMessage = mb_strtolower($this->getMessage());

        return $this->statusCode === 429
            || in_array($normalizedCode, ['RESOURCE_EXHAUSTED', 'RATE_LIMIT_EXCEEDED', 'QUOTA_EXCEEDED'], true)
            || str_contains($normalizedCode, 'QUOTA')
            || str_contains($normalizedMessage, 'quota')
            || str_contains($normalizedMessage, 'resource_exhausted');
    }

    public function isRetryableWithAnotherKey(): bool
    {
        return $this->isQuotaOrRateLimit() || $this->isAuthError();
    }
}
