<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * The texts of every pass through the model tools (the owner, 5 Dec 2026: "začneme si nechávat i texty z průchodů"): one row
 * for every attempt at POST /api/generate and what follows it (a change in words, the part designer's question and design,
 * the steps of the photo's preparation, the result), the refused ones and the admin's own included. Texts and codes only:
 * no photo, no IP address, no e-mail. App\Domain\Generation\PassLog writes it, `matplace:prune` deletes rows after 90 days,
 * /admin/farm/passes reads it (docs/X.md §11).
 *
 * The widths hold the longest value written (SQLite does not check them, MariaDB does): page ≤ 10 (Refusals::PAGES),
 * step ≤ 11, outcome ≤ 8, error ≤ 40 (PassLog cuts it), reason_code ≤ 64 (GenerationController::reasonCode), the token 12.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('generation_passes', function (Blueprint $table) {
            $table->id();
            $table->string('page', 24)->index();
            $table->string('kind', 16)->nullable();
            $table->string('step', 24);
            $table->string('outcome', 16)->index();
            $table->unsignedBigInteger('anonymous_session_id')->nullable()->index();
            $table->unsignedBigInteger('user_id')->nullable();
            $table->boolean('is_admin')->default(false);
            $table->string('locale', 5)->default('cs');
            $table->unsignedSmallInteger('http_status')->nullable();
            // what the answer said: the kind of the refusal (photo_rejected, wish_rejected, daily_limit…), the code the message
            // was chosen by (Refusals) and the check's own words as they came
            $table->string('error', 40)->nullable();
            $table->string('reason_code', 64)->nullable();
            $table->text('reason_text')->nullable();
            // what the customer typed, as typed
            $table->text('wish')->nullable();
            $table->text('prompt')->nullable();
            $table->string('pedestal_name', 100)->nullable();
            $table->string('pedestal_dedication', 160)->nullable();
            // what the reader made of it (its structured answer), and what the customer was told
            $table->json('understood')->nullable();
            $table->text('message')->nullable();
            $table->json('options')->nullable();
            $table->json('prep')->nullable();
            $table->json('timings')->nullable();
            $table->text('service_error')->nullable();
            $table->string('generation_token', 40)->nullable()->index();
            $table->unsignedInteger('duration_ms')->nullable();
            $table->timestamps();
            $table->index('created_at');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('generation_passes');
    }
};
