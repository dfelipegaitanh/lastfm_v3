<?php

declare(strict_types=1);

namespace App\Actions\LastFm;

use App\Clients\DeezerClient;
use App\Clients\GeminiClient;
use App\Data\Deezer\DeezerTrackData;
use App\Data\Gemini\TrackNormalizationSuggestionData;
use App\Data\LastFm\CatalogAuditSummaryData;
use App\Data\LastFm\CatalogReviewCandidateData;
use App\Data\LastFm\TrackMetadataData;
use App\Enums\LastFm\CatalogReviewStatus;
use App\Exceptions\DeezerApiException;
use App\Models\LastFmTrackReview;
use Closure;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;

use function array_chunk;
use function count;
use function max;
use function str_contains;

final class AuditCatalogAction
{
    private const int DEEZER_BATCH_SIZE = 25;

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
        private readonly DeezerClient $deezerClient,
        private readonly GeminiClient $geminiClient,
    ) {}

    /**
     * @param  ?Closure(array<string, mixed>): void  $onProposal
     */
    public function execute(
        int $limit = 200,
        int $batchSize = 30,
        bool $dryRun = false,
        ?Closure $onProposal = null,
    ): CatalogAuditSummaryData {
        $candidates = DB::table('last_fm_catalog_review_candidates')
            ->limit(max(1, $limit))
            ->get()
            ->map(CatalogReviewCandidateData::fromRow(...))
            ->values();

        $candidatesInspected = $candidates->count();

        if ($candidatesInspected === 0) {
            return new CatalogAuditSummaryData(
                candidatesInspected: 0,
                skippedByDeezer: 0,
                sentToGemini: 0,
                keptByGemini: 0,
                reviewsCreated: 0,
                deezerVerifiedCount: 0,
                dryRun: $dryRun,
            );
        }

        // Paso 1: Filtro gratis con Deezer
        [$candidatesForGemini, $skippedByDeezer] = $this->filterVerifiedByDeezer($candidates);

        // Paso 2: Normalización en lotes con Gemini
        $sentToGemini = $candidatesForGemini->count();
        [$proposals, $keptByGemini] = $this->evaluateWithGemini($candidatesForGemini, max(1, $batchSize));

        // Paso 3: Re-validación con Deezer para sugerencias fix/uncertain
        [$finalProposals, $deezerVerifiedCount] = $this->reverifyProposalsWithDeezer($proposals);

        // Paso 4: Persistencia y notificación
        $reviewsCreated = 0;

        foreach ($finalProposals as $proposal) {
            if ($onProposal instanceof Closure) {
                $onProposal($proposal);
            }

            if ($dryRun) {
                continue;
            }

            LastFmTrackReview::query()->create([
                'last_fm_track_id' => $proposal['track_id'],
                'status' => CatalogReviewStatus::Pending,
                'suggested_artist_name' => $proposal['suggested_artist_name'],
                'suggested_album_name' => $proposal['suggested_album_name'],
                'suggested_track_name' => $proposal['suggested_track_name'],
                'reason' => $proposal['reason'],
                'confidence' => $proposal['confidence'],
                'deezer_track_id' => $proposal['deezer_track_id'],
                'deezer_artist_name' => $proposal['deezer_artist_name'],
                'deezer_album_name' => $proposal['deezer_album_name'],
                'deezer_track_title' => $proposal['deezer_track_title'],
                'deezer_verified' => $proposal['deezer_verified'],
            ]);

            $reviewsCreated++;
        }

        return new CatalogAuditSummaryData(
            candidatesInspected: $candidatesInspected,
            skippedByDeezer: $skippedByDeezer,
            sentToGemini: $sentToGemini,
            keptByGemini: $keptByGemini,
            reviewsCreated: $reviewsCreated,
            deezerVerifiedCount: $deezerVerifiedCount,
            dryRun: $dryRun,
        );
    }

    private function canSkipWithDeezer(CatalogReviewCandidateData $candidate): bool
    {
        if ($candidate->needsReview) {
            return false;
        }

        return $this->hasValidAlbum($candidate->albumName);
    }

    /**
     * @param  Collection<int, CatalogReviewCandidateData>  $candidates
     * @return array{0: array<int, array{candidate: CatalogReviewCandidateData, suggestion: TrackNormalizationSuggestionData}>, 1: int}
     */
    private function evaluateWithGemini(Collection $candidates, int $batchSize): array
    {
        if ($candidates->isEmpty()) {
            return [[], 0];
        }

        $candidatesById = $candidates->keyBy('trackId');
        $proposals = [];
        $keptByGemini = 0;

        foreach (array_chunk($candidates->all(), $batchSize) as $chunk) {
            $suggestions = $this->geminiClient->normalizeTracksBatch($chunk);

            foreach ($suggestions as $suggestion) {
                $candidate = $candidatesById->get($suggestion->trackId);

                if (! $candidate instanceof CatalogReviewCandidateData) {
                    continue;
                }

                if ($suggestion->action === 'keep') {
                    $keptByGemini++;

                    continue;
                }

                $proposals[] = [
                    'candidate' => $candidate,
                    'suggestion' => $suggestion,
                ];
            }
        }

        return [$proposals, $keptByGemini];
    }

    /**
     * @param  Collection<int, CatalogReviewCandidateData>  $candidates
     * @return array{0: Collection<int, CatalogReviewCandidateData>, 1: int}
     */
    private function filterVerifiedByDeezer(Collection $candidates): array
    {
        $eligible = $candidates
            ->filter($this->canSkipWithDeezer(...))
            ->values();

        if ($eligible->isEmpty()) {
            return [$candidates, 0];
        }

        /** @var array<int, bool> $verifiedTrackIds */
        $verifiedTrackIds = [];

        foreach (array_chunk($eligible->all(), self::DEEZER_BATCH_SIZE) as $chunk) {
            $queries = [];

            foreach ($chunk as $candidate) {
                $queries[(string) $candidate->trackId] = [
                    'artist' => $candidate->artistName,
                    'track' => $candidate->trackName,
                    'limit' => 3,
                ];
            }

            try {
                $results = $this->deezerClient->searchTracksBatch($queries);
            } catch (DeezerApiException $exception) {
                Log::warning('Deezer pre-filter batch failed during catalog audit; forwarding chunk to Gemini.', [
                    'error' => $exception->getMessage(),
                    'chunk_count' => count($chunk),
                ]);

                continue;
            }

            foreach ($chunk as $candidate) {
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
        }

        $remaining = $candidates
            ->reject(static fn (CatalogReviewCandidateData $candidate): bool => isset($verifiedTrackIds[$candidate->trackId]))
            ->values();

        return [$remaining, count($verifiedTrackIds)];
    }

    /**
     * @param  Collection<int, DeezerTrackData>  $items
     */
    private function findExactMatch(Collection $items, string $artistName, string $trackName): ?DeezerTrackData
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

    private function hasValidAlbum(?string $albumName): bool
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

    private function isMissingOrUnknownAlbum(?string $albumName): bool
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
     * @return array{0: array<int, array<string, mixed>>, 1: int}
     */
    private function reverifyProposalsWithDeezer(array $proposals): array
    {
        if ($proposals === []) {
            return [[], 0];
        }

        /** @var array<int, ?DeezerTrackData> $matchesByTrackId */
        $matchesByTrackId = [];

        foreach (array_chunk($proposals, self::DEEZER_BATCH_SIZE) as $chunk) {
            $queries = [];
            $targets = [];

            foreach ($chunk as $entry) {
                $candidate = $entry['candidate'];
                $suggestion = $entry['suggestion'];

                $targetArtist = $suggestion->suggestedArtist ?? $candidate->artistName;
                $targetTrack = $suggestion->suggestedTrack ?? $candidate->trackName;

                $targets[$candidate->trackId] = [
                    'artist' => $targetArtist,
                    'track' => $targetTrack,
                ];

                $queries[(string) $candidate->trackId] = [
                    'q' => mb_trim($targetArtist.' '.$targetTrack),
                    'limit' => 3,
                ];
            }

            try {
                $results = $this->deezerClient->searchTracksBatch($queries);
            } catch (DeezerApiException $exception) {
                Log::warning('Deezer re-verification batch failed during catalog audit; saving proposals unverified.', [
                    'error' => $exception->getMessage(),
                    'chunk_count' => count($chunk),
                ]);

                continue;
            }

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
