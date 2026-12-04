
import React from "react";
import { useLocation, useNavigate } from "react-router-dom";
import "./XacNhanThanhToan.css";

function XacNhanThanhToan() {
    const location = useLocation();
    const navigate = useNavigate();

    const data = location.state || {};

    const maVe = data.maVe || "SKY20261204";
    const hoTen = data.hoTen || "Nguyễn Văn A";
    const email = data.email || "example@gmail.com";
    const phuongThuc = data.phuongThuc || "VNPay";
    const tongTien = data.tongTien || 1900000;

    const formatMoney = (money) =>
        money.toLocaleString("vi-VN") + " VNĐ";

    return (
        <div className="confirm-page">

            <div className="confirm-card">

                <div className="confirm-icon">✓</div>

                <h1>XÁC NHẬN THANH TOÁN</h1>

                <h2>Thanh toán thành công!</h2>

                <p className="confirm-description">
                    Cảm ơn bạn đã sử dụng dịch vụ
                    của SKY AIRLINES.
                </p>

                <div className="confirm-status">
                    <span>Trạng thái giao dịch</span>
                    <strong>THÀNH CÔNG</strong>
                </div>

                <div className="confirm-details">

                    <h3>THÔNG TIN GIAO DỊCH</h3>

                    <p>
                        <span>Mã đặt vé</span>
                        <b>{maVe}</b>
                    </p>

                    <p>
                        <span>Hành khách</span>
                        <b>{hoTen}</b>
                    </p>

                    <p>
                        <span>Email</span>
                        <b>{email}</b>
                    </p>

                    <p>
                        <span>Phương thức</span>
                        <b>{phuongThuc}</b>
                    </p>

                    <p>
                        <span>Số tiền thanh toán</span>
                        <b className="confirm-price">
                            {formatMoney(tongTien)}
                        </b>
                    </p>

                </div>

                <div className="confirm-notice">
                    Vé điện tử sẽ được gửi đến email
                    của bạn sau khi hệ thống xác nhận giao dịch.
                </div>

                <button onClick={() => navigate("/")}>
                    VỀ TRANG CHỦ
                </button>

            </div>

        </div>
    );
}

export default XacNhanThanhToan;
