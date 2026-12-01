<?php

namespace App\Http\Controllers\Api\Admin;

use App\Http\Controllers\Controller;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

class CustomerManagementController extends Controller
{
    /**
     * Danh sách tài khoản khách hàng.
     */
    public function index(Request $request)
    {
        $query = DB::table('NguoiDung')
            ->select(
                'MaNguoiDung',
                'HoTen',
                'Email',
                'SoDienThoai',
                'VaiTro',
                'HoatDong',
                'NgayTao'
            );

        if ($request->filled('search')) {
            $keyword = trim($request->search);

            $query->where(function ($q) use ($keyword) {
                $q->where('HoTen', 'like', "%{$keyword}%")
                    ->orWhere('Email', 'like', "%{$keyword}%")
                    ->orWhere('SoDienThoai', 'like', "%{$keyword}%")
                    ->orWhere('MaNguoiDung', 'like', "%{$keyword}%");
            });
        }

        if ($request->filled('vaiTro')) {
            $query->where('VaiTro', $request->vaiTro);
        }

        if ($request->has('hoatDong') && $request->hoatDong !== '') {
            $query->where('HoatDong', filter_var(
                $request->hoatDong,
                FILTER_VALIDATE_BOOLEAN
            ));
        }

        $customers = $query
            ->orderByDesc('NgayTao')
            ->paginate(10);

        return response()->json([
            'success' => true,
            'data' => $customers->items(),
            'pagination' => [
                'current_page' => $customers->currentPage(),
                'last_page' => $customers->lastPage(),
                'per_page' => $customers->perPage(),
                'total' => $customers->total(),
            ],
        ]);
    }

    /**
     * Chi tiết tài khoản khách hàng.
     */
    public function show($id)
    {
        $customer = DB::table('NguoiDung')
            ->select(
                'MaNguoiDung',
                'HoTen',
                'Email',
                'SoDienThoai',
                'VaiTro',
                'HoatDong',
                'NgayTao'
            )
            ->where('MaNguoiDung', $id)
            ->first();

        if (!$customer) {
            return response()->json([
                'success' => false,
                'message' => 'Không tìm thấy khách hàng.',
            ], 404);
        }

        return response()->json([
            'success' => true,
            'data' => $customer,
        ]);
    }

    /**
     * Khóa hoặc mở khóa tài khoản.
     */
    public function updateStatus(Request $request, $id)
    {
        $validated = $request->validate([
            'hoatDong' => ['required', 'boolean'],
        ]);

        $customer = DB::table('NguoiDung')
            ->where('MaNguoiDung', $id)
            ->first();

        if (!$customer) {
            return response()->json([
                'success' => false,
                'message' => 'Không tìm thấy khách hàng.',
            ], 404);
        }

        if ($customer->VaiTro === 'QuanTri') {
            return response()->json([
                'success' => false,
                'message' => 'Không thể thay đổi trạng thái tài khoản quản trị viên tại đây.',
            ], 403);
        }

        DB::table('NguoiDung')
            ->where('MaNguoiDung', $id)
            ->update([
                'HoatDong' => $validated['hoatDong'],
            ]);

        return response()->json([
            'success' => true,
            'message' => $validated['hoatDong']
                ? 'Đã mở khóa tài khoản.'
                : 'Đã khóa tài khoản.',
        ]);
    }
}
