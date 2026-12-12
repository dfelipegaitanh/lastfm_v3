<?php

declare(strict_types=1);

namespace App\Services\LastFm;

use App\Data\LastFm\EnrichedChartTrackData;
use App\Models\LastFmAlbum;
use App\Models\LastFmArtist;
use App\Models\LastFmChart;
use App\Models\LastFmTrack;
use App\Models\LastFmTrackPlaycounts;
use Carbon\CarbonImmutable;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;

use function array_keys;
use function array_values;
use function mb_trim;

final class ChartCatalogWriter
{
    /** @var array<string, int> */
    private array $albumIdMap = [];

    /** @var array<string, int> */
    private array $artistIdMap = [];

    /** @var array<string, int> */
    private array $tagIdMap = [];

    /** @var array<string, int> */
    private array $trackIdMap = [];

    /** @var array<int, bool> */
    private array $trackTagsSyncedMap = [];

    /**
     * @param  Collection<int, EnrichedChartTrackData>  $tracks
     */
    public function write(LastFmChart $chart, Collection $tracks): void
    {
        $artistIdMap = $this->artistIdMap;
        $albumIdMap = $this->albumIdMap;
        $trackIdMap = $this->trackIdMap;
        $tagIdMap = $this->tagIdMap;
        $trackTagsSyncedMap = $this->trackTagsSyncedMap;

        DB::transaction(function () use (
            $chart,
            $tracks,
            &$artistIdMap,
            &$albumIdMap,
            &$trackIdMap,
            &$tagIdMap,
            &$trackTagsSyncedMap,
        ): void {
            if ($tracks->isNotEmpty()) {
                $now = CarbonImmutable::now()->toDateTimeString();

                $this->syncArtists($tracks, $now, $artistIdMap);
                $this->syncAlbums($tracks, $now, $artistIdMap, $albumIdMap);
                $this->syncTracks($tracks, $now, $artistIdMap, $albumIdMap, $trackIdMap);
                $this->syncTrackTags($tracks, $now, $artistIdMap, $albumIdMap, $trackIdMap, $tagIdMap, $trackTagsSyncedMap);
                $this->upsertPlaycounts($chart, $tracks, $artistIdMap, $albumIdMap, $trackIdMap);
            }

            $chart->markAsSynced();
        });

        $this->artistIdMap = $artistIdMap;
        $this->albumIdMap = $albumIdMap;
        $this->trackIdMap = $trackIdMap;
        $this->tagIdMap = $tagIdMap;
        $this->trackTagsSyncedMap = $trackTagsSyncedMap;
    }

    private function albumKey(int $artistId, string $albumName): string
    {
        return $artistId."\0".$albumName;
    }

    private function normalizeMbid(?string $mbid): ?string
    {
        return $mbid !== null && $mbid !== '' ? $mbid : null;
    }

    /**
     * @param  array<string, int>  $albumIdMap
     */
    private function resolveAlbumId(int $artistId, EnrichedChartTrackData $enriched, array &$albumIdMap): int
    {
        $albumName = $enriched->metadata->album;
        $key = $this->albumKey($artistId, $albumName);

        if (isset($albumIdMap[$key])) {
            return $albumIdMap[$key];
        }

        return $albumIdMap[$key] = LastFmAlbum::firstOrCreate(
            ['last_fm_artist_id' => $artistId, 'name' => $albumName],
            ['mbid' => $enriched->metadata->albumMbid],
        )->id;
    }

    /**
     * @param  array<string, int>  $artistIdMap
     */
    private function resolveArtistId(EnrichedChartTrackData $enriched, array &$artistIdMap): int
    {
        $artistName = $enriched->entry->artist;

        if (isset($artistIdMap[$artistName])) {
            return $artistIdMap[$artistName];
        }

        $artistMbid = $this->normalizeMbid($enriched->entry->artistMbid);

        return $artistIdMap[$artistName] = LastFmArtist::firstOrCreate(
            ['name' => $artistName],
            ['mbid' => $artistMbid],
        )->id;
    }

    /**
     * @param  array<string, int>  $trackIdMap
     */
    private function resolveTrackId(int $artistId, int $albumId, EnrichedChartTrackData $enriched, array &$trackIdMap): int
    {
        $trackName = $enriched->entry->track;
        $key = $this->trackKey($artistId, $albumId, $trackName);

        if (isset($trackIdMap[$key])) {
            return $trackIdMap[$key];
        }

        $trackMbid = $this->normalizeMbid($enriched->entry->trackMbid);

        return $trackIdMap[$key] = LastFmTrack::firstOrCreate(
            ['last_fm_artist_id' => $artistId, 'last_fm_album_id' => $albumId, 'name' => $trackName],
            [
                'mbid' => $trackMbid,
                'needs_review' => $enriched->metadata->needsReview,
            ],
        )->id;
    }

    /**
     * @param  Collection<int, EnrichedChartTrackData>  $tracks
     * @param  array<string, int>  $artistIdMap
     * @param  array<string, int>  $albumIdMap
     */
    private function syncAlbums(Collection $tracks, string $now, array &$artistIdMap, array &$albumIdMap): void
    {
        /** @var array<string, array{last_fm_artist_id: int, name: string, mbid: ?string, created_at: string, updated_at: string}> $missing */
        $missing = [];
        /** @var array<int, int> $artistIds */
        $artistIds = [];
        /** @var array<string, string> $albumNames */
        $albumNames = [];

        foreach ($tracks as $enriched) {
            $artistId = $this->resolveArtistId($enriched, $artistIdMap);
            $albumName = $enriched->metadata->album;
            $key = $this->albumKey($artistId, $albumName);

            if (isset($albumIdMap[$key])) {
                continue;
            }

            $albumMbid = $enriched->metadata->albumMbid;

            if (! isset($missing[$key])) {
                $missing[$key] = [
                    'last_fm_artist_id' => $artistId,
                    'name' => $albumName,
                    'mbid' => $albumMbid,
                    'created_at' => $now,
                    'updated_at' => $now,
                ];
                $artistIds[$artistId] = $artistId;
                $albumNames[$albumName] = $albumName;
            } elseif ($missing[$key]['mbid'] === null && $albumMbid !== null) {
                $missing[$key]['mbid'] = $albumMbid;
            }
        }

        if ($missing === []) {
            return;
        }

        DB::table('last_fm_albums')->insertOrIgnore(array_values($missing));

        $rows = DB::table('last_fm_albums')
            ->whereIn('last_fm_artist_id', array_values($artistIds))
            ->whereIn('name', array_values($albumNames))
            ->get(['id', 'last_fm_artist_id', 'name']);

        foreach ($rows as $row) {
            $key = $this->albumKey((int) $row->last_fm_artist_id, (string) $row->name);
            $albumIdMap[$key] = (int) $row->id;
        }
    }

    /**
     * @param  Collection<int, EnrichedChartTrackData>  $tracks
     * @param  array<string, int>  $artistIdMap
     */
    private function syncArtists(Collection $tracks, string $now, array &$artistIdMap): void
    {
        /** @var array<string, array{name: string, mbid: ?string, created_at: string, updated_at: string}> $missing */
        $missing = [];

        foreach ($tracks as $enriched) {
            $artistName = $enriched->entry->artist;

            if (isset($artistIdMap[$artistName])) {
                continue;
            }

            $artistMbid = $this->normalizeMbid($enriched->entry->artistMbid);

            if (! isset($missing[$artistName])) {
                $missing[$artistName] = [
                    'name' => $artistName,
                    'mbid' => $artistMbid,
                    'created_at' => $now,
                    'updated_at' => $now,
                ];
            } elseif ($missing[$artistName]['mbid'] === null && $artistMbid !== null) {
                $missing[$artistName]['mbid'] = $artistMbid;
            }
        }

        if ($missing === []) {
            return;
        }

        DB::table('last_fm_artists')->insertOrIgnore(array_values($missing));

        $rows = DB::table('last_fm_artists')
            ->whereIn('name', array_keys($missing))
            ->get(['id', 'name']);

        foreach ($rows as $row) {
            $artistIdMap[(string) $row->name] = (int) $row->id;
        }
    }

    /**
     * @param  Collection<int, EnrichedChartTrackData>  $tracks
     * @param  array<string, int>  $artistIdMap
     * @param  array<string, int>  $albumIdMap
     * @param  array<string, int>  $trackIdMap
     */
    private function syncTracks(
        Collection $tracks,
        string $now,
        array &$artistIdMap,
        array &$albumIdMap,
        array &$trackIdMap,
    ): void {
        /** @var array<string, array{last_fm_artist_id: int, last_fm_album_id: int, name: string, mbid: ?string, needs_review: bool, created_at: string, updated_at: string}> $missing */
        $missing = [];
        /** @var array<int, int> $artistIds */
        $artistIds = [];
        /** @var array<int, int> $albumIds */
        $albumIds = [];
        /** @var array<string, string> $trackNames */
        $trackNames = [];

        foreach ($tracks as $enriched) {
            $artistId = $this->resolveArtistId($enriched, $artistIdMap);
            $albumId = $this->resolveAlbumId($artistId, $enriched, $albumIdMap);
            $trackName = $enriched->entry->track;
            $key = $this->trackKey($artistId, $albumId, $trackName);

            if (isset($trackIdMap[$key])) {
                continue;
            }

            $trackMbid = $this->normalizeMbid($enriched->entry->trackMbid);

            if (! isset($missing[$key])) {
                $missing[$key] = [
                    'last_fm_artist_id' => $artistId,
                    'last_fm_album_id' => $albumId,
                    'name' => $trackName,
                    'mbid' => $trackMbid,
                    'needs_review' => $enriched->metadata->needsReview,
                    'created_at' => $now,
                    'updated_at' => $now,
                ];
                $artistIds[$artistId] = $artistId;
                $albumIds[$albumId] = $albumId;
                $trackNames[$trackName] = $trackName;
            } else {
                if ($missing[$key]['mbid'] === null && $trackMbid !== null) {
                    $missing[$key]['mbid'] = $trackMbid;
                }

                $missing[$key]['needs_review'] = $missing[$key]['needs_review'] || $enriched->metadata->needsReview;
            }
        }

        if ($missing === []) {
            return;
        }

        DB::table('last_fm_tracks')->insertOrIgnore(array_values($missing));

        $rows = DB::table('last_fm_tracks')
            ->whereIn('last_fm_artist_id', array_values($artistIds))
            ->whereIn('last_fm_album_id', array_values($albumIds))
            ->whereIn('name', array_values($trackNames))
            ->get(['id', 'last_fm_artist_id', 'last_fm_album_id', 'name']);

        foreach ($rows as $row) {
            $key = $this->trackKey(
                (int) $row->last_fm_artist_id,
                (int) $row->last_fm_album_id,
                (string) $row->name,
            );
            $trackIdMap[$key] = (int) $row->id;
        }
    }

    /**
     * @param  Collection<int, EnrichedChartTrackData>  $tracks
     * @param  array<string, int>  $artistIdMap
     * @param  array<string, int>  $albumIdMap
     * @param  array<string, int>  $trackIdMap
     * @param  array<string, int>  $tagIdMap
     * @param  array<int, bool>  $trackTagsSyncedMap
     */
    private function syncTrackTags(
        Collection $tracks,
        string $now,
        array &$artistIdMap,
        array &$albumIdMap,
        array &$trackIdMap,
        array &$tagIdMap,
        array &$trackTagsSyncedMap,
    ): void {
        /** @var array<string, array{name: string, created_at: string, updated_at: string}> $missingTags */
        $missingTags = [];

        /** @var array<int, array<int, string>> $pendingTrackTags */
        $pendingTrackTags = [];

        foreach ($tracks as $enriched) {
            $artistId = $this->resolveArtistId($enriched, $artistIdMap);
            $albumId = $this->resolveAlbumId($artistId, $enriched, $albumIdMap);
            $trackId = $this->resolveTrackId($artistId, $albumId, $enriched, $trackIdMap);

            if (isset($trackTagsSyncedMap[$trackId]) || isset($pendingTrackTags[$trackId])) {
                continue;
            }

            $pendingTrackTags[$trackId] = $enriched->metadata->tags;

            foreach ($enriched->metadata->tags as $tagName) {
                $normalizedTag = mb_trim($tagName);

                if ($normalizedTag === '' || isset($tagIdMap[$normalizedTag]) || isset($missingTags[$normalizedTag])) {
                    continue;
                }

                $missingTags[$normalizedTag] = [
                    'name' => $normalizedTag,
                    'created_at' => $now,
                    'updated_at' => $now,
                ];
            }
        }

        if ($missingTags !== []) {
            DB::table('last_fm_tags')->insertOrIgnore(array_values($missingTags));

            $rows = DB::table('last_fm_tags')
                ->whereIn('name', array_keys($missingTags))
                ->get(['id', 'name']);

            foreach ($rows as $row) {
                $tagIdMap[(string) $row->name] = (int) $row->id;
            }
        }

        /** @var array<string, array{last_fm_tag_id: int, last_fm_track_id: int, created_at: string, updated_at: string}> $pivotRows */
        $pivotRows = [];

        foreach ($pendingTrackTags as $trackId => $tags) {
            foreach ($tags as $tagName) {
                $normalizedTag = mb_trim($tagName);

                if ($normalizedTag === '' || ! isset($tagIdMap[$normalizedTag])) {
                    continue;
                }

                $tagId = $tagIdMap[$normalizedTag];
                $pivotKey = $tagId."\0".$trackId;

                $pivotRows[$pivotKey] = [
                    'last_fm_tag_id' => $tagId,
                    'last_fm_track_id' => $trackId,
                    'created_at' => $now,
                    'updated_at' => $now,
                ];
            }

            $trackTagsSyncedMap[$trackId] = true;
        }

        if ($pivotRows !== []) {
            DB::table('last_fm_tag_last_fm_track')->insertOrIgnore(array_values($pivotRows));
        }
    }

    private function trackKey(int $artistId, int $albumId, string $trackName): string
    {
        return $artistId."\0".$albumId."\0".$trackName;
    }

    /**
     * @param  Collection<int, EnrichedChartTrackData>  $tracks
     * @param  array<string, int>  $artistIdMap
     * @param  array<string, int>  $albumIdMap
     * @param  array<string, int>  $trackIdMap
     */
    private function upsertPlaycounts(
        LastFmChart $chart,
        Collection $tracks,
        array &$artistIdMap,
        array &$albumIdMap,
        array &$trackIdMap,
    ): void {
        /** @var array<int, array{last_fm_chart_id: int, last_fm_track_id: int, playcount: int, rank: int}> $playcountsByTrackId */
        $playcountsByTrackId = [];

        foreach ($tracks as $enriched) {
            $artistId = $this->resolveArtistId($enriched, $artistIdMap);
            $albumId = $this->resolveAlbumId($artistId, $enriched, $albumIdMap);
            $trackId = $this->resolveTrackId($artistId, $albumId, $enriched, $trackIdMap);

            if (isset($playcountsByTrackId[$trackId])) {
                continue;
            }

            $playcountsByTrackId[$trackId] = [
                'last_fm_chart_id' => $chart->id,
                'last_fm_track_id' => $trackId,
                'playcount' => $enriched->entry->playcount,
                'rank' => $enriched->entry->rank,
            ];
        }

        if ($playcountsByTrackId !== []) {
            LastFmTrackPlaycounts::upsert(
                array_values($playcountsByTrackId),
                ['last_fm_chart_id', 'last_fm_track_id'],
                ['playcount', 'rank'],
            );
        }
    }
}
