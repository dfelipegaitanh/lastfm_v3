<?php

declare(strict_types=1);

use App\Models\LastFmTrack;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        DB::statement('DROP VIEW IF EXISTS last_fm_catalog_review_candidates');
        Schema::dropIfExists('last_fm_track_reviews');
    }

    /**
     * Run the migrations.
     */
    public function up(): void
    {
        Schema::create('last_fm_track_reviews', function (Blueprint $table): void {
            $table->id();
            $table->foreignIdFor(LastFmTrack::class, 'last_fm_track_id')->index();
            $table->string('status', 16)->default('pending')->index();
            $table->string('suggested_artist_name')->nullable();
            $table->string('suggested_album_name')->nullable();
            $table->string('suggested_track_name')->nullable();
            $table->text('reason');
            $table->decimal('confidence', 4, 3)->default(0);
            $table->unsignedBigInteger('deezer_track_id')->nullable();
            $table->string('deezer_artist_name')->nullable();
            $table->string('deezer_album_name')->nullable();
            $table->string('deezer_track_title')->nullable();
            $table->boolean('deezer_verified')->default(false)->index();
            $table->timestamps();
        });

        DB::statement(<<<'SQL'
            CREATE VIEW last_fm_catalog_review_candidates AS
            SELECT
                t.id AS track_id,
                a.id AS artist_id,
                a.name AS artist_name,
                al.id AS album_id,
                al.name AS album_name,
                t.name AS track_name,
                t.needs_review
            FROM last_fm_tracks t
            INNER JOIN last_fm_artists a ON a.id = t.last_fm_artist_id
            LEFT JOIN last_fm_albums al ON al.id = t.last_fm_album_id
            WHERE NOT EXISTS (
                SELECT 1
                FROM last_fm_track_reviews r
                WHERE r.last_fm_track_id = t.id
                  AND r.status IN ('pending', 'dismissed')
            )
            AND (
                t.needs_review = 1
                OR t.name LIKE '%(%' OR t.name LIKE '%)%'
                OR t.name LIKE '%[%' OR t.name LIKE '%]%'
                OR al.name LIKE '%(%' OR al.name LIKE '%)%'
                OR al.name LIKE '%[%' OR al.name LIKE '%]%'
            )
        SQL);
    }
};
