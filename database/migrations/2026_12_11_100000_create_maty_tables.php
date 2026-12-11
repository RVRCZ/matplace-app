<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Maty, the assistant of the pet statue page and of its order (docs/AN.md §30, round 1, Roman 11 Dec 2026): her talks with
 * visitors, the messages of a talk with what the model answered and what it cost, and the weekly digests made of them.
 * The transcripts are deleted after 90 days (matplace:maty-prune); an e-mail is kept only when the visitor leaves a
 * question (an intake request, not here). ai_calls gets the tokens a call read from the prompt cache.
 *
 * Widths of the short columns against their longest value (SQLite hides an overflow, MariaDB does not): status `open` |
 * `full` (4 of 16); page `pet` | `order` (5 of 16); role `user` | `maty` | `event` (5 of 12); signal_kind `delivery` (8 of 16);
 * digest status `failed` (6 of 16).
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('maty_talks', function (Blueprint $table) {
            $table->id();
            $table->string('token', 32)->unique();
            $table->unsignedBigInteger('anonymous_session_id')->nullable()->index();
            $table->unsignedBigInteger('user_id')->nullable();
            $table->unsignedBigInteger('farm_order_id')->nullable();        // the order the talk went on to (part B)
            $table->string('locale', 5)->default('cs');
            $table->string('page', 16);                                     // where it began
            $table->string('source', 20)->nullable();                       // Track::origin of the visit
            $table->json('utm')->nullable();
            $table->string('status', 16)->default('open');
            $table->unsignedSmallInteger('messages')->default(0);           // the visitor's messages
            $table->decimal('cost_czk', 10, 4)->default(0);
            $table->boolean('staff')->default(false);                       // an admin's or a test's talk: kept out of the numbers and the digest
            $table->timestamp('last_message_at')->nullable();
            $table->timestamps();
            $table->index('created_at');
        });

        Schema::create('maty_messages', function (Blueprint $table) {
            $table->id();
            $table->foreignId('maty_talk_id')->constrained('maty_talks')->cascadeOnDelete();
            $table->string('role', 12);
            $table->text('text')->nullable();
            $table->json('actions')->nullable();                            // maty: the buttons offered; event: the button pressed
            $table->string('signal_kind', 16)->nullable();
            $table->string('signal_note', 300)->nullable();
            $table->json('state')->nullable();                              // user: the state of the page the message came with
            $table->string('model', 60)->nullable();
            $table->unsignedInteger('tokens_in')->nullable();
            $table->unsignedInteger('tokens_out')->nullable();
            $table->unsignedInteger('tokens_cached')->nullable();           // read from the prompt cache (non-zero from the second message on)
            $table->unsignedInteger('ms')->nullable();
            $table->boolean('fixed')->default(false);                       // a fixed sentence instead of the model's (a failure, a limit)
            $table->timestamp('created_at')->useCurrent();
            $table->index('created_at');
        });

        Schema::create('maty_digests', function (Blueprint $table) {
            $table->id();
            $table->timestamp('period_from')->nullable();
            $table->timestamp('period_to')->nullable();
            $table->unsignedInteger('talks')->default(0);
            $table->string('status', 16);
            $table->json('numbers')->nullable();                            // what the digest was made of: the funnel, the refusals, the exits
            $table->json('findings')->nullable();
            $table->json('missed')->nullable();                             // what Maty did not know or said wrongly
            $table->string('model', 60)->nullable();
            $table->decimal('cost_czk', 10, 4)->default(0);
            $table->text('error')->nullable();
            $table->timestamp('mailed_at')->nullable();
            $table->timestamps();
        });

        Schema::table('ai_calls', function (Blueprint $table) {
            $table->unsignedInteger('tokens_cached')->nullable()->after('tokens_out');
        });
    }

    public function down(): void
    {
        Schema::table('ai_calls', function (Blueprint $table) {
            $table->dropColumn('tokens_cached');
        });
        Schema::dropIfExists('maty_digests');
        Schema::dropIfExists('maty_messages');
        Schema::dropIfExists('maty_talks');
    }
};
