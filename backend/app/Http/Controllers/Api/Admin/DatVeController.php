<?php

namespace App\Http\Controllers\Api\Admin;

use App\Http\Controllers\Controller;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

class DatVeController extends Controller
{
    /**
     * Danh sách đặt vé dành cho Admin.
     */
    public function index(Request $request)
    {
        $search = trim((string) $request->query('search', ''));

        $query = DB::table('DatVe as dv')
            ->join(
                'NguoiDung as nd',
                'dv.MaNguoiDung',
                '=',
                'nd.MaNguoiDung'
            )
            ->select([
                'dv.MaDatVe',
                'dv.MaDatCho',
                'dv.MaNguoiDung',
                'dv.NgayDat',
                'dv.EmailLienHe',
                'dv.SDTLienHe',
                'dv.TrangThai',
                'dv.TongTien',
                'nd.HoTen as TenKhachHang',
                'nd.Email as EmailTaiKhoan',
                'nd.SoDienThoai as SDTTaiKhoan',
            ])
            ->selectSub(
                DB::table('ChiTietDatVe as ct')
                    ->selectRaw('COUNT(*)')
                    ->whereColumn('ct.MaDatVe', 'dv.MaDatVe'),
                'SoLuongChiTiet'
            )
            ->orderByDesc('dv.NgayDat');

        if ($search !== '') {
            $query->where(function ($q) use ($search) {
                $q->where('dv.MaDatCho', 'like', "%{$search}%")
                    ->orWhere('dv.EmailLienHe', 'like', "%{$search}%")
                    ->orWhere('dv.SDTLienHe', 'like', "%{$search}%")
                    ->orWhere('nd.HoTen', 'like', "%{$search}%")
                    ->orWhere('nd.Email', 'like', "%{$search}%");
            });
        }

        $bookings = $query->paginate(10);

        return response()->json([
            'success' => true,
            'data' => $bookings->items(),
            'pagination' => [
                'current_page' => $bookings->currentPage(),
                'last_page' => $bookings->lastPage(),
                'per_page' => $bookings->perPage(),
                'total' => $bookings->total(),
            ],
        ]);
    }

    /**
     * Chi tiết một đơn đặt vé.
     */
    public function show($id)
    {
        $booking = DB::table('DatVe as dv')
            ->join(
                'NguoiDung as nd',
                'dv.MaNguoiDung',
                '=',
                'nd.MaNguoiDung'
            )
            ->where('dv.MaDatVe', $id)
            ->select([
                'dv.MaDatVe',
                'dv.MaDatCho',
                'dv.MaNguoiDung',
                'dv.NgayDat',
                'dv.EmailLienHe',
                'dv.SDTLienHe',
                'dv.TrangThai',
                'dv.TongTien',
                'nd.HoTen as TenKhachHang',
                'nd.Email as EmailTaiKhoan',
                'nd.SoDienThoai as SDTTaiKhoan',
            ])
            ->first();

        if (!$booking) {
            return response()->json([
                'success' => false,
                'message' => 'Không tìm thấy đơn đặt vé.',
            ], 404);
        }

        $details = DB::table('ChiTietDatVe as ct')
            ->leftJoin(
                'HanhKhach as hk',
                'ct.MaHanhKhach',
                '=',
                'hk.MaHanhKhach'
            )
            ->leftJoin(
                'ChuyenBay as cb',
                'ct.MaChuyenBay',
                '=',
                'cb.MaChuyenBay'
            )
            ->leftJoin(
                'VeDienTu as vdt',
                'ct.MaChiTiet',
                '=',
                'vdt.MaChiTiet'
            )
            ->where('ct.MaDatVe', $id)
            ->select([
                'ct.MaChiTiet',
                'ct.MaHanhKhach',
                'ct.MaChuyenBay',
                'ct.MaGiaVe',
                'ct.SoGhe',
                'ct.GiaVe',

                'hk.HoTen as TenHanhKhach',
                'hk.CCCD',
                'hk.NgaySinh',
                'hk.GioiTinh',
                'hk.QuocTich',

                'cb.SoHieuChuyenBay',
                'cb.GioKhoiHanh',
                'cb.GioDen',
                'cb.TrangThai as TrangThaiChuyenBay',

                'vdt.MaVe',
                'vdt.SoVe',
                'vdt.MaQR',
                'vdt.NgayPhatHanh',
                'vdt.TrangThai as TrangThaiVe',
            ])
            ->get();

        $payments = DB::table('ThanhToan')
            ->where('MaDatVe', $id)
            ->select([
                'MaThanhToan',
                'MaDatVe',
                'PhuongThuc',
                'SoTien',
                'TrangThai',
                'MaGiaoDich',
                'NgayThanhToan',
            ])
            ->orderByDesc('NgayThanhToan')
            ->get();

        return response()->json([
            'success' => true,
            'data' => [
                'booking' => $booking,
                'details' => $details,
                'payments' => $payments,
            ],
        ]);
    }
}