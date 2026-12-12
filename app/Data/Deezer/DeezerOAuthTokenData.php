<?php

declare(strict_types=1);

namespace App\Data\Deezer;

use function is_numeric;
use function is_string;

final readonly class DeezerOAuthTokenData
{
    public function __construct(
        public string $accessToken,
        public int $expires,
    ) {}

    /**
     * @param  array<string, mixed>  $payload
     */
    public static function fromApi(array $payload): self
    {
        return new self(
            accessToken: is_string($payload['access_token'] ?? null) ? mb_trim($payload['access_token']) : '',
            expires: isset($payload['expires']) && is_numeric($payload['expires']) ? (int) $payload['expires'] : 0,
        );
    }

    public function isPermanent(): bool
    {
        return $this->expires === 0;
    }
}
