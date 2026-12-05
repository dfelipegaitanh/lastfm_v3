<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::table('last_fm_tracks', function (Blueprint $table): void {
            $table->dropUnique('lfm_tracks_artist_album_name_unique');
            $table->dropIndex('lfm_tracks_artist_name_index');
            $table->index(['last_fm_artist_id', 'last_fm_album_id', 'name'], 'lfm_tracks_artist_album_name_index');
        });

        Schema::table('last_fm_albums', function (Blueprint $table): void {
            $table->dropUnique('lfm_albums_artist_name_unique');
            $table->index(['last_fm_artist_id', 'name'], 'lfm_albums_artist_name_index');
        });
    }

    /**
     * Run the migrations.
     */
    public function up(): void
    {
        Schema::table('last_fm_albums', function (Blueprint $table): void {
            $table->dropIndex('lfm_albums_artist_name_index');
            $table->unique(['last_fm_artist_id', 'name'], 'lfm_albums_artist_name_unique');
        });

        Schema::table('last_fm_tracks', function (Blueprint $table): void {
            $table->dropIndex('lfm_tracks_artist_album_name_index');
            $table->unique(['last_fm_artist_id', 'last_fm_album_id', 'name'], 'lfm_tracks_artist_album_name_unique');
            $table->index(['last_fm_artist_id', 'name'], 'lfm_tracks_artist_name_index');
        });
    }
};
