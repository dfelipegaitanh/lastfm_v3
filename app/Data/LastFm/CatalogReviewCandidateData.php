<?php

declare(strict_types=1);

namespace App\Data\LastFm;

use function is_numeric;
use function is_string;

final readonly class CatalogReviewCandidateData
{
    public function __construct(
        public int $trackId,
        public int $artistId,
        public string $artistName,
        public ?int $albumId,
        public ?string $albumName,
        public string $trackName,
        public bool $needsReview,
    ) {}

    public static function fromRow(object $row): self
    {
        return new self(
            trackId: is_numeric($row->track_id ?? null) ? (int) $row->track_id : 0,
            artistId: is_numeric($row->artist_id ?? null) ? (int) $row->artist_id : 0,
            artistName: is_string($row->artist_name ?? null) ? $row->artist_name : '',
            albumId: is_numeric($row->album_id ?? null) ? (int) $row->album_id : null,
            albumName: is_string($row->album_name ?? null) && mb_trim($row->album_name) !== ''
                ? $row->album_name
                : null,
            trackName: is_string($row->track_name ?? null) ? $row->track_name : '',
            needsReview: (bool) ($row->needs_review ?? false),
        );
    }
}
