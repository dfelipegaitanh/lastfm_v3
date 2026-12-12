<?php

declare(strict_types=1);

namespace App\Exceptions;

use RuntimeException;
use Throwable;

use function in_array;

final class DeezerApiException extends RuntimeException
{
    /**
     * @param  array<string, mixed>  $params
     */
    public function __construct(
        string $message,
        public readonly string $endpoint,
        public readonly string $httpMethod = 'GET',
        public readonly array $params = [],
        public readonly ?int $apiErrorCode = null,
        public readonly ?string $apiErrorType = null,
        public readonly ?int $httpStatus = null,
        ?Throwable $previous = null,
    ) {
        parent::__construct($message, $apiErrorCode ?? $httpStatus ?? 0, $previous);
    }

    public function isAuthError(): bool
    {
        return in_array($this->apiErrorCode, [200, 300], true)
            || in_array($this->httpStatus, [401, 403], true);
    }

    public function isNotFound(): bool
    {
        return $this->apiErrorCode === 800 || $this->httpStatus === 404;
    }

    public function isQuotaExceeded(): bool
    {
        return $this->apiErrorCode === 4 || $this->httpStatus === 429;
    }
}
