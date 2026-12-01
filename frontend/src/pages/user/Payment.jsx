import { useLocation, useNavigate } from "react-router-dom";
import "./Payment.css";

export default function Payment() {
  const location = useLocation();
  const navigate = useNavigate();
  const booking = location.state?.booking;

  return (
    <main className="user-payment">
      <header><span>DVMB AIR / THANH TOÁN</span><h1>Thanh toán đặt vé</h1></header>
      {!booking ? (
        <section className="payment-panel">
          <p>Chưa có thông tin đặt chỗ cần thanh toán.</p>
          <button onClick={() => navigate("/user/bookings")}>Xem lịch sử đặt vé</button>
        </section>
      ) : (
        <section className="payment-panel">
          <h2>Thông tin đặt chỗ</h2>
          <p>Mã đặt chỗ: <strong>{booking.MaDatCho || booking.MaDatVe || "Đang cập nhật"}</strong></p>
          <p>Tổng tiền: <strong>{Number(booking.TongTien || 0).toLocaleString("vi-VN")} {booking.TienTe || "VND"}</strong></p>
          <p>Trạng thái: <strong>{booking.TrangThai || "Chờ thanh toán"}</strong></p>
          <div className="payment-notice">
            Chức năng thanh toán ZaloPay Sandbox sẽ được kết nối sau khi hoàn thiện và kiểm tra API đặt chỗ. Không xác nhận thanh toán chỉ dựa trên thao tác tại giao diện.
          </div>
          <button onClick={() => navigate("/user/bookings")}>Quay lại lịch sử đặt vé</button>
        </section>
      )}
    </main>
  );
}
