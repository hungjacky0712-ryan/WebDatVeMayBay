<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        if (!Schema::hasTable('QRXacNhanDatVe')) {
            Schema::create('QRXacNhanDatVe', function (Blueprint $table) {
                $table->increments('MaQR');
                $table->integer('MaDatVe')->unique();
                $table->string('MaXacNhan', 64)->unique();
                $table->longText('DuLieuQR');
                $table->integer('MaNguoiDungAdmin')->nullable();
                $table->timestamp('NgayPhatHanh')->useCurrent();
            });

            return;
        }

        // Bảng đã tồn tại trên các database được kiểm tra trước đó.
        // Không tự ý đổi kiểu/xóa dữ liệu; dừng migration nếu cấu trúc không khớp.
        $requiredColumns = [
            'MaQR',
            'MaDatVe',
            'MaXacNhan',
            'DuLieuQR',
            'MaNguoiDungAdmin',
            'NgayPhatHanh',
        ];

        $missing = array_values(array_filter(
            $requiredColumns,
            fn (string $column) => !Schema::hasColumn('QRXacNhanDatVe', $column)
        ));

        if ($missing) {
            throw new RuntimeException(
                'QRXacNhanDatVe đã tồn tại nhưng thiếu cột bắt buộc: ' . implode(', ', $missing)
            );
        }
    }

    public function down(): void
    {
        // Cố ý không drop bảng: bảng QR có thể đã chứa dữ liệu thật trước migration này.
    }
};
