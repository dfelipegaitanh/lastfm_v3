<?php

declare(strict_types=1);

namespace App\Actions\LastFm;

use App\Clients\GeminiClient;
use App\Data\Gemini\TrackNormalizationSuggestionData;
use App\Data\LastFm\CatalogAuditSummaryData;
use App\Data\LastFm\CatalogReviewCandidateData;
use App\Enums\LastFm\CatalogReviewStatus;
use App\Exceptions\GeminiApiException;
use App\Models\LastFmTrackReview;
use App\Services\LastFm\CatalogDeezerVerifier;
use Closure;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;

use function array_chunk;
use function count;
use function max;
use function sprintf;

final class AuditCatalogAction
{
    public function __construct(
        private readonly CatalogDeezerVerifier $deezerVerifier,
        private readonly GeminiClient $geminiClient,
    ) {}

    /**
     * @param  ?Closure(array<string, mixed>): void  $onProposal
     * @param  ?Closure(string, int, int, ?string=): void  $onProgress
     */
    public function execute(
        int $limit = 300,
        int $batchSize = 30,
        bool $dryRun = false,
        ?Closure $onProposal = null,
        ?Closure $onProgress = null,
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
        [$candidatesForGemini, $skippedByDeezer] = $this->deezerVerifier->filterVerified($candidates, $onProgress);

        // Paso 2: Normalización en lotes con Gemini
        $sentToGemini = $candidatesForGemini->count();
        [$proposals, $keptByGemini] = $this->evaluateWithGemini($candidatesForGemini, max(1, $batchSize), $onProgress);

        // Paso 3: Re-validación con Deezer para sugerencias fix/uncertain
        [$finalProposals, $deezerVerifiedCount] = $this->deezerVerifier->reverifyProposals($proposals, $onProgress);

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

    /**
     * @param  Collection<int, CatalogReviewCandidateData>  $candidates
     * @param  ?Closure(string, int, int, ?string=): void  $onProgress
     * @return array{0: array<int, array{candidate: CatalogReviewCandidateData, suggestion: TrackNormalizationSuggestionData}>, 1: int}
     */
    private function evaluateWithGemini(Collection $candidates, int $batchSize, ?Closure $onProgress = null): array
    {
        if ($candidates->isEmpty()) {
            return [[], 0];
        }

        $total = $candidates->count();
        $processed = 0;

        $candidatesById = $candidates->keyBy('trackId');
        $proposals = [];
        $keptByGemini = 0;
        $chunks = array_chunk($candidates->all(), $batchSize);
        $totalBatches = count($chunks);

        foreach ($chunks as $batchIndex => $chunk) {
            $batchMessage = sprintf('Lote %d/%d', $batchIndex + 1, $totalBatches);

            if ($onProgress instanceof Closure) {
                $onProgress('gemini', $processed, $total, $batchMessage);
            }

            try {
                $suggestions = $this->geminiClient->normalizeTracksBatch(
                    $chunk,
                    onRetry: $onProgress instanceof Closure
                        ? static fn (string $retryMessage): mixed => $onProgress('gemini', $processed, $total, $batchMessage.' · '.$retryMessage)
                        : null,
                );
            } catch (GeminiApiException $geminiApiException) {
                Log::warning('Gemini batch failed during catalog audit; skipping failed chunk and keeping prior batches.', [
                    'batch' => $batchIndex + 1,
                    'total_batches' => $totalBatches,
                    'chunk_count' => count($chunk),
                    'error' => $geminiApiException->getMessage(),
                ]);

                $processed += count($chunk);

                if ($onProgress instanceof Closure) {
                    $onProgress('gemini', $processed, $total, $batchMessage.' · omitido');
                }

                continue;
            }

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

            $processed += count($chunk);

            if ($onProgress instanceof Closure) {
                $onProgress('gemini', $processed, $total, $batchMessage);
            }
        }

        return [$proposals, $keptByGemini];
    }
}
