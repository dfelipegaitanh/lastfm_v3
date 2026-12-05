<?php

declare(strict_types=1);

namespace App\Data\LastFm;

use function is_array;
use function is_string;

final readonly class LastFmUserProfileData
{
    public function __construct(
        public string $username,
        public int $registeredAt,
    ) {}

    /**
     * @param  array<string, mixed>  $payload
     */
    public static function fromApi(array $payload, string $fallbackUsername): self
    {
        $user = isset($payload['user']) && is_array($payload['user'])
            ? $payload['user']
            : $payload;

        $rawUsername = $user['name'] ?? null;
        $username = is_string($rawUsername) && mb_trim($rawUsername) !== ''
            ? mb_trim($rawUsername)
            : $fallbackUsername;

        $rawRegistered = data_get($user, 'registered.unixtime')
            ?? data_get($user, 'registered.#text')
            ?? 0;

        return new self(
            username: $username,
            registeredAt: (int) $rawRegistered,
        );
    }
}
