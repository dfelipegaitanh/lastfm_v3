<?php

declare(strict_types=1);

namespace App\Models;

use App\Enums\LastFm\ChartPeriod;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Attributes\Hidden;
use Illuminate\Database\Eloquent\Attributes\WithoutTimestamps;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsToMany;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Support\Collection;

#[WithoutTimestamps]
#[Fillable(['from', 'to', 'user', 'synced', 'play_count_limit', 'period'])]
#[Hidden(['created_at', 'updated_at'])]
final class LastFmChart extends Model
{
    public static function existingCharts(string $user, int $limit, ChartPeriod $period = ChartPeriod::Weekly): Collection
    {
        return self::where('user', $user)
            ->where('play_count_limit', $limit)
            ->where('period', $period->value)
            ->get()
            ->keyBy(fn (self $c): int => $c->from->timestamp);
    }

    public static function forChart(string|int $from, string|int $to, int $limit, string $user, ChartPeriod $period = ChartPeriod::Weekly): static
    {
        return self::create([
            'from' => $from,
            'to' => $to,
            'user' => $user,
            'play_count_limit' => $limit,
            'period' => $period,
        ]);
    }

    public function markAsSynced(): void
    {
        $this->synced = true;
        $this->save();
    }

    public function trackPlaycounts(): HasMany
    {
        return $this->hasMany(LastFmTrackPlaycounts::class, 'last_fm_chart_id');
    }

    public function tracks(): BelongsToMany
    {
        return $this->belongsToMany(
            LastFmTrack::class,
            'last_fm_track_playcounts',
            'last_fm_chart_id',
            'last_fm_track_id',
        )->withPivot(['playcount', 'rank'])->withTimestamps();
    }

    protected function casts(): array
    {
        return [
            'from' => 'datetime:Y-m-d H:i:s',
            'period' => ChartPeriod::class,
            'synced' => 'boolean',
            'to' => 'datetime:Y-m-d H:i:s',
        ];
    }
}
