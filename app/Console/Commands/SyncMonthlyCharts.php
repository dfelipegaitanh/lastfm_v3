<?php

declare(strict_types=1);

namespace App\Console\Commands;

use App\Actions\LastFm\DiscoverMonthlyChartsAction;
use App\Actions\LastFm\SyncUserMonthlyChartsAction;
use App\Clients\LastFmClient;
use App\Data\LastFm\ChartWindowData;
use App\Traits\Commands\LastFmTrait;
use Illuminate\Console\Attributes\Description;
use Illuminate\Console\Attributes\Signature;
use Illuminate\Console\Command;

use function gmdate;

#[Signature('lastfm:sync-monthly {user?} {--limit=}')]
#[Description('Sync last.fm charts by month')]
final class SyncMonthlyCharts extends Command
{
    use LastFmTrait;

    public function handle(
        DiscoverMonthlyChartsAction $discoverMonthlyCharts,
        SyncUserMonthlyChartsAction $syncAction,
        LastFmClient $client,
    ): void {
        $user = $this->getUser($client);

        $limit = $this->getLimit('services.lastfm.top_songs_by_month');

        $showLogs = (bool) config('services.lastfm.show_logs', false);

        $this->info('Sincronizando Last.fm para el usuario: '.$user);

        $discovered = $discoverMonthlyCharts->execute($user);

        dump([
            'user' => $discovered->profile->username,
            'limit' => $limit,
            'showLogs' => $showLogs,
            'period' => $discovered->period->value,
            'registered_utc' => gmdate('Y-m-d H:i:s', $discovered->profile->registeredAt),
            'total_months' => $discovered->windows->count(),
            'first_3' => $discovered->windows->take(3)->map(static fn (ChartWindowData $w): array => [$w->periodLabel(), $w->from, $w->to])->all(),
            'last_3' => $discovered->windows->slice(-3)->map(static fn (ChartWindowData $w): array => [$w->periodLabel(), $w->from, $w->to])->all(),
        ]);

        $this->info('Usuario registrado desde: '.gmdate('Y-m-d H:i:s', $discovered->profile->registeredAt).' UTC');
    }
}
