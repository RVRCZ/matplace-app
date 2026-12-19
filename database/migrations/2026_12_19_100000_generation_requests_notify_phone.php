<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * "Send me the result" by a text message as well (Roman, 19 Dec 2026): the visitor leaves an e-mail or a phone number
 * under the viewer while the model is made and gets one message with the link. The number is wiped once it went out,
 * like the address (App\Mail\GenerationReady::sendFor).
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('generation_requests', function (Blueprint $table) {
            $table->string('notify_phone', 20)->nullable()->after('notify_email');
        });
    }

    public function down(): void
    {
        Schema::table('generation_requests', function (Blueprint $table) {
            $table->dropColumn('notify_phone');
        });
    }
};
