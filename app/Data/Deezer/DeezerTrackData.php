<?php

declare(strict_types=1);

namespace App\Data\Deezer;

use function is_array;
use function is_numeric;
use function is_string;

final readonly class DeezerTrackData
{
    public function __construct(
        public int $id,
        public string $title,
        public ?string $titleShort = null,
        public ?string $link = null,
        public int $duration = 0,
        public ?int $rank = null,
        public bool $explicitLyrics = false,
        public ?string $preview = null,
        public ?string $isrc = null,
        public ?string $md5Image = null,
        public ?int $trackPosition = null,
        public ?int $diskNumber = null,
        public ?string $releaseDate = null,
        public ?DeezerArtistData $artist = null,
        public ?DeezerAlbumData $album = null,
    ) {}

    /**
     * @param  array<string, mixed>  $payload
     */
    public static function fromApi(array $payload): self
    {
        $artist = isset($payload['artist']) && is_array($payload['artist'])
            ? DeezerArtistData::fromApi($payload['artist'])
            : null;

        $album = isset($payload['album']) && is_array($payload['album'])
            ? DeezerAlbumData::fromApi($payload['album'])
            : null;

        return new self(
            id: isset($payload['id']) && is_numeric($payload['id']) ? (int) $payload['id'] : 0,
            title: is_string($payload['title'] ?? null) ? mb_trim($payload['title']) : '',
            titleShort: self::nullableString($payload['title_short'] ?? null),
            link: self::nullableString($payload['link'] ?? null),
            duration: isset($payload['duration']) && is_numeric($payload['duration']) ? (int) $payload['duration'] : 0,
            rank: self::nullableInt($payload['rank'] ?? null),
            explicitLyrics: (bool) ($payload['explicit_lyrics'] ?? false),
            preview: self::nullableString($payload['preview'] ?? null),
            isrc: self::nullableString($payload['isrc'] ?? null),
            md5Image: self::nullableString($payload['md5_image'] ?? null),
            trackPosition: self::nullableInt($payload['track_position'] ?? null),
            diskNumber: self::nullableInt($payload['disk_number'] ?? null),
            releaseDate: self::nullableString($payload['release_date'] ?? null),
            artist: $artist,
            album: $album,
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
}
