<?php

namespace App\Http\Controllers\Api\Admin;

use App\Http\Controllers\Controller;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

class PaymentManagementController extends Controller
{
    /**
     * Danh sách thanh toán.
     */
    public function index(Request $request)
    {
        $query = DB::table('ThanhToan as tt')
            ->leftJoin('DatVe as dv', 'tt.MaDatVe', '=', 'dv.MaDatVe')
            ->leftJoin('NguoiDung as nd', 'dv.MaNguoiDung', '=', 'nd.MaNguoiDung')
            ->select(
                'tt.MaThanhToan',
                'tt.MaDatVe',
                'tt.PhuongThuc',
                'tt.SoTien',
                'tt.TrangThai',
                'tt.MaGiaoDich',
                'tt.NgayThanhToan',
                'dv.MaDatCho',
                'dv.EmailLienHe',
                'dv.SDTLienHe',
                'nd.HoTen',
                'nd.Email'
            );

        if ($request->filled('search')) {
            $keyword = trim($request->search);

            $query->where(function ($q) use ($keyword) {
                $q->where('tt.MaGiaoDich', 'like', "%{$keyword}%")
                    ->orWhere('tt.MaThanhToan', 'like', "%{$keyword}%")
                    ->orWhere('dv.MaDatCho', 'like', "%{$keyword}%")
                    ->orWhere('nd.HoTen', 'like', "%{$keyword}%")
                    ->orWhere('nd.Email', 'like', "%{$keyword}%")
                    ->orWhere('dv.EmailLienHe', 'like', "%{$keyword}%");
            });
        }

        if ($request->filled('trangThai')) {
            $query->where('tt.TrangThai', $request->trangThai);
        }

        if ($request->filled('phuongThuc')) {
            $query->where('tt.PhuongThuc', $request->phuongThuc);
        }

        $payments = $query
            ->orderByDesc('tt.NgayThanhToan')
            ->orderByDesc('tt.MaThanhToan')
            ->paginate(10);

        return response()->json([
            'success' => true,
            'data' => $payments->items(),
            'pagination' => [
                'current_page' => $payments->currentPage(),
                'last_page' => $payments->lastPage(),
                'per_page' => $payments->perPage(),
                'total' => $payments->total(),
            ],
        ]);
    }

    /**
     * Chi tiết giao dịch thanh toán.
     */
    public function show($id)
    {
        $payment = DB::table('ThanhToan as tt')
            ->leftJoin('DatVe as dv', 'tt.MaDatVe', '=', 'dv.MaDatVe')
            ->leftJoin('NguoiDung as nd', 'dv.MaNguoiDung', '=', 'nd.MaNguoiDung')
            ->select(
                'tt.MaThanhToan',
                'tt.MaDatVe',
                'tt.PhuongThuc',
                'tt.SoTien',
                'tt.TrangThai',
                'tt.MaGiaoDich',
                'tt.NgayThanhToan',
                'dv.MaDatCho',
                'dv.NgayDat',
                'dv.TrangThai as TrangThaiDatVe',
                'dv.TongTien',
                'dv.EmailLienHe',
                'dv.SDTLienHe',
                'nd.MaNguoiDung',
                'nd.HoTen',
                'nd.Email',
                'nd.SoDienThoai'
            )
            ->where('tt.MaThanhToan', $id)
            ->first();

        if (!$payment) {
            return response()->json([
                'success' => false,
                'message' => 'Không tìm thấy giao dịch thanh toán.',
            ], 404);
        }

        return response()->json([
            'success' => true,
            'data' => $payment,
        ]);
    }
}
