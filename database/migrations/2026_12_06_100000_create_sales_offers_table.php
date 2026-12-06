<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Offers of field salespeople (docs/W.md section 17): a 3D model of a municipality from the map tool's measurements, priced by the
 * price list of the settings (`sales_prices`) and sent by e-mail with a public page behind an unguessable token. Not a CRM: mail,
 * calendar and contacts stay in Google Workspace; an offer keeps only what the salesperson needs on the spot and the answer.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('sales_offers', function (Blueprint $table) {
            $table->id();
            $table->string('token', 64)->unique();
            // the salesperson who made it
            $table->foreignId('user_id')->constrained()->cascadeOnDelete();
            // draft | sent | interested | considering | declined | ordered (SalesOffer::STATUSES; 24 leaves room)
            $table->string('status', 24)->default('draft')->index();
            // the place: as the ČÚZK search named it, its point, and the map's settings as MapBuilder::clean leaves them
            $table->string('place_name', 160);
            $table->decimal('lat', 10, 6);
            $table->decimal('lon', 10, 6);
            $table->json('params');
            // window | village | rect; tiles of the model; plate mm a side; metres a tile shows
            $table->string('area', 16)->default('window');
            $table->unsignedSmallInteger('tiles')->default(1);
            $table->unsignedSmallInteger('plate_mm')->default(180);
            $table->unsignedSmallInteger('side_m')->default(250);
            $table->boolean('frame')->default(false);
            $table->boolean('label')->default(false);
            // the 3D model built by the map tool (owned by the salesperson); null until one is built
            $table->foreignId('model_file_id')->nullable()->constrained('model_files')->nullOnDelete();
            // the recipient
            $table->string('municipality', 160);
            $table->string('contact_name', 160)->nullable();
            $table->string('contact_role', 160)->nullable();
            $table->string('email', 190)->nullable();
            $table->string('phone', 60)->nullable();
            // a personal line for the e-mail (the recipient reads it) and the salesperson's own note (never sent)
            $table->text('message')->nullable();
            $table->text('note')->nullable();
            $table->date('next_step_on')->nullable();
            // the price it was sent with: the breakdown (SalesPrices::quote) and the totals in CZK
            $table->json('price');
            $table->decimal('price_net', 12, 2)->default(0);
            $table->decimal('price_gross', 12, 2)->default(0);
            $table->string('currency', 3)->default('CZK');
            $table->date('valid_until')->nullable();
            $table->string('locale', 5)->default('cs');
            $table->timestamp('sent_at')->nullable();
            $table->timestamp('last_sent_at')->nullable();
            $table->unsignedSmallInteger('sent_count')->default(0);
            // the recipient's click on the public page: interested | declined, the message and the invoice details given
            $table->string('response', 24)->nullable();
            $table->timestamp('responded_at')->nullable();
            $table->text('response_message')->nullable();
            $table->json('invoice')->nullable();
            // an interest the office has dealt with ("k vyřízení" until then)
            $table->timestamp('handled_at')->nullable();
            $table->timestamps();
            $table->index(['user_id', 'created_at']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('sales_offers');
    }
};
