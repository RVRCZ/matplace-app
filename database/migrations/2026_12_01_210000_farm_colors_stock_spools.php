<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/** Full spools (1 kg) on the farm's shelf: what the approval of a giant statue counts on top of the spools in the machines. */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('farm_colors', function (Blueprint $table) {
            $table->unsignedSmallInteger('stock_spools')->default(0);
        });
    }

    public function down(): void
    {
        Schema::table('farm_colors', function (Blueprint $table) {
            $table->dropColumn('stock_spools');
        });
    }
};
