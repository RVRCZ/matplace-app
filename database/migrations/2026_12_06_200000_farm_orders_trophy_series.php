<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * A series of trophies as ONE order (docs/AX.md §19; the owner, 6 Dec 2026): the customer's order carries `series` (the token,
 * the pieces with their lines and colours, the price band); every piece is printed as a child order of its own (`kind` "piece",
 * `parent_id`, `piece`), which carries its own row in `series` too (App\Domain\Farm\TrophySeriesPrints).
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('farm_orders', function (Blueprint $table) {
            $table->json('series')->nullable();
        });
    }

    public function down(): void
    {
        Schema::table('farm_orders', function (Blueprint $table) {
            $table->dropColumn('series');
        });
    }
};
