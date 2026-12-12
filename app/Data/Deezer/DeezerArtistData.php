<?php

declare(strict_types=1);

namespace App\Data\Deezer;

use function is_bool;
use function is_numeric;
use function is_string;

final readonly class DeezerArtistData
{
    public function __construct(
        public int $id,
        public string $name,
        public ?string $link = null,
        public ?string $picture = null,
        public ?string $pictureMedium = null,
        public ?string $pictureBig = null,
        public ?int $nbAlbum = null,
        public ?int $nbFan = null,
        public ?bool $radio = null,
        public ?string $tracklist = null,
    ) {}

    /**
     * @param  array<string, mixed>  $payload
     */
    public static function fromApi(array $payload): self
    {
        return new self(
            id: isset($payload['id']) && is_numeric($payload['id']) ? (int) $payload['id'] : 0,
            name: self::requiredString($payload['name'] ?? null),
            link: self::nullableString($payload['link'] ?? null),
            picture: self::nullableString($payload['picture'] ?? null),
            pictureMedium: self::nullableString($payload['picture_medium'] ?? null),
            pictureBig: self::nullableString($payload['picture_big'] ?? null),
            nbAlbum: self::nullableInt($payload['nb_album'] ?? null),
            nbFan: self::nullableInt($payload['nb_fan'] ?? null),
            radio: is_bool($payload['radio'] ?? null) ? $payload['radio'] : null,
            tracklist: self::nullableString($payload['tracklist'] ?? null),
        );
    }

    private static function nullableInt(mixed $value): ?int
    {
        return is_numeric($value) ? (int) $value : null;
    }

    private static function nullableString(mixed $value): ?string
    {
        if (! is_string($value)) {
            return null;
        }

        $trimmed = mb_trim($value);

        return $trimmed !== '' ? $trimmed : null;
    }

    private static function requiredString(mixed $value): string
    {
        return is_string($value) ? mb_trim($value) : '';
    }
}
