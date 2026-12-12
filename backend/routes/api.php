<?php

use Illuminate\Support\Facades\Route;
use Illuminate\Support\Facades\DB;

use App\Http\Controllers\Api\Admin\DatVeController;
use App\Http\Controllers\Api\Admin\HanhKhachController;
use App\Http\Controllers\Api\Admin\CustomerManagementController;
use App\Http\Controllers\Api\Admin\PaymentManagementController;
use App\Http\Controllers\Api\Admin\SepayPaymentAdminController;
use App\Http\Controllers\Api\Admin\DuffelTicketIssuanceController;

use App\Http\Controllers\Api\Shared\AuthController;
use App\Http\Controllers\Api\Shared\SanBayController;
use App\Http\Controllers\Api\Shared\MayBayController;
use App\Http\Controllers\Api\Shared\DuffelFlightController;
use App\Http\Controllers\Api\Shared\SepayWebhookController;

use App\Http\Controllers\Api\User\ChuyenBayController;
use App\Http\Controllers\Api\User\UserProfileController;
use App\Http\Controllers\Api\User\UserBookingController;
use App\Http\Controllers\Api\User\UserBookingActionController;
use App\Http\Controllers\Api\User\SepayPaymentController;

use App\Http\Middleware\AdminOnly;


/*
|--------------------------------------------------------------------------
| 1. ĐĂNG NHẬP ADMIN
|--------------------------------------------------------------------------
*/

Route::post('/login', [AuthController::class, 'login'])
    ->middleware('throttle:5,1');


/*
|--------------------------------------------------------------------------
| 2. ĐĂNG KÝ VÀ ĐĂNG NHẬP KHÁCH HÀNG
|--------------------------------------------------------------------------
*/

Route::post('/register', [AuthController::class, 'register'])
    ->middleware('throttle:5,1');

Route::post('/customer/login', [AuthController::class, 'customerLogin'])
    ->middleware('throttle:5,1');


/*
|--------------------------------------------------------------------------
| 3. API CÔNG KHAI - SÂN BAY
|--------------------------------------------------------------------------
*/

Route::get('/sanbay', [SanBayController::class, 'index']);
Route::get('/sanbay/{sanbay}', [SanBayController::class, 'show']);


/*
|--------------------------------------------------------------------------
| 4. API CÔNG KHAI - MÁY BAY
|--------------------------------------------------------------------------
*/

Route::get('/maybay', [MayBayController::class, 'index']);
Route::get('/maybay/{id}', [MayBayController::class, 'show']);


/*
|--------------------------------------------------------------------------
| 5. API CÔNG KHAI - HÃNG HÀNG KHÔNG
|--------------------------------------------------------------------------
*/

Route::get('/hanghangkhong', function () {
    return response()->json([
        'success' => true,
        'data' => DB::table('HangHangKhong')
            ->orderBy('MaHang')
            ->get(),
    ]);
});


/*
|--------------------------------------------------------------------------
| 6. API CÔNG KHAI - CHUYẾN BAY DATABASE
|--------------------------------------------------------------------------
*/

Route::get('/chuyenbay', [ChuyenBayController::class, 'index']);
Route::get('/chuyenbay/{id}', [ChuyenBayController::class, 'show']);


/*
|--------------------------------------------------------------------------
| 7. API CÔNG KHAI - DUFFEL FLIGHT API
|--------------------------------------------------------------------------
*/

Route::post('/duffel/flights/search', [
    DuffelFlightController::class,
    'search',
]);


/*
|--------------------------------------------------------------------------
| 8. SEPAY WEBHOOK
|--------------------------------------------------------------------------
|
| Public route. Chữ ký HMAC được kiểm tra trong controller.
|
*/

Route::post('/sepay/webhook', [
    SepayWebhookController::class,
    'handle',
])->middleware('throttle:120,1');


/*
|--------------------------------------------------------------------------
| 9. API YÊU CẦU ĐĂNG NHẬP SANCTUM
|--------------------------------------------------------------------------
*/

Route::middleware('auth:sanctum')->group(function () {

    /*
    |--------------------------------------------------------------------------
    | ĐĂNG XUẤT
    |--------------------------------------------------------------------------
    */

    Route::post('/logout', [AuthController::class, 'logout']);


    /*
    |--------------------------------------------------------------------------
    | API KHÁCH HÀNG
    |--------------------------------------------------------------------------
    */

    Route::prefix('user')->group(function () {

        // Thanh toán SePay
        Route::post('/payments/sepay', [
            SepayPaymentController::class,
            'store',
        ]);

        Route::get('/payments/sepay/{id}', [
            SepayPaymentController::class,
            'show',
        ])->whereNumber('id');
        // Lịch sử đặt vé
        Route::get('/bookings', [
            UserBookingController::class,
            'bookings',
        ]);

        Route::post('/bookings', [
            UserBookingController::class,
            'store',
        ]);


        // Hủy đơn Duffel chưa thanh toán
        Route::post('/bookings/{bookingId}/cancel/quote', [
            UserBookingActionController::class,
            'quoteCancellation',
        ])->whereNumber('bookingId');

        Route::post('/bookings/{bookingId}/cancel', [
            UserBookingActionController::class,
            'confirmCancellation',
        ])->whereNumber('bookingId');


        // Yêu cầu hoàn tiền
        Route::post('/bookings/{bookingId}/refund-request', [
            UserBookingActionController::class,
            'createRefundRequest',
        ])->whereNumber('bookingId');


        // Tải vé điện tử PDF
        Route::get('/bookings/{bookingId}/ticket', [
            UserBookingActionController::class,
            'downloadTicket',
        ])->whereNumber('bookingId');


        // Vé điện tử của khách hàng
        Route::get('/tickets', [
            UserBookingController::class,
            'tickets',
        ]);


        // Hồ sơ khách hàng
        Route::get('/profile', [
            UserProfileController::class,
            'show',
        ]);

        Route::put('/profile', [
            UserProfileController::class,
            'update',
        ]);
    });


    /*
    |--------------------------------------------------------------------------
    | 10. API CHỈ DÀNH CHO QUẢN TRỊ VIÊN
    |--------------------------------------------------------------------------
    */

    Route::middleware(AdminOnly::class)->group(function () {


        /*
        |--------------------------------------------------------------------------
        | ĐỐI SOÁT THANH TOÁN SEPAY VÀ HOÀN TIỀN
        |--------------------------------------------------------------------------
        */

        Route::prefix('admin/sepay-payments')->group(function () {

            Route::get('/', [
                SepayPaymentAdminController::class,
                'index',
            ]);

            Route::get('/{id}', [
                SepayPaymentAdminController::class,
                'show',
            ])->whereNumber('id');

            Route::post('/{eventId}/confirm', [
                SepayPaymentAdminController::class,
                'confirm',
            ])->whereNumber('eventId');


            // Danh sách và chi tiết yêu cầu hoàn tiền
            Route::get('/refund-requests', [
                SepayPaymentAdminController::class,
                'refundIndex',
            ]);

            Route::get('/refund-requests/{id}', [
                SepayPaymentAdminController::class,
                'refundShow',
            ])->whereNumber('id');


            // Duyệt hoặc từ chối yêu cầu hoàn tiền
            Route::post('/refund-requests/{id}/approve', [
                SepayPaymentAdminController::class,
                'approveRefund',
            ])->whereNumber('id');

            Route::post('/refund-requests/{id}/reject', [
                SepayPaymentAdminController::class,
                'rejectRefund',
            ])->whereNumber('id');


            // Ghi nhận đã chuyển tiền hoàn thực tế
            Route::post('/refund-requests/{id}/refunded', [
                SepayPaymentAdminController::class,
                'markRefunded',
            ])->whereNumber('id');
        });


        /*
        |--------------------------------------------------------------------------
        | QUẢN LÝ KHÁCH HÀNG
        |--------------------------------------------------------------------------
        */

        Route::prefix('admin/customers')->group(function () {

            Route::get('/', [
                CustomerManagementController::class,
                'index',
            ]);

            Route::get('/{id}', [
                CustomerManagementController::class,
                'show',
            ]);

            Route::patch('/{id}/status', [
                CustomerManagementController::class,
                'updateStatus',
            ]);
        });


        /*
        |--------------------------------------------------------------------------
        | QUẢN LÝ THANH TOÁN
        |--------------------------------------------------------------------------
        */

        Route::prefix('admin/payments')->group(function () {

            Route::get('/', [
                PaymentManagementController::class,
                'index',
            ]);

            Route::get('/{id}', [
                PaymentManagementController::class,
                'show',
            ]);
        });


        /*
        |--------------------------------------------------------------------------
        | QUẢN LÝ SÂN BAY
        |--------------------------------------------------------------------------
        */

        Route::post('/sanbay', [
            SanBayController::class,
            'store',
        ]);

        Route::put('/sanbay/{sanbay}', [
            SanBayController::class,
            'update',
        ]);

        Route::patch('/sanbay/{sanbay}', [
            SanBayController::class,
            'update',
        ]);

        Route::delete('/sanbay/{sanbay}', [
            SanBayController::class,
            'destroy',
        ]);


        /*
        |--------------------------------------------------------------------------
        | QUẢN LÝ MÁY BAY
        |--------------------------------------------------------------------------
        */

        Route::post('/maybay', [
            MayBayController::class,
            'store',
        ]);

        Route::put('/maybay/{id}', [
            MayBayController::class,
            'update',
        ]);

        Route::patch('/maybay/{id}', [
            MayBayController::class,
            'update',
        ]);

        Route::delete('/maybay/{id}', [
            MayBayController::class,
            'destroy',
        ]);


        /*
        |--------------------------------------------------------------------------
        | QUẢN LÝ HÀNH KHÁCH
        |--------------------------------------------------------------------------
        */

        Route::get('/hanhkhach', [
            HanhKhachController::class,
            'index',
        ]);

        Route::get('/hanhkhach/{id}', [
            HanhKhachController::class,
            'show',
        ]);

        Route::post('/hanhkhach', [
            HanhKhachController::class,
            'store',
        ]);

        Route::put('/hanhkhach/{id}', [
            HanhKhachController::class,
            'update',
        ]);

        Route::delete('/hanhkhach/{id}', [
            HanhKhachController::class,
            'destroy',
        ]);


        /*
        |--------------------------------------------------------------------------
        | QUẢN LÝ ĐẶT VÉ VÀ PHÁT HÀNH VÉ DUFFEL
        |--------------------------------------------------------------------------
        */

        Route::get('/admin/dashboard-stats', [
            DatVeController::class,
            'statistics',
        ]);

        Route::get('/datve', [
            DatVeController::class,
            'index',
        ]);

        Route::get('/datve/{id}', [
            DatVeController::class,
            'show',
        ])->whereNumber('id');
        Route::post('/datve/{id}/cancel-unpaid', [
    DatVeController::class,
    'cancelUnpaid',
])->whereNumber('id');

        Route::post('/datve/{id}/issue-tickets', [
            DuffelTicketIssuanceController::class,
            'issue',
        ])->whereNumber('id');

        Route::post('/datve/{id}/issue-qr', [
            DatVeController::class,
            'issueBookingQr',
        ])->whereNumber('id');


        /*
        |--------------------------------------------------------------------------
        | KIỂM TRA DATABASE
        |--------------------------------------------------------------------------
        */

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


        /*
        |--------------------------------------------------------------------------
        | DANH SÁCH BẢNG DATABASE
        |--------------------------------------------------------------------------
        */

        Route::get('/tables', function () {

            $tables = DB::select("
                SELECT TABLE_NAME
                FROM INFORMATION_SCHEMA.TABLES
                WHERE TABLE_TYPE = 'BASE TABLE'
                ORDER BY TABLE_NAME
            ");

            return response()->json([
                'success' => true,
                'data' => $tables,
            ]);
        });
    });
});
