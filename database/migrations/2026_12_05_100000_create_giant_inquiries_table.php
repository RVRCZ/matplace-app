<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Inquiries for a giant statue (Roman, 5 Dec 2026): above `giant_inquiry_from` the page shows no price, the visitor leaves an e-mail and
 * the farm sends an offer made of the calculated price. The offer is an ordinary farm order of the cut file (`farm_order_id`).
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('giant_inquiries', function (Blueprint $table) {
            $table->id();
            $table->string('token', 40)->unique();
            $table->foreignId('model_file_id')->constrained('model_files')->cascadeOnDelete();
            $table->foreignId('user_id')->nullable()->constrained()->nullOnDelete();
            $table->foreignId('anonymous_session_id')->nullable()->constrained('anonymous_sessions')->nullOnDelete();
            $table->string('email', 190);
            $table->string('name', 120)->nullable();
            $table->string('phone', 40)->nullable();
            $table->text('note')->nullable();
            $table->string('material', 40)->nullable();
            $table->string('locale', 5)->default('cs');
            $table->string('currency', 3)->default('CZK');
            // the calculated price when the inquiry came (CZK), for the operator: the offer counts it again
            $table->decimal('calc_czk', 10, 2)->nullable();
            // new | offered | closed
            $table->string('status', 12)->default('new')->index();
            $table->foreignId('farm_order_id')->nullable()->constrained('farm_orders')->nullOnDelete();
            $table->timestamp('offered_at')->nullable();
            $table->foreignId('offered_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamps();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('giant_inquiries');
    }
};
