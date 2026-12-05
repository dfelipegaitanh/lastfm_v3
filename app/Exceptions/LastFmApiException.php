<?php

declare(strict_types=1);

namespace App\Exceptions;

use RuntimeException;
use Throwable;

final class LastFmApiException extends RuntimeException
{
    /**
     * @param  array<string, mixed>  $params
     */
    public function __construct(
        string $message,
        public readonly string $method,
        public readonly array $params = [],
        public readonly ?int $apiErrorCode = null,
        public readonly ?int $httpStatus = null,
        ?Throwable $previous = null,
    ) {
        parent::__construct($message, $apiErrorCode ?? $httpStatus ?? 0, $previous);
    }
}
