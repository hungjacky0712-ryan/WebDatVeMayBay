<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        $driver = DB::connection()->getDriverName();

        /*
        |--------------------------------------------------------------------------
        | PostgreSQL - Render
        |--------------------------------------------------------------------------
        */
        if ($driver === 'pgsql') {
            $columns = [
                'NguonDatVe' => '"NguonDatVe" VARCHAR(20) NOT NULL DEFAULT \'NoiBo\'',
                'MaOfferDuffel' => '"MaOfferDuffel" VARCHAR(255) NULL',
                'MaOrderDuffel' => '"MaOrderDuffel" VARCHAR(255) NULL',
                'TienTe' => '"TienTe" VARCHAR(3) NULL',
                'DuLieuHanhTrinh' => '"DuLieuHanhTrinh" TEXT NULL',
            ];

            foreach ($columns as $name => $definition) {
                if (!Schema::hasColumn('DatVe', $name)) {
                    DB::statement(
                        'ALTER TABLE "DatVe" ADD COLUMN ' . $definition
                    );
                }
            }

            // Cho phép chi tiết vé Duffel không cần ID nội bộ.
            DB::statement(
                'ALTER TABLE "ChiTietDatVe"
                 ALTER COLUMN "MaChuyenBay" DROP NOT NULL'
            );

            DB::statement(
                'ALTER TABLE "ChiTietDatVe"
                 ALTER COLUMN "MaGiaVe" DROP NOT NULL'
            );

            return;
        }

        /*
        |--------------------------------------------------------------------------
        | SQL Server - Local
        |--------------------------------------------------------------------------
        */
        if ($driver === 'sqlsrv') {
            if (!Schema::hasColumn('DatVe', 'NguonDatVe')) {
                DB::statement("
                    ALTER TABLE [dbo].[DatVe]
                    ADD [NguonDatVe] NVARCHAR(20)
                    NOT NULL
                    CONSTRAINT [DF_DatVe_NguonDatVe]
                    DEFAULT (N'NoiBo') WITH VALUES
                ");
            }

            if (!Schema::hasColumn('DatVe', 'MaOfferDuffel')) {
                DB::statement("
                    ALTER TABLE [dbo].[DatVe]
                    ADD [MaOfferDuffel] NVARCHAR(255) NULL
                ");
            }

            if (!Schema::hasColumn('DatVe', 'MaOrderDuffel')) {
                DB::statement("
                    ALTER TABLE [dbo].[DatVe]
                    ADD [MaOrderDuffel] NVARCHAR(255) NULL
                ");
            }

            if (!Schema::hasColumn('DatVe', 'TienTe')) {
                DB::statement("
                    ALTER TABLE [dbo].[DatVe]
                    ADD [TienTe] VARCHAR(3) NULL
                ");
            }

            if (!Schema::hasColumn('DatVe', 'DuLieuHanhTrinh')) {
                DB::statement("
                    ALTER TABLE [dbo].[DatVe]
                    ADD [DuLieuHanhTrinh] NVARCHAR(MAX) NULL
                ");
            }

            $this->changeFlightForeignKeys(true);

            return;
        }

        throw new RuntimeException(
            "Database driver không được hỗ trợ: {$driver}"
        );
    }

    public function down(): void
    {
        $driver = DB::connection()->getDriverName();

        /*
        |--------------------------------------------------------------------------
        | PostgreSQL - Rollback
        |--------------------------------------------------------------------------
        */
        if ($driver === 'pgsql') {
            $hasNull = DB::table('ChiTietDatVe')
                ->whereNull('MaChuyenBay')
                ->orWhereNull('MaGiaVe')
                ->exists();

            if ($hasNull) {
                throw new RuntimeException(
                    'Không thể rollback: ChiTietDatVe đang có dữ liệu NULL.'
                );
            }

            DB::statement(
                'ALTER TABLE "ChiTietDatVe"
                 ALTER COLUMN "MaChuyenBay" SET NOT NULL'
            );

            DB::statement(
                'ALTER TABLE "ChiTietDatVe"
                 ALTER COLUMN "MaGiaVe" SET NOT NULL'
            );

            foreach ([
                'NguonDatVe',
                'MaOfferDuffel',
                'MaOrderDuffel',
                'TienTe',
                'DuLieuHanhTrinh',
            ] as $column) {
                if (Schema::hasColumn('DatVe', $column)) {
                    DB::statement(
                        'ALTER TABLE "DatVe" DROP COLUMN "'
                        . $column . '"'
                    );
                }
            }

            return;
        }

        /*
        |--------------------------------------------------------------------------
        | SQL Server - Rollback
        |--------------------------------------------------------------------------
        */
        if ($driver === 'sqlsrv') {
            $hasNullFlight = DB::table('ChiTietDatVe')
                ->whereNull('MaChuyenBay')
                ->exists();

            $hasNullFare = DB::table('ChiTietDatVe')
                ->whereNull('MaGiaVe')
                ->exists();

            if ($hasNullFlight || $hasNullFare) {
                throw new RuntimeException(
                    'Không thể rollback: ChiTietDatVe đang có dữ liệu NULL. '
                    . 'Hãy xử lý các đơn Duffel trước.'
                );
            }

            $this->changeFlightForeignKeys(false);

            $default = DB::selectOne("
                SELECT dc.name AS constraint_name
                FROM sys.default_constraints dc
                INNER JOIN sys.columns c
                    ON c.object_id = dc.parent_object_id
                    AND c.column_id = dc.parent_column_id
                WHERE dc.parent_object_id = OBJECT_ID(N'dbo.DatVe')
                  AND c.name = 'NguonDatVe'
            ");

            if ($default) {
                DB::statement(
                    'ALTER TABLE [dbo].[DatVe] DROP CONSTRAINT ['
                    . str_replace(']', ']]', $default->constraint_name)
                    . ']'
                );
            }

            foreach ([
                'NguonDatVe',
                'MaOfferDuffel',
                'MaOrderDuffel',
                'TienTe',
                'DuLieuHanhTrinh',
            ] as $column) {
                if (Schema::hasColumn('DatVe', $column)) {
                    DB::statement(
                        'ALTER TABLE [dbo].[DatVe] DROP COLUMN ['
                        . $column . ']'
                    );
                }
            }

            return;
        }

        throw new RuntimeException(
            "Database driver không được hỗ trợ: {$driver}"
        );
    }

    /**
     * Thay đổi nullability và bảo toàn các khóa ngoại trên SQL Server.
     */
    private function changeFlightForeignKeys(bool $nullable): void
    {
        $columns = ['MaChuyenBay', 'MaGiaVe'];

        $foreignKeys = DB::select("
            SELECT
                fk.name AS constraint_name,
                pc.name AS parent_column,
                rs.name AS referenced_schema,
                rt.name AS referenced_table,
                rc.name AS referenced_column,
                fk.delete_referential_action_desc AS delete_action,
                fk.update_referential_action_desc AS update_action
            FROM sys.foreign_keys fk
            INNER JOIN sys.foreign_key_columns fkc
                ON fk.object_id = fkc.constraint_object_id
            INNER JOIN sys.tables pt
                ON pt.object_id = fk.parent_object_id
            INNER JOIN sys.schemas ps
                ON ps.schema_id = pt.schema_id
            INNER JOIN sys.columns pc
                ON pc.object_id = pt.object_id
                AND pc.column_id = fkc.parent_column_id
            INNER JOIN sys.tables rt
                ON rt.object_id = fk.referenced_object_id
            INNER JOIN sys.schemas rs
                ON rs.schema_id = rt.schema_id
            INNER JOIN sys.columns rc
                ON rc.object_id = rt.object_id
                AND rc.column_id = fkc.referenced_column_id
            WHERE ps.name = 'dbo'
              AND pt.name = 'ChiTietDatVe'
              AND pc.name IN ('MaChuyenBay', 'MaGiaVe')
        ");

        foreach ($foreignKeys as $fk) {
            DB::statement(
                'ALTER TABLE [dbo].[ChiTietDatVe] DROP CONSTRAINT ['
                . str_replace(']', ']]', $fk->constraint_name) . ']'
            );
        }

        $nullText = $nullable ? 'NULL' : 'NOT NULL';

        foreach ($columns as $column) {
            DB::statement(
                "ALTER TABLE [dbo].[ChiTietDatVe] "
                . "ALTER COLUMN [{$column}] INT {$nullText}"
            );
        }

        foreach ($foreignKeys as $fk) {
            $constraint = str_replace(']', ']]', $fk->constraint_name);
            $parentColumn = str_replace(']', ']]', $fk->parent_column);
            $refSchema = str_replace(']', ']]', $fk->referenced_schema);
            $refTable = str_replace(']', ']]', $fk->referenced_table);
            $refColumn = str_replace(']', ']]', $fk->referenced_column);

            $sql = "
                ALTER TABLE [dbo].[ChiTietDatVe]
                WITH CHECK ADD CONSTRAINT [{$constraint}]
                FOREIGN KEY ([{$parentColumn}])
                REFERENCES [{$refSchema}].[{$refTable}]
                ([{$refColumn}])
            ";

            foreach (['delete_action', 'update_action'] as $action) {
                $value = $fk->{$action};

                if ($value !== 'NO_ACTION') {
                    $value = str_replace('_', ' ', $value);

                    $sql .= " ON " . (
                        $action === 'delete_action'
                            ? 'DELETE'
                            : 'UPDATE'
                    ) . " {$value}";
                }
            }

            DB::statement($sql);

            DB::statement(
                "ALTER TABLE [dbo].[ChiTietDatVe] "
                . "CHECK CONSTRAINT [{$constraint}]"
            );
        }
    }
};
