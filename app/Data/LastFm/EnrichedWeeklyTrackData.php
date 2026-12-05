<?php

declare(strict_types=1);

namespace App\Data\LastFm;

final readonly class EnrichedWeeklyTrackData
{
    public function __construct(
        public WeeklyTrackEntryData $entry,
        public TrackMetadataData $metadata,
    ) {}

    /**
     * @return array{artist: string, album: string, track: string, playcount: int}
     */
    public function toTableRow(): array
    {
        return [
            'artist' => $this->entry->artist,
            'album' => $this->metadata->album,
            'track' => $this->entry->track,
            'playcount' => $this->entry->playcount,
        ];
    }
}
