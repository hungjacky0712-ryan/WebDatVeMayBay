
import React, { useState } from "react";
import "./ThanhToan.css";
import { useNavigate } from "react-router-dom";

function ThanhToan() {
    const [payment, setPayment] = useState("vnpay");
    const navigate = useNavigate();

    const [form, setForm] = useState({
        hoTen: "",
        email: "",
        soDienThoai: "",
        cccd: ""
    });

    const [thanhCong, setThanhCong] = useState(false);

    const giaVe = 1500000;
    const thuePhi = 300000;
    const phuPhi = 100000;
    const tongTien = giaVe + thuePhi + phuPhi;

    const handleChange = (e) => {
        setForm({
            ...form,
            [e.target.name]: e.target.value
        });
    };

    const handleSubmit = (e) => {
        e.preventDefault();

        if (!form.hoTen || !form.email ||
            !form.soDienThoai || !form.cccd) {
            alert("Vui lòng nhập đầy đủ thông tin!");
            return;
        }

        if (!/^[^\s@]+@[^\s@]+\.[^\s@]+$/.test(form.email)) {
            alert("Email không hợp lệ!");
            return;
        }

        if (!/^0\d{9}$/.test(form.soDienThoai)) {
            alert("Số điện thoại phải có 10 chữ số!");
            return;
        }

        navigate("/xac-nhan-thanh-toan", {
    state: {
        maVe: "SKY20261204",
        hoTen: form.hoTen,
        email: form.email,
        phuongThuc: payment.toUpperCase(),
        tongTien: tongTien
    }
});
    };

    const formatMoney = (money) => {
        return money.toLocaleString("vi-VN") + " VNĐ";
    };

    if (thanhCong) {
        return (
            <div className="success-container">
                <div className="success-card">
                    <div className="success-icon">✓</div>
                    <h1>ĐẶT VÉ THÀNH CÔNG!</h1>
                    <p>Thông tin thanh toán đã được ghi nhận trong bản mô phỏng.</p>

                    <div className="success-info">
                        <p><b>Hành khách:</b> {form.hoTen}</p>
                        <p><b>Email:</b> {form.email}</p>
                        <p><b>Mã đặt vé:</b> SKY20261204</p>
                        <p><b>Phương thức:</b> {payment.toUpperCase()}</p>
                        <p><b>Tổng tiền:</b> {formatMoney(tongTien)}</p>
                    </div>

                    <button onClick={() => window.location.reload()}>
                        QUAY LẠI TRANG THANH TOÁN
                    </button>
                </div>
            </div>
        );
    }

    return (
        <div className="payment-page">

            {/* HEADER */}
            <header className="payment-header">
                <div className="payment-logo">
                    SKY AIRLINES
                </div>

                <nav>
                    <a href="/">Trang chủ</a>
                    <a href="/datve">Đặt vé</a>
                    <a href="/chuyenbay">Chuyến bay</a>
                </nav>
            </header>

            {/* TITLE */}
            <div className="payment-title">
                <h1>THANH TOÁN VÉ MÁY BAY</h1>
                <p>Hoàn tất thanh toán để xác nhận chuyến bay của bạn</p>
            </div>

            <div className="payment-content">

                {/* FORM THANH TOÁN */}
                <form
                    className="payment-form"
                    onSubmit={handleSubmit}
                >

                    <h2>01. Thông tin hành khách</h2>

                    <div className="form-group">
                        <label>Họ và tên *</label>
                        <input
                            type="text"
                            name="hoTen"
                            placeholder="Nhập họ và tên"
                            value={form.hoTen}
                            onChange={handleChange}
                        />
                    </div>

                    <div className="form-group">
                        <label>Email *</label>
                        <input
                            type="email"
                            name="email"
                            placeholder="Nhập email"
                            value={form.email}
                            onChange={handleChange}
                        />
                    </div>

                    <div className="form-group">
                        <label>Số điện thoại *</label>
                        <input
                            type="tel"
                            name="soDienThoai"
                            placeholder="Nhập số điện thoại"
                            value={form.soDienThoai}
                            onChange={handleChange}
                        />
                    </div>

                    <div className="form-group">
                        <label>Số CCCD/Hộ chiếu *</label>
                        <input
                            type="text"
                            name="cccd"
                            placeholder="Nhập số CCCD hoặc hộ chiếu"
                            value={form.cccd}
                            onChange={handleChange}
                        />
                    </div>

                    <h2>02. Phương thức thanh toán</h2>

                    <div className="payment-options">

                        <label className={`payment-option ${payment === "vnpay" ? "selected" : ""}`}>
                            <input
                                type="radio"
                                name="payment"
                                value="vnpay"
                                checked={payment === "vnpay"}
                                onChange={(e) => setPayment(e.target.value)}
                            />
                            <span className="method-icon">V</span>
                            <span>
                                <b>VNPay</b>
                                <small>Thanh toán qua cổng VNPay</small>
                            </span>
                        </label>

                        <label className={`payment-option ${payment === "momo" ? "selected" : ""}`}>
                            <input
                                type="radio"
                                name="payment"
                                value="momo"
                                checked={payment === "momo"}
                                onChange={(e) => setPayment(e.target.value)}
                            />
                            <span className="method-icon momo">M</span>
                            <span>
                                <b>Ví điện tử MoMo</b>
                                <small>Thanh toán qua ví MoMo</small>
                            </span>
                        </label>

                        <label className={`payment-option ${payment === "bank" ? "selected" : ""}`}>
                            <input
                                type="radio"
                                name="payment"
                                value="bank"
                                checked={payment === "bank"}
                                onChange={(e) => setPayment(e.target.value)}
                            />
                            <span className="method-icon bank">B</span>
                            <span>
                                <b>Chuyển khoản ngân hàng</b>
                                <small>Thanh toán qua ngân hàng</small>
                            </span>
                        </label>

                    </div>

                    <div className="payment-note">
                        Bạn sẽ được chuyển đến cổng thanh toán tương ứng
                        khi hệ thống được tích hợp thanh toán thực tế.
                    </div>

                    <button type="submit" className="pay-button">
                        XÁC NHẬN THANH TOÁN
                    </button>

                    <p className="security-note">
                        🔒 Thông tin của bạn được bảo mật
                    </p>

                </form>

                {/* THÔNG TIN VÉ */}
                <div className="booking-summary">

                    <h2>Thông tin chuyến bay</h2>

                    <div className="booking-code">
                        <span>MÃ ĐẶT VÉ</span>
                        <b>SKY20261204</b>
                    </div>

                    <div className="flight-route">
                        <div>
                            <h2>SGN</h2>
                            <p>TP. Hồ Chí Minh</p>
                        </div>

                        <div className="flight-line">
                            ✈ ━━━━━━━━━
                        </div>

                        <div>
                            <h2>HAN</h2>
                            <p>Hà Nội</p>
                        </div>
                    </div>

                    <div className="flight-details">
                        <p><span>Hãng hàng không</span><b>Sky Airlines</b></p>
                        <p><span>Ngày khởi hành</span><b>15/12/2026</b></p>
                        <p><span>Giờ khởi hành</span><b>08:00</b></p>
                        <p><span>Hạng vé</span><b>Phổ thông</b></p>
                        <p><span>Hành khách</span><b>01 người</b></p>
                    </div>

                    <div className="price-details">
                        <h3>Chi tiết thanh toán</h3>

                        <p>
                            <span>Giá vé</span>
                            <b>{formatMoney(giaVe)}</b>
                        </p>

                        <p>
                            <span>Thuế và phí</span>
                            <b>{formatMoney(thuePhi)}</b>
                        </p>

                        <p>
                            <span>Phụ phí</span>
                            <b>{formatMoney(phuPhi)}</b>
                        </p>

                        <div className="total-price">
                            <span>Tổng thanh toán</span>
                            <h2>{formatMoney(tongTien)}</h2>
                        </div>
                    </div>

                </div>
            </div>

            <footer className="payment-footer">
                © 2026 SKY AIRLINES - Hệ thống đặt vé máy bay trực tuyến
            </footer>

        </div>
    );
}

export default ThanhToan;
