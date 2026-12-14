<?php

declare(strict_types=1);

namespace App\Actions\LastFm;

use App\Data\LastFm\TrackMetadataData;
use App\Enums\LastFm\CatalogReviewStatus;
use App\Models\LastFmAlbum;
use App\Models\LastFmArtist;
use App\Models\LastFmTrack;
use App\Models\LastFmTrackPlaycounts;
use App\Models\LastFmTrackReview;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;

use function is_string;
use function min;

final class ResolveTrackReviewAction
{
    public function approve(LastFmTrackReview $review): LastFmTrack
    {
        return DB::transaction(function () use ($review): LastFmTrack {
            $track = LastFmTrack::query()
                ->with(['artist', 'album'])
                ->findOrFail($review->last_fm_track_id);

            $oldAlbumId = $track->last_fm_album_id;

            $targetArtistName = $this->nonEmptyString($review->suggested_artist_name)
                ?? $track->artist->name;

            $targetAlbumName = $this->nonEmptyString($review->suggested_album_name)
                ?? $track->album?->name
                ?? TrackMetadataData::UNKNOWN_ALBUM;

            $targetTrackName = $this->nonEmptyString($review->suggested_track_name)
                ?? $track->name;

            $targetArtist = $targetArtistName === $track->artist->name
                ? $track->artist
                : LastFmArtist::query()->firstOrCreate(['name' => $targetArtistName]);

            $targetAlbum = LastFmAlbum::query()->firstOrCreate([
                'last_fm_artist_id' => $targetArtist->id,
                'name' => $targetAlbumName,
            ]);

            $existingTarget = LastFmTrack::query()
                ->where('last_fm_artist_id', $targetArtist->id)
                ->where('last_fm_album_id', $targetAlbum->id)
                ->where('name', $targetTrackName)
                ->where('id', '!=', $track->id)
                ->first();

            if ($existingTarget instanceof LastFmTrack) {
                $this->mergePlaycounts($track, $existingTarget);
                $this->mergeTags($track, $existingTarget);

                LastFmTrackReview::query()
                    ->where('last_fm_track_id', $track->id)
                    ->where('id', '!=', $review->id)
                    ->update(['last_fm_track_id' => $existingTarget->id]);

                $review->forceFill([
                    'last_fm_track_id' => $existingTarget->id,
                    'status' => CatalogReviewStatus::Approved,
                ])->save();

                if ($existingTarget->needs_review) {
                    $existingTarget->forceFill(['needs_review' => false])->save();
                }

                $track->delete();

                $resolvedTrack = $existingTarget;
            } else {
                $track->forceFill([
                    'last_fm_artist_id' => $targetArtist->id,
                    'last_fm_album_id' => $targetAlbum->id,
                    'name' => $targetTrackName,
                    'needs_review' => false,
                ])->save();

                $review->forceFill([
                    'status' => CatalogReviewStatus::Approved,
                ])->save();

                $resolvedTrack = $track;
            }

            if ($oldAlbumId !== null && $oldAlbumId !== $targetAlbum->id) {
                $hasRemainingTracks = LastFmTrack::query()
                    ->where('last_fm_album_id', $oldAlbumId)
                    ->exists();

                if (! $hasRemainingTracks) {
                    LastFmAlbum::query()->where('id', $oldAlbumId)->delete();
                }
            }

            return $resolvedTrack->fresh(['artist', 'album']) ?? $resolvedTrack;
        });
    }

    public function dismiss(LastFmTrackReview $review): void
    {
        DB::transaction(function () use ($review): void {
            $review->forceFill([
                'status' => CatalogReviewStatus::Dismissed,
            ])->save();

            $track = LastFmTrack::query()->find($review->last_fm_track_id);

            if ($track instanceof LastFmTrack && $track->needs_review) {
                $track->forceFill(['needs_review' => false])->save();
            }
        });
    }

    private function bestRank(?int $firstRank, ?int $secondRank): ?int
    {
        if ($firstRank === null) {
            return $secondRank;
        }

        if ($secondRank === null) {
            return $firstRank;
        }

        return min($firstRank, $secondRank);
    }

    private function mergePlaycounts(LastFmTrack $source, LastFmTrack $target): void
    {
        $sourcePlaycounts = LastFmTrackPlaycounts::query()
            ->where('last_fm_track_id', $source->id)
            ->get();

        if ($sourcePlaycounts->isEmpty()) {
            return;
        }

        $targetByChart = LastFmTrackPlaycounts::query()
            ->where('last_fm_track_id', $target->id)
            ->get()
            ->keyBy('last_fm_chart_id');

        foreach ($sourcePlaycounts as $sourcePlaycount) {
            $targetPlaycount = $targetByChart->get($sourcePlaycount->last_fm_chart_id);

            if ($targetPlaycount instanceof LastFmTrackPlaycounts) {
                $targetPlaycount->forceFill([
                    'playcount' => $targetPlaycount->playcount + $sourcePlaycount->playcount,
                    'rank' => $this->bestRank($targetPlaycount->rank, $sourcePlaycount->rank),
                ])->save();

                $sourcePlaycount->delete();
            } else {
                $sourcePlaycount->forceFill([
                    'last_fm_track_id' => $target->id,
                ])->save();
            }
        }
    }

    private function mergeTags(LastFmTrack $source, LastFmTrack $target): void
    {
        $tagIds = DB::table('last_fm_tag_last_fm_track')
            ->where('last_fm_track_id', $source->id)
            ->pluck('last_fm_tag_id');

        if ($tagIds->isNotEmpty()) {
            $now = CarbonImmutable::now()->toDateTimeString();
            $rows = [];

            foreach ($tagIds as $tagId) {
                $rows[] = [
                    'last_fm_tag_id' => $tagId,
                    'last_fm_track_id' => $target->id,
                    'created_at' => $now,
                    'updated_at' => $now,
                ];
            }

            DB::table('last_fm_tag_last_fm_track')->insertOrIgnore($rows);
        }

        DB::table('last_fm_tag_last_fm_track')
            ->where('last_fm_track_id', $source->id)
            ->delete();
    }

    private function nonEmptyString(?string $value): ?string
    {
        if (! is_string($value)) {
            return null;
        }

        $trimmed = mb_trim($value);

        return $trimmed !== '' ? $trimmed : null;
    }
}
