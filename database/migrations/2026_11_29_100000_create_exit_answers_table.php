<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * "Why are you leaving?" (Roman, 29 Nov 2026): the stream of the admin shows where visitors leave, not why. A visitor
 * about to leave a tool's page or an unpaid order is asked once (resources/js/calc/exit_survey.ts) and the answer is
 * kept here: one reason of a short list and, when they wrote some, their own words. No e-mail, no name.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('exit_answers', function (Blueprint $table) {
            $table->id();
            $table->string('ref', 24)->unique();
            $table->unsignedBigInteger('anonymous_session_id')->nullable()->index();
            $table->unsignedBigInteger('user_id')->nullable();
            $table->unsignedBigInteger('farm_order_id')->nullable();
            $table->string('page', 24);
            $table->string('step', 24)->nullable();
            $table->string('trigger', 8)->nullable();
            $table->unsignedInteger('ms')->nullable();
            $table->string('reason', 16)->index();
            $table->text('text')->nullable();
            $table->string('locale', 5)->default('cs');
            $table->timestamps();
            $table->index('created_at');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('exit_answers');
    }
};
