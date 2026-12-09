<?php

declare(strict_types=1);

namespace App\Traits\Commands;

use App\Clients\LastFmClient;

use function is_string;

trait LastFmTrait
{
    public function getLimit(string $default = 'services.lastfm.top_songs'): int
    {
        $limitOption = $this->option('limit');
        $rawLimit = $limitOption !== null ? $limitOption : config($default);

        if (! is_numeric($rawLimit) || (int) $rawLimit <= 0) {
            $this->error('El límite debe ser mayor a 0');

            return self::FAILURE;
        }

        return (int) $rawLimit;
    }

    public function getUser(LastFmClient $client): ?string
    {
        $userArgument = $this->argument('user');

        return is_string($userArgument) && mb_trim($userArgument) !== ''
            ? mb_trim($userArgument)
            : $client->getDefaultUser();
    }
}
