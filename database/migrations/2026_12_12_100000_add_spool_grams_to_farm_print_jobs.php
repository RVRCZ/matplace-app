<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * What a print job that did not finish (failed, cancelled, stopped) took from the spools, in grams (Roman, 12 Dec 2026:
 * "odečítat podle reálné spotřeby i když se tisk nepovede, ale něco se vytiskne"). Null = nothing was settled for the job
 * (a finished job: its order settles the spools; a job from before this column). Written once, so a job closed twice
 * (the order stopped, then the agent's late word) takes from the spools once.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('farm_print_jobs', function (Blueprint $table) {
            $table->decimal('spool_grams', 8, 1)->nullable()->after('filament_used_mm');
        });
    }

    public function down(): void
    {
        Schema::table('farm_print_jobs', function (Blueprint $table) {
            $table->dropColumn('spool_grams');
        });
    }
};
