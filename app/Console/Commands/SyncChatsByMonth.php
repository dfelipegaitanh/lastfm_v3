<?php

declare(strict_types=1);

namespace App\Console\Commands;

use App\Actions\LastFm\SyncUserChartsByMonthAction;
use App\Clients\LastFmClient;
use App\Traits\Commands\LastFmTrait;
use Illuminate\Console\Attributes\Description;
use Illuminate\Console\Attributes\Signature;
use Illuminate\Console\Command;

#[Signature('lastfm:sync-chats-by-month {user?} {--limit=}')]
#[Description('Sync last.fm chats by month')]
final class SyncChatsByMonth extends Command
{
    use LastFmTrait;

    public function handle(SyncUserChartsByMonthAction $syncAction, LastFmClient $client): void
    {
        $user = $this->getUser($client);

        $limit = $this->getLimit('services.lastfm.top_songs_by_month');

        $showLogs = (bool) config('services.lastfm.show_logs', false);

        $this->info('Sincronizando Last.fm para el usuario: '.$user);

        $summary = null; // $this->getSummary($syncAction, $user, $limit, $showLogs);

        dump(compact('limit', 'syncAction', 'showLogs', 'summary', 'user'));

        // $this->info('Usuario registrado desde: '.$summary->registeredAt);
    }
}
