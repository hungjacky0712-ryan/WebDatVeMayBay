<?php

use Illuminate\Database\Migrations\Migration;

return new class extends Migration
{
    public function up(): void
    {
        // Đã được xử lý chung trong migration add_duffel_fields_to_booking_tables.
    }

    public function down(): void
    {
        // Không xử lý rollback tại migration này.
    }
};
