<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * A giant statue (docs/prompts/velka-socha.md): the customer's order carries `giant`; every part of it is printed as a
 * small order of its own (`kind` "piece", `parent_id`, `piece` = its number), on whichever machine has the colour and
 * takes the part (App\Domain\Farm\GiantPrints).
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('farm_orders', function (Blueprint $table) {
            $table->boolean('giant')->default(false);
            $table->unsignedBigInteger('parent_id')->nullable()->index();
            $table->unsignedSmallInteger('piece')->nullable();
        });
    }

    public function down(): void
    {
        Schema::table('farm_orders', function (Blueprint $table) {
            $table->dropIndex(['parent_id']);
            $table->dropColumn(['giant', 'parent_id', 'piece']);
        });
    }
};
