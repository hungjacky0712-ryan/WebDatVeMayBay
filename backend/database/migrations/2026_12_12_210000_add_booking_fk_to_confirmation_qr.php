<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    private const TABLE_QR = 'QRXacNhanDatVe';
    private const TABLE_BOOKING = 'DatVe';
    private const CONSTRAINT = 'FK_QRXacNhanDatVe_DatVe';

    public function up(): void
    {
        if (!Schema::hasTable(self::TABLE_QR) || !Schema::hasTable(self::TABLE_BOOKING)) {
            throw new RuntimeException(
                'Cannot add QR booking foreign key: QRXacNhanDatVe or DatVe table is missing.'
            );
        }

        if (
            !Schema::hasColumn(self::TABLE_QR, 'MaDatVe')
            || !Schema::hasColumn(self::TABLE_BOOKING, 'MaDatVe')
        ) {
            throw new RuntimeException(
                'Cannot add QR booking foreign key: MaDatVe column is missing.'
            );
        }

        $driver = DB::connection()->getDriverName();

        if (!in_array($driver, ['sqlsrv', 'pgsql'], true)) {
            throw new RuntimeException(
                "Unsupported database driver for QR booking foreign key: {$driver}"
            );
        }

        // Do not create a duplicate relationship if the database already has
        // a foreign key for QRXacNhanDatVe.MaDatVe -> DatVe.MaDatVe.
        if ($this->relationshipExists()) {
            return;
        }

        // Refuse to add the constraint if legacy data contains orphan QR rows.
        $hasOrphans = DB::table(self::TABLE_QR . ' as qr')
            ->leftJoin(self::TABLE_BOOKING . ' as booking', 'booking.MaDatVe', '=', 'qr.MaDatVe')
            ->whereNull('booking.MaDatVe')
            ->exists();

        if ($hasOrphans) {
            throw new RuntimeException(
                'Cannot add QR booking foreign key: orphan QR rows exist. No data was changed.'
            );
        }

        Schema::table(self::TABLE_QR, function (Blueprint $table): void {
            $table->foreign('MaDatVe', self::CONSTRAINT)
                ->references('MaDatVe')
                ->on(self::TABLE_BOOKING);
        });
    }

    public function down(): void
    {
        if (!Schema::hasTable(self::TABLE_QR)) {
            return;
        }

        // Remove only the constraint created by this migration.
        // Never drop the QR table or its existing records.
        if ($this->namedConstraintExists()) {
            Schema::table(self::TABLE_QR, function (Blueprint $table): void {
                $table->dropForeign(self::CONSTRAINT);
            });
        }
    }

    private function relationshipExists(): bool
    {
        $result = DB::selectOne(
            <<<'SQL'
                SELECT COUNT(*) AS total
                FROM INFORMATION_SCHEMA.KEY_COLUMN_USAGE AS qr_key
                INNER JOIN INFORMATION_SCHEMA.CONSTRAINT_COLUMN_USAGE AS booking_key
                    ON booking_key.CONSTRAINT_SCHEMA = qr_key.CONSTRAINT_SCHEMA
                    AND booking_key.CONSTRAINT_NAME = qr_key.CONSTRAINT_NAME
                WHERE qr_key.TABLE_NAME = ?
                    AND qr_key.COLUMN_NAME = ?
                    AND booking_key.TABLE_NAME = ?
                    AND booking_key.COLUMN_NAME = ?
            SQL,
            [self::TABLE_QR, 'MaDatVe', self::TABLE_BOOKING, 'MaDatVe']
        );

        return (int) ($result->total ?? 0) > 0;
    }

    private function namedConstraintExists(): bool
    {
        $result = DB::selectOne(
            <<<'SQL'
                SELECT COUNT(*) AS total
                FROM INFORMATION_SCHEMA.TABLE_CONSTRAINTS
                WHERE TABLE_NAME = ?
                    AND CONSTRAINT_NAME = ?
                    AND CONSTRAINT_TYPE = 'FOREIGN KEY'
            SQL,
            [self::TABLE_QR, self::CONSTRAINT]
        );

        return (int) ($result->total ?? 0) > 0;
    }
};
