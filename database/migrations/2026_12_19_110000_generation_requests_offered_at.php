<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * The offer after the "ready" message (Roman, 19 Dec 2026): the contact left under the viewer is kept after the link went
 * out, so the farm can look at the model and send one offer with the prices and the link to the order; `offered_at` says
 * it went and the contact is wiped with it, or after GenerationReady::OFFER_DAYS days (matplace:prune).
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('generation_requests', function (Blueprint $table) {
            $table->timestamp('offered_at')->nullable()->after('notified_at');
        });
    }

    public function down(): void
    {
        Schema::table('generation_requests', function (Blueprint $table) {
            $table->dropColumn('offered_at');
        });
    }
};
