<?php

namespace App\Http\Controllers\Api\User;

use App\Http\Controllers\Controller;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

class UserBookingController extends Controller
{
    /**
     * Lịch sử đặt vé của khách hàng đang đăng nhập.
     */
    public function bookings(Request $request)
    {
        $user = $request->user();

        if (!$user || $user->VaiTro !== 'KhachHang') {
            return response()->json([
                'success' => false,
                'message' => 'Bạn không có quyền truy cập chức năng này.',
            ], 403);
        }

        $bookings = DB::table('DatVe as dv')
            ->where('dv.MaNguoiDung', $user->MaNguoiDung)
            ->select([
                'dv.MaDatVe',
                'dv.MaDatCho',
                'dv.MaNguoiDung',
                'dv.NgayDat',
                'dv.EmailLienHe',
                'dv.SDTLienHe',
                'dv.TrangThai',
                'dv.TongTien',
                'dv.TienTe',
                'dv.NguonDatVe',
                'dv.MaOfferDuffel',
                'dv.MaOrderDuffel',
            ])
            ->orderByDesc('dv.NgayDat')
            ->orderByDesc('dv.MaDatVe')
            ->get();

        return response()->json([
            'success' => true,
            'message' => 'Lấy lịch sử đặt vé thành công.',
            'total' => $bookings->count(),
            'data' => $bookings,
        ]);
    }

    /**
     * Vé điện tử thuộc các đơn đặt vé của khách hàng đang đăng nhập.
     */
    public function tickets(Request $request)
    {
        $user = $request->user();

        if (!$user || $user->VaiTro !== 'KhachHang') {
            return response()->json([
                'success' => false,
                'message' => 'Bạn không có quyền truy cập chức năng này.',
            ], 403);
        }

        $tickets = DB::table('VeDienTu as vdt')
            ->join(
                'ChiTietDatVe as ct',
                'vdt.MaChiTiet',
                '=',
                'ct.MaChiTiet'
            )
            ->join(
                'DatVe as dv',
                'ct.MaDatVe',
                '=',
                'dv.MaDatVe'
            )
            ->leftJoin(
                'HanhKhach as hk',
                'ct.MaHanhKhach',
                '=',
                'hk.MaHanhKhach'
            )
            ->where('dv.MaNguoiDung', $user->MaNguoiDung)
            ->select([
                'vdt.MaVe',
                'vdt.MaChiTiet',
                'vdt.SoVe',
                'vdt.MaQR',
                'vdt.NgayPhatHanh',
                'vdt.TrangThai',
                'dv.MaDatCho',
                'hk.HoTen',
            ])
            ->orderByDesc('vdt.NgayPhatHanh')
            ->orderByDesc('vdt.MaVe')
            ->get();

        return response()->json([
            'success' => true,
            'message' => 'Lấy danh sách vé điện tử thành công.',
            'total' => $tickets->count(),
            'data' => $tickets,
        ]);
    }
}