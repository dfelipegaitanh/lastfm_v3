<?php

declare(strict_types=1);

namespace App\Services\LastFm;

use App\Clients\LastFmClient;
use App\Data\LastFm\ChartTrackEntryData;
use App\Data\LastFm\EnrichedChartTrackData;
use App\Data\LastFm\TrackMetadataData;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;

use function array_chunk;
use function array_map;
use function array_unique;
use function array_values;
use function is_string;
use function mb_trim;

final class TrackMetadataResolver
{
    private const int DB_LOOKUP_CHUNK_SIZE = 400;

    /** @var array<string, TrackMetadataData> */
    private array $memoryCache = [];

    public function __construct(
        private readonly LastFmClient $client,
    ) {}

    /**
     * @param  Collection<int, ChartTrackEntryData>  $entries
     * @return Collection<int, EnrichedChartTrackData>
     */
    public function resolveBatch(Collection $entries): Collection
    {
        if ($entries->isEmpty()) {
            return new Collection;
        }

        /** @var array<string, ChartTrackEntryData> $unresolved */
        $unresolved = [];

        foreach ($entries as $entry) {
            $key = $entry->lookupKey();

            if (isset($this->memoryCache[$key])) {
                continue;
            }

            if (mb_trim($entry->artist) === '' || mb_trim($entry->track) === '') {
                $this->memoryCache[$key] = TrackMetadataData::unknown(needsReview: true);

                continue;
            }

            $unresolved[$key] ??= $entry;
        }

        if ($unresolved !== []) {
            $unresolved = $this->resolveFromLocalCatalog($unresolved);
        }

        if ($unresolved !== []) {
            $this->resolveFromApi($unresolved);
        }

        return $entries
            ->map(fn (ChartTrackEntryData $entry): EnrichedChartTrackData => new EnrichedChartTrackData(
                entry: $entry,
                metadata: $this->memoryCache[$entry->lookupKey()] ?? TrackMetadataData::unknown(),
            ))
            ->values();
    }

    private function getArtistNames(array $chunk): array
    {
        return array_values(array_unique(array_map(
            static fn (ChartTrackEntryData $entry): string => $entry->artist,
            $chunk,
        )));
    }

    private function getTrackNames(array $chunk): array
    {
        return array_values(array_unique(array_map(
            static fn (ChartTrackEntryData $entry): string => $entry->track,
            $chunk,
        )));
    }

    private function getTracks(array $artistNames, array $trackNames)
    {
        return DB::table('last_fm_tracks')
            ->join('last_fm_artists', 'last_fm_artists.id', '=', 'last_fm_tracks.last_fm_artist_id')
            ->leftJoin('last_fm_albums', 'last_fm_albums.id', '=', 'last_fm_tracks.last_fm_album_id')
            ->leftJoin('last_fm_tag_last_fm_track', 'last_fm_tag_last_fm_track.last_fm_track_id', '=', 'last_fm_tracks.id')
            ->leftJoin('last_fm_tags', 'last_fm_tags.id', '=', 'last_fm_tag_last_fm_track.last_fm_tag_id')
            ->whereIn('last_fm_artists.name', $artistNames)
            ->whereIn('last_fm_tracks.name', $trackNames)
            ->orderBy('last_fm_tracks.id')
            ->get([
                'last_fm_tracks.id as track_id',
                'last_fm_tracks.needs_review as needs_review',
                'last_fm_artists.name as artist_name',
                'last_fm_tracks.name as track_name',
                'last_fm_albums.name as album_name',
                'last_fm_albums.mbid as album_mbid',
                'last_fm_tags.name as tag_name',
            ]);
    }

    /**
     * @param  array<string, ChartTrackEntryData>  $unresolved
     */
    private function resolveFromApi(array $unresolved): void
    {
        /** @var array<string, array{artist: string, track: string, autocorrect: int}> $pairs */
        $pairs = [];

        foreach ($unresolved as $key => $entry) {
            $pairs[$key] = [
                'artist' => $entry->artist,
                'track' => $entry->track,
                'autocorrect' => 1,
            ];
        }

        $fetched = $this->client->getTrackInfoBatch($pairs);

        foreach ($unresolved as $key => $entry) {
            $this->memoryCache[$key] = $fetched[$key] ?? TrackMetadataData::unknown();
        }
    }

    /**
     * @param  array<string, ChartTrackEntryData>  $unresolved
     * @return array<string, ChartTrackEntryData>
     */
    private function resolveFromLocalCatalog(array $unresolved): array
    {
        /** @var array<int, array{key: string, album: string, albumMbid: ?string, needsReview: bool, tags: array<string, string>}> $tracksById */
        $tracksById = [];

        foreach (array_chunk($unresolved, self::DB_LOOKUP_CHUNK_SIZE, true) as $chunk) {

            $artistNames = $this->getArtistNames($chunk);
            $trackNames = $this->getTrackNames($chunk);

            $rows = $this->getTracks($artistNames, $trackNames);

            foreach ($rows as $row) {
                $key = ($row->artist_name)."\0".($row->track_name);

                if (! isset($unresolved[$key])) {
                    continue;
                }

                $trackId = (int) $row->track_id;

                if (! isset($tracksById[$trackId])) {
                    $albumName = is_string($row->album_name) && mb_trim($row->album_name) !== ''
                        ? $row->album_name
                        : TrackMetadataData::UNKNOWN_ALBUM;
                    $albumMbid = is_string($row->album_mbid) && $row->album_mbid !== ''
                        ? $row->album_mbid
                        : null;

                    $tracksById[$trackId] = [
                        'key' => $key,
                        'album' => $albumName,
                        'albumMbid' => $albumMbid,
                        'needsReview' => (bool) $row->needs_review,
                        'tags' => [],
                    ];
                }

                if (is_string($row->tag_name) && mb_trim($row->tag_name) !== '') {
                    $tracksById[$trackId]['tags'][$row->tag_name] = $row->tag_name;
                }
            }
        }

        /** @var array<string, TrackMetadataData> $resolvedFromDb */
        $resolvedFromDb = [];

        foreach ($tracksById as $trackData) {
            $key = $trackData['key'];
            $candidate = new TrackMetadataData(
                album: $trackData['album'],
                albumMbid: $trackData['albumMbid'],
                tags: array_values($trackData['tags']),
                needsReview: $trackData['needsReview'],
            );

            if (
                ! isset($resolvedFromDb[$key])
                || (
                    $resolvedFromDb[$key]->album === TrackMetadataData::UNKNOWN_ALBUM
                    && $candidate->album !== TrackMetadataData::UNKNOWN_ALBUM
                )
            ) {
                $resolvedFromDb[$key] = $candidate;
            }
        }

        foreach ($resolvedFromDb as $key => $metadata) {
            $this->memoryCache[$key] = $metadata;
            unset($unresolved[$key]);
        }

        return $unresolved;
    }
}
