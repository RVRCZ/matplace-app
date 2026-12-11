<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Where the consent to the terms of an order was given when it was not a tick on the page: `maty` = the button in Maty's
 * talk that carries the wording of the box, with the version of that wording (eight hex digits, maty.ts wordingVersion).
 * The version of the terms, the time and the address stay where they are (terms_version, terms_accepted_at, terms_ip).
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('farm_orders', function (Blueprint $table) {
            $table->string('terms_via', 16)->nullable()->after('terms_ip');
            $table->string('terms_wording', 8)->nullable()->after('terms_via');
        });
    }

    public function down(): void
    {
        Schema::table('farm_orders', function (Blueprint $table) {
            $table->dropColumn(['terms_via', 'terms_wording']);
        });
    }
};
