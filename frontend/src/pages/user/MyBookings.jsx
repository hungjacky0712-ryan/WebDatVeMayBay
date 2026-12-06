import { useEffect, useState } from "react";
import { useNavigate } from "react-router-dom";
import "./MyBookings.css";

const API = (import.meta.env.VITE_API_BASE_URL || "http://127.0.0.1:8000").replace(/\/$/, "");

export default function MyBookings() {
  const navigate = useNavigate();
  const [bookings, setBookings] = useState([]);
  const [loading, setLoading] = useState(true);
  const [error, setError] = useState("");

  useEffect(() => {
    let cancelled = false;
    let inFlight = false;

    const token = sessionStorage.getItem("customer_token");

    if (!token) {
      setError("Vui lòng đăng nhập để xem lịch sử đặt vé.");
      setLoading(false);
      return undefined;
    }

    const loadBookings = async () => {
      if (inFlight) return;
      inFlight = true;

      try {
        const response = await fetch(`${API}/api/user/bookings`, {
          headers: {
            Accept: "application/json",
            Authorization: `Bearer ${token}`,
          },
        });

        const result = await response.json();

        if (!response.ok || !result.success) {
          throw new Error(
            result.message || "Không tải được lịch sử đặt vé."
          );
        }

        if (!cancelled) {
          setBookings(result.data || []);
          setError("");
        }
      } catch (err) {
        if (!cancelled) setError(err.message);
      } finally {
        inFlight = false;
        if (!cancelled) setLoading(false);
      }
    };

    loadBookings();

    const timer = window.setInterval(loadBookings, 5000);

    return () => {
      cancelled = true;
      window.clearInterval(timer);
    };
  }, []);

  return (
    <main className="my-bookings">
      <header><span>DVMB AIR / KHÁCH HÀNG</span><h1>Lịch sử đặt vé</h1><p>Quản lý các đặt chỗ của bạn.</p></header>
      {loading && <p>Đang tải dữ liệu...</p>}
      {error && <p className="my-bookings-error">{error}</p>}
      {!loading && !error && bookings.length === 0 && <p className="my-bookings-empty">Bạn chưa có đặt chỗ nào.</p>}
      <section className="my-bookings-list">
        {bookings.map(item => (
          <article className="my-booking-card" key={item.MaDatVe}>
            <div><small>MÃ ĐẶT CHỖ</small><strong>{item.MaDatCho || item.MaDatVe}</strong></div>
            <div><small>NGÀY ĐẶT</small><strong>{item.NgayDat || "—"}</strong></div>
            <div><small>TỔNG TIỀN</small><strong>{Number(item.TongTien || 0).toLocaleString("vi-VN")} {item.TienTe || "VND"}</strong></div>
            <div className="my-booking-status">
              <small>TRẠNG THÁI THANH TOÁN</small>
              <strong className={
                item.TrangThaiThanhToan === "DaThanhToan"
                  ? "my-booking-paid"
                  : "my-booking-pending"
              }>
                {item.TrangThaiThanhToan === "DaThanhToan"
                  ? "Đã thanh toán"
                  : item.TrangThaiThanhToan === "ChoThanhToan" ||
                    item.TrangThai === "ChoThanhToan"
                    ? "Chờ thanh toán"
                    : item.TrangThaiThanhToan || "Chưa có giao dịch"}
              </strong>
              <small>
                Trạng thái đặt vé:{" "}
                {item.TrangThai === "ChoXacNhan"
                  ? "Chờ xác nhận vé"
                  : item.TrangThai || "Đang xử lý"}
              </small>
            </div>
            <button onClick={() => navigate("/user/payment", { state: { booking: item } })}>
              {item.TrangThaiThanhToan === "DaThanhToan"
                ? "Xem biên nhận"
                : "Xem thanh toán"}
            </button>
          </article>
        ))}
      </section>
    </main>
  );
}
