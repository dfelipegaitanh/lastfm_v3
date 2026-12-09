<?php

declare(strict_types=1);

namespace App\Console\Commands;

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

    public function handle(LastFmClient $client): void
    {
        $user = $this->getUser($client);

        $limit = $this->getLimit('services.lastfm.top_songs_by_month');

        dd($user, $limit);
        $this->info('Syncing last.fm chats by month');
    }
}
