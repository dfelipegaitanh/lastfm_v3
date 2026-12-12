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
            $table->dropIndex('lfm_tracks_needs_review_index');
            $table->dropColumn('needs_review');
        });
    }

    /**
     * Run the migrations.
     */
    public function up(): void
    {
        Schema::table('last_fm_tracks', function (Blueprint $table): void {
            $table->boolean('needs_review')->default(false)->after('mbid')->index('lfm_tracks_needs_review_index');
        });
    }
};
