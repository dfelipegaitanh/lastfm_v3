<?php

declare(strict_types=1);

namespace App\Services\LastFm;

use App\Clients\DeezerClient;
use App\Data\Deezer\DeezerTrackData;
use App\Data\Gemini\TrackNormalizationSuggestionData;
use App\Data\LastFm\CatalogReviewCandidateData;
use App\Data\LastFm\TrackMetadataData;
use App\Exceptions\DeezerApiException;
use Closure;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Log;

use function count;
use function mb_strtolower;
use function mb_trim;
use function str_contains;

final readonly class CatalogDeezerVerifier
{
    /**
     * @var array<int, string>
     */
    private const array EDITION_TAGS = [
        'deluxe',
        'remaster',
        'explicit',
        'clean',
        'edition',
        're-issue',
        'disc ',
        'bonus track',
    ];

    public function __construct(
        private DeezerClient $deezerClient,
    ) {}

    public function canSkip(CatalogReviewCandidateData $candidate): bool
    {
        if ($candidate->needsReview) {
            return false;
        }

        return $this->hasValidAlbum($candidate->albumName);
    }

    /**
     * @param  Collection<int, CatalogReviewCandidateData>  $candidates
     * @param  ?Closure(string, int, int): void  $onProgress
     * @return array{0: Collection<int, CatalogReviewCandidateData>, 1: int}
     */
    public function filterVerified(Collection $candidates, ?Closure $onProgress = null): array
    {
        $eligible = $candidates
            ->filter($this->canSkip(...))
            ->values();

        if ($eligible->isEmpty()) {
            return [$candidates, 0];
        }

        $queries = [];

        foreach ($eligible as $candidate) {
            $queries[(string) $candidate->trackId] = [
                'artist' => $candidate->artistName,
                'track' => $candidate->trackName,
                'limit' => 3,
            ];
        }

        try {
            $results = $this->deezerClient->searchTracksBatch(
                $queries,
                onProgress: $onProgress instanceof Closure
                    ? static fn (int $processed, int $total): mixed => $onProgress('deezer_prefilter', $processed, $total)
                    : null,
            );
        } catch (DeezerApiException $deezerApiException) {
            Log::warning('Deezer pre-filter batch failed during catalog audit; forwarding candidates to Gemini.', [
                'error' => $deezerApiException->getMessage(),
                'candidate_count' => $eligible->count(),
            ]);

            return [$candidates, 0];
        }

        /** @var array<int, bool> $verifiedTrackIds */
        $verifiedTrackIds = [];

        foreach ($eligible as $candidate) {
            $paginated = $results[(string) $candidate->trackId] ?? null;

            if ($paginated === null) {
                continue;
            }

            $matched = $this->findExactMatch(
                $paginated->items,
                $candidate->artistName,
                $candidate->trackName,
            );

            if ($matched instanceof DeezerTrackData) {
                $verifiedTrackIds[$candidate->trackId] = true;
            }
        }

        $remaining = $candidates
            ->reject(static fn (CatalogReviewCandidateData $candidate): bool => isset($verifiedTrackIds[$candidate->trackId]))
            ->values();

        return [$remaining, count($verifiedTrackIds)];
    }

    /**
     * @param  Collection<int, DeezerTrackData>  $items
     */
    public function findExactMatch(Collection $items, string $artistName, string $trackName): ?DeezerTrackData
    {
        $expectedArtist = mb_strtolower(mb_trim($artistName));
        $expectedTrack = mb_strtolower(mb_trim($trackName));

        foreach ($items as $item) {
            $deezerArtist = mb_strtolower(mb_trim($item->artist?->name ?? ''));
            $deezerTrack = mb_strtolower(mb_trim($item->title));

            if ($deezerArtist === $expectedArtist && $deezerTrack === $expectedTrack) {
                return $item;
            }
        }

        return null;
    }

    public function hasValidAlbum(?string $albumName): bool
    {
        if ($albumName === null) {
            return false;
        }

        $trimmed = mb_trim($albumName);

        if ($trimmed === '' || mb_strtolower($trimmed) === mb_strtolower(TrackMetadataData::UNKNOWN_ALBUM)) {
            return false;
        }

        $lowercaseAlbum = mb_strtolower($trimmed);

        foreach (self::EDITION_TAGS as $tag) {
            if (str_contains($lowercaseAlbum, $tag)) {
                return false;
            }
        }

        return true;
    }

    public function isMissingOrUnknownAlbum(?string $albumName): bool
    {
        if ($albumName === null) {
            return true;
        }

        $trimmed = mb_trim($albumName);

        return $trimmed === ''
            || mb_strtolower($trimmed) === mb_strtolower(TrackMetadataData::UNKNOWN_ALBUM);
    }

    /**
     * @param  array<int, array{candidate: CatalogReviewCandidateData, suggestion: TrackNormalizationSuggestionData}>  $proposals
     * @param  ?Closure(string, int, int): void  $onProgress
     * @return array{0: array<int, array<string, mixed>>, 1: int}
     */
    public function reverifyProposals(array $proposals, ?Closure $onProgress = null): array
    {
        if ($proposals === []) {
            return [[], 0];
        }

        $queries = [];
        $targets = [];

        foreach ($proposals as $entry) {
            $candidate = $entry['candidate'];
            $suggestion = $entry['suggestion'];

            $targetArtist = $suggestion->suggestedArtist ?? $candidate->artistName;
            $targetTrack = $suggestion->suggestedTrack ?? $candidate->trackName;

            $targets[$candidate->trackId] = [
                'artist' => $targetArtist,
                'track' => $targetTrack,
            ];

            $queries[(string) $candidate->trackId] = [
                'artist' => $targetArtist,
                'track' => $targetTrack,
                'limit' => 3,
            ];
        }

        /** @var array<int, ?DeezerTrackData> $matchesByTrackId */
        $matchesByTrackId = [];

        try {
            $results = $this->deezerClient->searchTracksBatch(
                $queries,
                onProgress: $onProgress instanceof Closure
                    ? static fn (int $processed, int $total): mixed => $onProgress('deezer_reverify', $processed, $total)
                    : null,
            );

            foreach ($targets as $trackId => $target) {
                $paginated = $results[(string) $trackId] ?? null;

                if ($paginated === null) {
                    continue;
                }

                $matchesByTrackId[$trackId] = $this->findExactMatch(
                    $paginated->items,
                    $target['artist'],
                    $target['track'],
                );
            }
        } catch (DeezerApiException $deezerApiException) {
            Log::warning('Deezer re-verification batch failed during catalog audit; saving proposals unverified.', [
                'error' => $deezerApiException->getMessage(),
                'proposal_count' => count($proposals),
            ]);
        }

        $finalProposals = [];
        $deezerVerifiedCount = 0;

        foreach ($proposals as $entry) {
            $candidate = $entry['candidate'];
            $suggestion = $entry['suggestion'];
            $matched = $matchesByTrackId[$candidate->trackId] ?? null;

            $suggestedAlbum = $suggestion->suggestedAlbum;
            $deezerVerified = $matched instanceof DeezerTrackData;

            if ($deezerVerified) {
                $deezerVerifiedCount++;

                if (
                    $this->isMissingOrUnknownAlbum($suggestedAlbum)
                    && $matched->album !== null
                    && mb_trim($matched->album->title) !== ''
                ) {
                    $suggestedAlbum = mb_trim($matched->album->title);
                }
            }

            $finalProposals[] = [
                'track_id' => $candidate->trackId,
                'artist_name' => $candidate->artistName,
                'album_name' => $candidate->albumName,
                'track_name' => $candidate->trackName,
                'action' => $suggestion->action,
                'suggested_artist_name' => $suggestion->suggestedArtist,
                'suggested_album_name' => $suggestedAlbum,
                'suggested_track_name' => $suggestion->suggestedTrack,
                'reason' => $suggestion->reason,
                'confidence' => $suggestion->confidence,
                'deezer_track_id' => $matched?->id,
                'deezer_artist_name' => $matched?->artist?->name,
                'deezer_album_name' => $matched?->album?->title,
                'deezer_track_title' => $matched?->title,
                'deezer_verified' => $deezerVerified,
            ];
        }

        return [$finalProposals, $deezerVerifiedCount];
    }
}
