<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('sepay_payment_requests', function (Blueprint $table) {
            $table->id();
            $table->unsignedInteger('booking_id');
            $table->unsignedInteger('payment_id')->nullable()->index();
            $table->string('payment_code', 20)->unique();
            $table->decimal('expected_amount', 12, 2);
            $table->string('bank_code', 30);
            $table->string('account_number', 40);
            $table->string('account_holder', 150)->nullable();
            $table->text('qr_url');
            $table->string('status', 20)->default('pending')->index();
            $table->timestamp('expires_at')->index();
            $table->unsignedInteger('confirmed_by')->nullable();
            $table->timestamp('confirmed_at')->nullable();
            $table->text('admin_note')->nullable();
            $table->timestamps();
            $table->index(['booking_id', 'status']);
        });

        Schema::create('sepay_webhook_events', function (Blueprint $table) {
            $table->id();
            $table->string('sepay_transaction_id', 64)->unique();
            $table->unsignedBigInteger('payment_request_id')->nullable()->index();
            $table->string('payment_code', 20)->nullable()->index();
            $table->string('gateway', 100)->nullable();
            $table->string('account_number', 50)->nullable();
            $table->string('transaction_date', 30)->nullable();
            $table->string('content', 255)->nullable();
            $table->string('transfer_type', 10)->nullable();
            $table->decimal('transfer_amount', 12, 2)->default(0);
            $table->string('reference_code', 100)->nullable();
            $table->string('match_status', 30)->default('unmatched')->index();
            $table->longText('raw_payload');
            $table->timestamps();
            $table->index(['payment_request_id', 'match_status']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('sepay_webhook_events');
        Schema::dropIfExists('sepay_payment_requests');
    }
};
