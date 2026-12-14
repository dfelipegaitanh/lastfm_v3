<?php

declare(strict_types=1);

namespace App\Console\Commands;

use App\Actions\LastFm\AuditCatalogAction;
use Illuminate\Console\Attributes\Description;
use Illuminate\Console\Attributes\Signature;
use Illuminate\Console\Command;
use Symfony\Component\Console\Helper\ProgressBar;

use function is_numeric;
use function min;
use function sprintf;

#[Signature('lastfm:audit-catalog {--limit=300} {--batch-size=30} {--dry-run}')]
#[Description('Audit Last.fm catalog tracks for metadata normalization using Deezer and Gemini')]
final class AuditCatalog extends Command
{
    public function handle(AuditCatalogAction $auditAction): int
    {
        $limitOption = $this->option('limit');
        $batchSizeOption = $this->option('batch-size');
        $dryRun = (bool) $this->option('dry-run');

        if (! is_numeric($limitOption) || (int) $limitOption <= 0) {
            $this->fail('El límite debe ser mayor a 0.');
        }

        if (! is_numeric($batchSizeOption) || (int) $batchSizeOption <= 0) {
            $this->fail('El tamaño de lote debe ser mayor a 0.');
        }

        $limit = (int) $limitOption;
        $batchSize = (int) $batchSizeOption;

        $this->info(sprintf(
            'Auditando catálogo Last.fm (limit=%d, batch-size=%d%s)...',
            $limit,
            $batchSize,
            $dryRun ? ', dry-run' : '',
        ));

        /** @var array<int, array<string, mixed>> $proposals */
        $proposals = [];
        /** @var ?ProgressBar $progressBar */
        $progressBar = null;
        /** @var ?string $activeStage */
        $activeStage = null;
        $stageLabels = [
            'deezer_prefilter' => 'Paso 1 · Pre-filtro Deezer',
            'gemini' => 'Paso 2 · Normalización Gemini',
            'deezer_reverify' => 'Paso 3 · Re-verificación Deezer',
        ];

        $summary = $auditAction->execute(
            limit: $limit,
            batchSize: $batchSize,
            dryRun: $dryRun,
            onProposal: static function (array $proposal) use (&$proposals, $dryRun): void {
                if ($dryRun) {
                    $proposals[] = $proposal;
                }
            },
            onProgress: function (string $stage, int $processed, int $total, ?string $message = null) use (&$progressBar, &$activeStage, $stageLabels): void {
                if ($total <= 0) {
                    return;
                }

                if ($activeStage !== $stage) {
                    if ($progressBar instanceof ProgressBar) {
                        $progressBar->finish();
                        $this->newLine();
                    }

                    $activeStage = $stage;
                    $this->line($stageLabels[$stage] ?? $stage);
                    $progressBar = $this->output->createProgressBar($total);
                    $progressBar->setFormat(' %current%/%max% [%bar%] %percent:3s%% · %elapsed:6s% / ~%estimated:-6s%%message%');
                    $progressBar->setMessage('');
                    $progressBar->start();
                }

                $progressBar?->setMessage($message !== null && $message !== '' ? ' · '.$message : '');
                $progressBar?->setProgress(min($processed, $total));

                if ($processed >= $total && $progressBar instanceof ProgressBar) {
                    $progressBar->finish();
                    $this->newLine();
                    $progressBar = null;
                    $activeStage = null;
                }
            },
        );

        if ($progressBar instanceof ProgressBar) {
            $progressBar->finish();
            $this->newLine();
        }

        if ($dryRun) {
            $this->newLine();

            if ($proposals === []) {
                $this->info('No se encontraron propuestas de normalización.');
            } else {
                $this->table(
                    ['Track ID', 'Actual', 'Propuesto', 'Acción', 'Confianza', 'Deezer', 'Motivo'],
                    collect($proposals)->map(static fn (array $proposal): array => [
                        $proposal['track_id'],
                        sprintf(
                            '%s | %s | %s',
                            $proposal['artist_name'],
                            $proposal['album_name'] ?? 'Unknown Album',
                            $proposal['track_name'],
                        ),
                        sprintf(
                            '%s | %s | %s',
                            $proposal['suggested_artist_name'] ?? '-',
                            $proposal['suggested_album_name'] ?? '-',
                            $proposal['suggested_track_name'] ?? '-',
                        ),
                        $proposal['action'],
                        sprintf('%.2f', $proposal['confidence']),
                        $proposal['deezer_verified'] ? 'Sí' : 'No',
                        $proposal['reason'],
                    ])->all(),
                    'borderless',
                );
            }
        }

        $this->newLine();
        $this->table(
            ['Métrica', 'Valor'],
            [
                ['Candidatos inspeccionados', $summary->candidatesInspected],
                ['Omitidos por Deezer (Step 1)', $summary->skippedByDeezer],
                ['Enviados a Gemini (Step 2)', $summary->sentToGemini],
                ['Mantenidos por Gemini (keep)', $summary->keptByGemini],
                ['Revisiones creadas', $summary->reviewsCreated],
                ['Verificados con Deezer (Step 3)', $summary->deezerVerifiedCount],
                ['Dry run', $summary->dryRun ? 'Sí' : 'No'],
            ],
            'borderless',
        );

        return self::SUCCESS;
    }
}
