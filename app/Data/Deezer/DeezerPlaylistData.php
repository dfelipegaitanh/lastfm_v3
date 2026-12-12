<?php

declare(strict_types=1);

namespace App\Data\Deezer;

use function is_array;
use function is_numeric;
use function is_string;

final readonly class DeezerPlaylistData
{
    /**
     * @param  array<int, DeezerTrackData>  $tracks
     */
    public function __construct(
        public int $id,
        public string $title,
        public ?string $description = null,
        public int $duration = 0,
        public bool $public = false,
        public bool $collaborative = false,
        public int $nbTracks = 0,
        public ?int $fans = null,
        public ?string $link = null,
        public ?string $picture = null,
        public ?string $pictureMedium = null,
        public ?string $pictureBig = null,
        public ?string $checksum = null,
        public ?string $tracklist = null,
        public ?int $creatorId = null,
        public ?string $creatorName = null,
        public array $tracks = [],
    ) {}

    /**
     * @param  array<string, mixed>  $payload
     */
    public static function fromApi(array $payload): self
    {
        $rawCreatorId = data_get($payload, 'creator.id') ?? data_get($payload, 'user.id');
        $rawCreatorName = data_get($payload, 'creator.name') ?? data_get($payload, 'user.name');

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
            description: self::nullableString($payload['description'] ?? null),
            duration: isset($payload['duration']) && is_numeric($payload['duration']) ? (int) $payload['duration'] : 0,
            public: (bool) ($payload['public'] ?? false),
            collaborative: (bool) ($payload['collaborative'] ?? false),
            nbTracks: isset($payload['nb_tracks']) && is_numeric($payload['nb_tracks']) ? (int) $payload['nb_tracks'] : 0,
            fans: self::nullableInt($payload['fans'] ?? null),
            link: self::nullableString($payload['link'] ?? null),
            picture: self::nullableString($payload['picture'] ?? null),
            pictureMedium: self::nullableString($payload['picture_medium'] ?? null),
            pictureBig: self::nullableString($payload['picture_big'] ?? null),
            checksum: self::nullableString($payload['checksum'] ?? null),
            tracklist: self::nullableString($payload['tracklist'] ?? null),
            creatorId: self::nullableInt($rawCreatorId),
            creatorName: self::nullableString($rawCreatorName),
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
