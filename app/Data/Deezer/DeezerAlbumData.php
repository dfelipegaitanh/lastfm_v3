<?php

declare(strict_types=1);

namespace App\Data\Deezer;

use function is_array;
use function is_bool;
use function is_numeric;
use function is_string;

final readonly class DeezerAlbumData
{
    /**
     * @param  array<int, DeezerTrackData>  $tracks
     */
    public function __construct(
        public int $id,
        public string $title,
        public ?string $upc = null,
        public ?string $link = null,
        public ?string $cover = null,
        public ?string $coverMedium = null,
        public ?string $coverBig = null,
        public ?string $md5Image = null,
        public ?int $genreId = null,
        public ?int $nbTracks = null,
        public ?int $duration = null,
        public ?int $fans = null,
        public ?string $releaseDate = null,
        public ?string $recordType = null,
        public ?bool $explicitLyrics = null,
        public ?string $tracklist = null,
        public ?DeezerArtistData $artist = null,
        public array $tracks = [],
    ) {}

    /**
     * @param  array<string, mixed>  $payload
     */
    public static function fromApi(array $payload): self
    {
        $artist = isset($payload['artist']) && is_array($payload['artist'])
            ? DeezerArtistData::fromApi($payload['artist'])
            : null;

        $tracks = [];
        $rawTracks = data_get($payload, 'tracks.data', []);

        if (is_array($rawTracks)) {
            foreach ($rawTracks as $track) {
                if (is_array($track)) {
                    $tracks[] = DeezerTrackData::fromApi($track);
                }
            }
        }

        return new self(
            id: isset($payload['id']) && is_numeric($payload['id']) ? (int) $payload['id'] : 0,
            title: is_string($payload['title'] ?? null) ? mb_trim($payload['title']) : '',
            upc: self::nullableString($payload['upc'] ?? null),
            link: self::nullableString($payload['link'] ?? null),
            cover: self::nullableString($payload['cover'] ?? null),
            coverMedium: self::nullableString($payload['cover_medium'] ?? null),
            coverBig: self::nullableString($payload['cover_big'] ?? null),
            md5Image: self::nullableString($payload['md5_image'] ?? null),
            genreId: self::nullableInt($payload['genre_id'] ?? null),
            nbTracks: self::nullableInt($payload['nb_tracks'] ?? null),
            duration: self::nullableInt($payload['duration'] ?? null),
            fans: self::nullableInt($payload['fans'] ?? null),
            releaseDate: self::nullableString($payload['release_date'] ?? null),
            recordType: self::nullableString($payload['record_type'] ?? null),
            explicitLyrics: is_bool($payload['explicit_lyrics'] ?? null) ? $payload['explicit_lyrics'] : null,
            tracklist: self::nullableString($payload['tracklist'] ?? null),
            artist: $artist,
            tracks: $tracks,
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
