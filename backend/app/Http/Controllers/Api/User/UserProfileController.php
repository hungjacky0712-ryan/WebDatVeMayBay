<?php
namespace App\Http\Controllers\Api\User;

use App\Http\Controllers\Controller;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;

class UserProfileController extends Controller
{
    /**
     * Lấy thông tin hồ sơ khách hàng đang đăng nhập.
     */
    public function show(Request $request)
    {
        $user = $request->user();

        if (!$user || $user->VaiTro !== 'KhachHang') {
            return response()->json([
                'success' => false,
                'message' => 'Bạn không có quyền truy cập chức năng này.'
            ], 403);
        }

        return response()->json([
            'success' => true,
            'message' => 'Lấy thông tin hồ sơ thành công.',
            'data' => [
                'MaNguoiDung' => $user->MaNguoiDung,
                'HoTen' => $user->HoTen,
                'Email' => $user->Email,
                'SoDienThoai' => $user->SoDienThoai,
                'VaiTro' => $user->VaiTro,
                'NgayTao' => $user->NgayTao,
            ]
        ]);
    }

    /**
     * Cập nhật hồ sơ khách hàng.
     */
    public function update(Request $request)
    {
        $user = $request->user();

        if (!$user || $user->VaiTro !== 'KhachHang') {
            return response()->json([
                'success' => false,
                'message' => 'Bạn không có quyền thực hiện thao tác này.'
            ], 403);
        }

        $validated = $request->validate([
            'HoTen' => ['required', 'string', 'max:100'],

            'Email' => [
                'required',
                'email',
                'max:100',
                Rule::unique('NguoiDung', 'Email')
                    ->ignore($user->MaNguoiDung, 'MaNguoiDung')
            ],

            'SoDienThoai' => [
                'nullable',
                'string',
                'max:15'
            ],
        ], [
            'HoTen.required' => 'Vui lòng nhập họ tên.',
            'Email.required' => 'Vui lòng nhập email.',
            'Email.email' => 'Email không đúng định dạng.',
            'Email.unique' => 'Email đã được sử dụng.',
            'SoDienThoai.max' => 'Số điện thoại không hợp lệ.',
        ]);

        $user->HoTen = $validated['HoTen'];
        $user->Email = $validated['Email'];
        $user->SoDienThoai = $validated['SoDienThoai'] ?? null;

        $user->save();
        $user->refresh();

        return response()->json([
            'success' => true,
            'message' => 'Cập nhật hồ sơ thành công.',
            'data' => [
                'MaNguoiDung' => $user->MaNguoiDung,
                'HoTen' => $user->HoTen,
                'Email' => $user->Email,
                'SoDienThoai' => $user->SoDienThoai,
                'VaiTro' => $user->VaiTro,
                'NgayTao' => $user->NgayTao,
            ]
        ]);
    }
}