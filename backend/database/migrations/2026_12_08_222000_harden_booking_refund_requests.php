<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        $driver = DB::getDriverName();

        if (!in_array($driver, ['pgsql', 'sqlsrv'], true)) {
            throw new RuntimeException(
                "Migration này chỉ hỗ trợ PostgreSQL và SQL Server; driver hiện tại: {$driver}."
            );
        }

        $this->assertExistingDataIsCompatible();

        Schema::table('booking_refund_requests', function (Blueprint $table) {
            $table->unsignedInteger('refunded_by')->nullable();

            // Các FK dùng NO ACTION mặc định khi xóa để bảo toàn lịch sử hoàn tiền.
            $table->foreign('booking_id', 'fk_brr_booking')
                ->references('MaDatVe')
                ->on('DatVe');

            $table->foreign('payment_id', 'fk_brr_payment')
                ->references('MaThanhToan')
                ->on('ThanhToan');

            $table->foreign('customer_id', 'fk_brr_customer')
                ->references('MaNguoiDung')
                ->on('NguoiDung');

            $table->foreign('processed_by', 'fk_brr_processed_by')
                ->references('MaNguoiDung')
                ->on('NguoiDung');

            $table->foreign('refunded_by', 'fk_brr_refunded_by')
                ->references('MaNguoiDung')
                ->on('NguoiDung');
        });

        if ($driver === 'pgsql') {
            DB::statement(
                'ALTER TABLE "booking_refund_requests"
                 ADD CONSTRAINT "ck_brr_status"
                 CHECK ("status" IN (\'pending_review\', \'approved\', \'rejected\', \'refunded\'))'
            );

            // Partial unique index: cho phép nhiều NULL, không cho trùng mã thật.
            DB::statement(
                'CREATE UNIQUE INDEX "ux_brr_refund_txn_id"
                 ON "booking_refund_requests" ("refund_transaction_id")
                 WHERE "refund_transaction_id" IS NOT NULL'
            );
        } else { // sqlsrv
            DB::statement(
                "ALTER TABLE [booking_refund_requests]
                 ADD CONSTRAINT [ck_brr_status]
                 CHECK ([status] IN ('pending_review', 'approved', 'rejected', 'refunded'))"
            );

            // SQL Server filtered unique index có hành vi tương đương partial index.
            DB::statement(
                'CREATE UNIQUE INDEX [ux_brr_refund_txn_id]
                 ON [booking_refund_requests] ([refund_transaction_id])
                 WHERE [refund_transaction_id] IS NOT NULL'
            );
        }
    }

    public function down(): void
    {
        $driver = DB::getDriverName();

        if ($driver === 'pgsql') {
            DB::statement('DROP INDEX IF EXISTS "ux_brr_refund_txn_id"');
            DB::statement(
                'ALTER TABLE "booking_refund_requests" DROP CONSTRAINT IF EXISTS "ck_brr_status"'
            );
        } elseif ($driver === 'sqlsrv') {
            DB::statement(
                'DROP INDEX [ux_brr_refund_txn_id] ON [booking_refund_requests]'
            );
            DB::statement(
                'ALTER TABLE [booking_refund_requests] DROP CONSTRAINT [ck_brr_status]'
            );
        } else {
            throw new RuntimeException(
                "Không hỗ trợ rollback migration với driver: {$driver}."
            );
        }

        Schema::table('booking_refund_requests', function (Blueprint $table) {
            $table->dropForeign('fk_brr_booking');
            $table->dropForeign('fk_brr_payment');
            $table->dropForeign('fk_brr_customer');
            $table->dropForeign('fk_brr_processed_by');
            $table->dropForeign('fk_brr_refunded_by');
            $table->dropColumn('refunded_by');
        });
    }

    private function assertExistingDataIsCompatible(): void
    {
        $orphans = [
            'booking_id' => DB::table('booking_refund_requests as rr')
                ->leftJoin('DatVe as dv', 'dv.MaDatVe', '=', 'rr.booking_id')
                ->whereNull('dv.MaDatVe')
                ->exists(),
            'payment_id' => DB::table('booking_refund_requests as rr')
                ->leftJoin('ThanhToan as tt', 'tt.MaThanhToan', '=', 'rr.payment_id')
                ->whereNull('tt.MaThanhToan')
                ->exists(),
            'customer_id' => DB::table('booking_refund_requests as rr')
                ->leftJoin('NguoiDung as nd', 'nd.MaNguoiDung', '=', 'rr.customer_id')
                ->whereNull('nd.MaNguoiDung')
                ->exists(),
            'processed_by' => DB::table('booking_refund_requests as rr')
                ->leftJoin('NguoiDung as nd', 'nd.MaNguoiDung', '=', 'rr.processed_by')
                ->whereNotNull('rr.processed_by')
                ->whereNull('nd.MaNguoiDung')
                ->exists(),
        ];

        $invalidRelation = array_search(true, $orphans, true);
        if ($invalidRelation !== false) {
            throw new RuntimeException(
                "Không thể thêm khóa ngoại booking_refund_requests: phát hiện dữ liệu mồ côi ở {$invalidRelation}."
            );
        }

        $invalidStatus = DB::table('booking_refund_requests')
            ->whereNotIn('status', ['pending_review', 'approved', 'rejected', 'refunded'])
            ->exists();

        if ($invalidStatus) {
            throw new RuntimeException(
                'Không thể thêm CHECK status: booking_refund_requests đang có trạng thái không hợp lệ.'
            );
        }

        $blankTransactionId = DB::table('booking_refund_requests')
            ->whereNotNull('refund_transaction_id')
            ->whereRaw("LTRIM(RTRIM(refund_transaction_id)) = ''")
            ->exists();

        if ($blankTransactionId) {
            throw new RuntimeException(
                'Không thể tạo unique index: đang có refund_transaction_id rỗng hoặc chỉ chứa khoảng trắng.'
            );
        }

        $duplicateTransactionId = DB::table('booking_refund_requests')
            ->select('refund_transaction_id')
            ->whereNotNull('refund_transaction_id')
            ->groupBy('refund_transaction_id')
            ->havingRaw('COUNT(*) > 1')
            ->exists();

        if ($duplicateTransactionId) {
            throw new RuntimeException(
                'Không thể tạo unique index: refund_transaction_id đang có giá trị trùng.'
            );
        }
    }
};
