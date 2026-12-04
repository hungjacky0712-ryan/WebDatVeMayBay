<?php

use Illuminate\Support\Facades\Route;
use Illuminate\Support\Facades\DB;
use App\Http\Controllers\Api\DatVeController;
use App\Http\Controllers\Api\AuthController;
use App\Http\Controllers\Api\SanBayController;
use App\Http\Controllers\Api\MayBayController;
use App\Http\Controllers\Api\ChuyenBayController;
use App\Http\Controllers\Api\HanhKhachController;
use App\Http\Controllers\Api\DuffelFlightController;

use App\Http\Middleware\AdminOnly;


// =====================================================
// 1. DANG NHAP ADMIN
// =====================================================

Route::post('/login', [AuthController::class, 'login'])
    ->middleware('throttle:5,1');


// =====================================================
// 2. DANG KY VA DANG NHAP KHACH HANG
// =====================================================

Route::post('/register', [AuthController::class, 'register'])
    ->middleware('throttle:5,1');

Route::post('/customer/login', [AuthController::class, 'customerLogin'])
    ->middleware('throttle:5,1');


// =====================================================
// 3. API CONG KHAI - SAN BAY
// =====================================================

Route::get('/sanbay', [SanBayController::class, 'index']);

Route::get('/sanbay/{sanbay}', [SanBayController::class, 'show']);


// =====================================================
// 4. API CONG KHAI - MAY BAY
// =====================================================

Route::get('/maybay', [MayBayController::class, 'index']);

Route::get('/maybay/{id}', [MayBayController::class, 'show']);


// =====================================================
// 5. API CONG KHAI - HANG HANG KHONG
// =====================================================

Route::get('/hanghangkhong', function () {

    return response()->json([
        'success' => true,
        'data' => DB::table('HangHangKhong')
            ->orderBy('MaHang')
            ->get()
    ]);

});


// =====================================================
// 6. API CONG KHAI - CHUYEN BAY DATABASE
// =====================================================

Route::get('/chuyenbay', [ChuyenBayController::class, 'index']);

Route::get('/chuyenbay/{id}', [ChuyenBayController::class, 'show']);


// =====================================================
// 7. API CONG KHAI - DUFFEL FLIGHT API
// =====================================================

Route::post('/duffel/flights/search', [
    DuffelFlightController::class,
    'search'
]);


// =====================================================
// 8. CAC API YEU CAU DANG NHAP SANCTUM
// =====================================================

Route::middleware('auth:sanctum')->group(function () {

    // -------------------------------------------------
    // DANG XUAT
    // -------------------------------------------------

    Route::post('/logout', [AuthController::class, 'logout']);


    // =================================================
    // 9. CAC API CHI DANH CHO QUAN TRI VIEN
    // =================================================

    Route::middleware(AdminOnly::class)->group(function () {


        // ---------------------------------------------
        // CRUD SAN BAY
        // ---------------------------------------------

        Route::post('/sanbay', [SanBayController::class, 'store']);

        Route::put('/sanbay/{sanbay}', [SanBayController::class, 'update']);

        Route::patch('/sanbay/{sanbay}', [SanBayController::class, 'update']);

        Route::delete('/sanbay/{sanbay}', [SanBayController::class, 'destroy']);


        // ---------------------------------------------
        // CRUD MAY BAY
        // ---------------------------------------------

        Route::post('/maybay', [MayBayController::class, 'store']);

        Route::put('/maybay/{id}', [MayBayController::class, 'update']);

        Route::patch('/maybay/{id}', [MayBayController::class, 'update']);

        Route::delete('/maybay/{id}', [MayBayController::class, 'destroy']);


        // ---------------------------------------------
        // CRUD CHUYEN BAY
        // ---------------------------------------------

        Route::post('/chuyenbay', [ChuyenBayController::class, 'store']);

        Route::put('/chuyenbay/{id}', [ChuyenBayController::class, 'update']);

        Route::patch('/chuyenbay/{id}', [ChuyenBayController::class, 'update']);

        Route::delete('/chuyenbay/{id}', [ChuyenBayController::class, 'destroy']);


        // ---------------------------------------------
        // QUAN LY HANH KHACH
        // ---------------------------------------------

        Route::get('/hanhkhach', [HanhKhachController::class, 'index']);

        Route::get('/hanhkhach/{id}', [HanhKhachController::class, 'show']);

        Route::post('/hanhkhach', [HanhKhachController::class, 'store']);

        Route::put('/hanhkhach/{id}', [HanhKhachController::class, 'update']);

        Route::delete('/hanhkhach/{id}', [HanhKhachController::class, 'destroy']);


        // ---------------------------------------------
        // KIEM TRA DATABASE
        // ---------------------------------------------

        Route::get('/test-db', function () {

            $database = DB::connection()->getDatabaseName();

            $tables = DB::select("
                SELECT TABLE_NAME
                FROM INFORMATION_SCHEMA.TABLES
                WHERE TABLE_TYPE = 'BASE TABLE'
            ");

            return response()->json([
                'success' => true,
                'database' => $database,
                'total_tables' => count($tables),
            ]);

        });
        // ---------------------------------------------
// QUAN LY DAT VE
// ---------------------------------------------

Route::get('/datve', [DatVeController::class, 'index']);

Route::get('/datve/{id}', [DatVeController::class, 'show']);


        // ---------------------------------------------
        // DANH SACH BANG DATABASE
        // ---------------------------------------------

        Route::get('/tables', function () {

            $tables = DB::select("
                SELECT TABLE_NAME
                FROM INFORMATION_SCHEMA.TABLES
                WHERE TABLE_TYPE = 'BASE TABLE'
                ORDER BY TABLE_NAME
            ");

            return response()->json($tables);

        });

    });

});
