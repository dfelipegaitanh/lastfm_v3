<?php

declare(strict_types=1);

namespace App\Data\LastFm;

use function array_key_exists;
use function in_array;
use function is_array;
use function is_string;

final readonly class TrackMetadataData
{
    public const string UNKNOWN_ALBUM = 'Unknown Album';

    /**
     * @param  array<int, string>  $tags
     */
    public function __construct(
        public string $album,
        public ?string $albumMbid,
        public array $tags,
        public bool $needsReview = false,
    ) {}

    /**
     * @param  array<string, mixed>  $payload
     */
    public static function fromApi(array $payload): self
    {
        $track = isset($payload['track']) && is_array($payload['track'])
            ? $payload['track']
            : $payload;

        $rawAlbumTitle = data_get($track, 'album.title');
        $album = is_string($rawAlbumTitle) && mb_trim($rawAlbumTitle) !== ''
            ? mb_trim($rawAlbumTitle)
            : self::UNKNOWN_ALBUM;

        $rawAlbumMbid = data_get($track, 'album.mbid');
        $albumMbid = is_string($rawAlbumMbid) && mb_trim($rawAlbumMbid) !== ''
            ? mb_trim($rawAlbumMbid)
            : null;

        $rawTags = data_get($track, 'toptags.tag', []);
        $tagItems = [];

        if (is_array($rawTags)) {
            $tagItems = array_key_exists('name', $rawTags) ? [$rawTags] : $rawTags;
        } elseif (is_string($rawTags)) {
            $tagItems = [$rawTags];
        }

        $tags = [];

        foreach ($tagItems as $tagItem) {
            $name = is_array($tagItem)
                ? ($tagItem['name'] ?? null)
                : (is_string($tagItem) ? $tagItem : null);

            if (! is_string($name)) {
                continue;
            }

            $normalized = mb_trim($name);

            if ($normalized === '' || in_array($normalized, $tags, true)) {
                continue;
            }

            $tags[] = $normalized;
        }

        $needsReview = (bool) ($track['_needs_review'] ?? $payload['_needs_review'] ?? false);

        return new self(
            album: $album,
            albumMbid: $albumMbid,
            tags: $tags,
            needsReview: $needsReview,
        );
    }

    public static function unknown(bool $needsReview = false): self
    {
        return new self(
            album: self::UNKNOWN_ALBUM,
            albumMbid: null,
            tags: [],
            needsReview: $needsReview,
        );
    }
}
