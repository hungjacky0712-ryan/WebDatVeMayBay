<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('booking_cancellations', function (Blueprint $table) {
            $table->id();
            $table->unsignedInteger('booking_id');
            $table->string('duffel_cancellation_id', 100)->nullable()->index();
            $table->string('status', 24)->default('quoted')->index();

            $table->decimal('refund_amount', 12, 2)->nullable();
            $table->string('refund_currency', 3)->nullable();
            $table->string('refund_to', 40)->nullable();

            $table->timestamp('expires_at')->nullable()->index();
            $table->longText('quote_payload')->nullable();
            $table->longText('confirmation_payload')->nullable();
            $table->text('error_message')->nullable();

            $table->timestamp('requested_at')->nullable();
            $table->timestamp('confirmed_at')->nullable();
            $table->timestamps();

            $table->index(['booking_id', 'status']);
        });

        Schema::create('booking_refund_requests', function (Blueprint $table) {
            $table->id();
            $table->unsignedInteger('booking_id');
            $table->unsignedInteger('payment_id');
            $table->unsignedInteger('customer_id');

            $table->decimal('amount', 12, 2);
            $table->string('currency', 3)->default('VND');

            $table->string('status', 24)->default('pending_review')->index();
            $table->text('reason');

            $table->text('admin_note')->nullable();
            $table->string('refund_transaction_id', 100)->nullable();
            $table->unsignedInteger('processed_by')->nullable();

            $table->timestamp('requested_at')->nullable();
            $table->timestamp('processed_at')->nullable();
            $table->timestamp('refunded_at')->nullable();
            $table->timestamps();

            $table->index(['booking_id', 'status']);
            $table->index(['customer_id', 'created_at']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('booking_refund_requests');
        Schema::dropIfExists('booking_cancellations');
    }
};
