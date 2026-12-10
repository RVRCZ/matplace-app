<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Demands seen outside our own pages (a post in a Facebook group, docs/AY.md): what somebody asked for, the offer the
 * assistant made of it (the tool, the price, the link, the words of a reply) and what the operator thought of that
 * offer. Round 1 is a dry run: nothing here is ever sent to the person who asked.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('demands', function (Blueprint $table) {
            $table->id();
            // manual (pasted in the admin) | mail (a notification e-mail in the shared mailbox); 16 leaves room
            $table->string('source', 16)->default('manual');
            // the mailbox's message id of a demand that came by mail: one message, one demand
            $table->string('source_ref', 190)->nullable()->unique();
            // Facebook's addresses carry long tracking tails: a text, not a string of 500
            $table->text('source_url')->nullable();
            $table->string('group_name', 190)->nullable();
            $table->string('author', 160)->nullable();
            // what came in as it came (the pasted words, or the text of the e-mail) and the wish read out of it
            $table->text('raw');
            $table->text('wish')->nullable();
            $table->string('photo_path', 255)->nullable();
            // new | offered | skipped | failed (Demand::STATUSES; the longest is 7)
            $table->string('status', 16)->default('new')->index();
            $table->boolean('is_demand')->nullable();
            $table->json('read')->nullable();
            // the router's decision: tool | human, the tool's key, its parameters
            $table->string('route', 16)->nullable();
            $table->string('tool_key', 32)->nullable();
            $table->json('params')->nullable();
            $table->json('decision')->nullable();
            $table->float('confidence')->nullable();
            $table->json('price')->nullable();
            $table->string('offer_url', 500)->nullable();
            // the intake behind the link: the tool's page opens with the wish filled in (?intake=<token>)
            $table->foreignId('intake_id')->nullable()->constrained('intakes')->nullOnDelete();
            $table->text('reply')->nullable();
            $table->string('note', 500)->nullable();
            // good | tool | price | cannot | not_demand (Demand::VERDICTS; the longest is 10)
            $table->string('verdict', 16)->nullable()->index();
            $table->string('verdict_note', 500)->nullable();
            $table->foreignId('rated_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamp('rated_at')->nullable();
            // how many times the offer was made, and the earlier offers with their verdicts
            $table->unsignedSmallInteger('runs')->default(0);
            $table->json('history')->nullable();
            $table->string('error', 500)->nullable();
            $table->decimal('cost_czk', 10, 4)->nullable();
            $table->unsignedInteger('duration_ms')->nullable();
            $table->timestamp('received_at')->nullable();
            $table->timestamp('offered_at')->nullable();
            $table->timestamp('alerted_at')->nullable();
            $table->timestamps();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('demands');
    }
};
