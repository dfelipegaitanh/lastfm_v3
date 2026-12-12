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
        Schema::table('last_fm_charts', function (Blueprint $table): void {
            $table->dropUnique('lfm_charts_user_period_from_limit_unique');
            $table->unique(['user', 'from', 'play_count_limit'], 'lfm_charts_user_from_limit_unique');
            $table->dropColumn('period');
        });
    }

    /**
     * Run the migrations.
     */
    public function up(): void
    {
        Schema::table('last_fm_charts', function (Blueprint $table): void {
            $table->string('period', 16)->default('weekly')->after('play_count_limit');
            $table->dropUnique('lfm_charts_user_from_limit_unique');
            $table->unique(['user', 'period', 'from', 'play_count_limit'], 'lfm_charts_user_period_from_limit_unique');
        });
    }
};
