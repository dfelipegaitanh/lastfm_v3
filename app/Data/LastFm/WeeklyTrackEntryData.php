<?php

declare(strict_types=1);

namespace App\Data\LastFm;

use function is_string;

final readonly class WeeklyTrackEntryData
{
    public function __construct(
        public string $artist,
        public string $artistMbid,
        public string $track,
        public string $trackMbid,
        public int $playcount,
        public int $rank,
    ) {}

    /**
     * @param  array<string, mixed>  $payload
     */
    public static function fromApi(array $payload): self
    {
        $artistText = data_get($payload, 'artist.#text');
        $artist = is_string($artistText)
            ? $artistText
            : (is_string($payload['artist'] ?? null) ? $payload['artist'] : '');

        $rawArtistMbid = data_get($payload, 'artist.mbid');
        $artistMbid = is_string($rawArtistMbid) ? $rawArtistMbid : '';

        $track = is_string($payload['name'] ?? null) ? $payload['name'] : '';
        $trackMbid = is_string($payload['mbid'] ?? null) ? $payload['mbid'] : '';

        return new self(
            artist: $artist,
            artistMbid: $artistMbid,
            track: $track,
            trackMbid: $trackMbid,
            playcount: (int) ($payload['playcount'] ?? 0),
            rank: (int) (data_get($payload, '@attr.rank') ?? 0),
        );
    }

    public function lookupKey(): string
    {
        return $this->artist."\0".$this->track;
    }
}
