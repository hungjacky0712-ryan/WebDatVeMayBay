import { useEffect, useState } from "react";
import { useLocation, useNavigate } from "react-router-dom";
import "./Payment.css";

const API = (
  import.meta.env.VITE_API_BASE_URL || "http://127.0.0.1:8000"
).replace(/\/$/, "");

export default function Payment() {
  const location = useLocation();
  const navigate = useNavigate();

  const [booking, setBooking] = useState(null);
  const [loading, setLoading] = useState(true);
  const [error, setError] = useState("");

  useEffect(() => {
    let cancelled = false;

    async function verifyBooking() {
      const token = sessionStorage.getItem("customer_token");
      const receivedBooking = location.state?.booking;

      if (!token) {
        navigate("/login", { replace: true });
        return;
      }

      if (!receivedBooking?.MaDatVe) {
        setError(
          "Bạn chưa hoàn tất bước đặt chỗ. Vui lòng chọn chuyến bay và nhập thông tin hành khách."
        );
        setLoading(false);
        return;
      }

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
            result.message || "Không thể xác minh đơn đặt vé."
          );
        }

        const verifiedBooking = (result.data || []).find(
          (item) =>
            String(item.MaDatVe) === String(receivedBooking.MaDatVe)
        );

        if (!verifiedBooking) {
          throw new Error(
            "Đơn đặt vé không tồn tại hoặc không thuộc tài khoản của bạn."
          );
        }

        if (verifiedBooking.TrangThai !== "ChoThanhToan") {
          throw new Error(
            "Đơn đặt vé không còn ở trạng thái chờ thanh toán."
          );
        }

        if (!verifiedBooking.MaOrderDuffel) {
          throw new Error(
            "Đơn đặt chỗ chưa có mã đơn hàng từ hãng hàng không."
          );
        }

        if (!cancelled) {
          setBooking(verifiedBooking);
        }
      } catch (err) {
        if (!cancelled) {
          setError(
            err.message || "Không thể xác minh đơn đặt vé."
          );
        }
      } finally {
        if (!cancelled) {
          setLoading(false);
        }
      }
    }

    verifyBooking();

    return () => {
      cancelled = true;
    };
  }, [location.state, navigate]);

  const money = (amount, currency = "VND") => {
    try {
      return new Intl.NumberFormat("vi-VN", {
        style: "currency",
        currency,
      }).format(Number(amount || 0));
    } catch {
      return `${Number(amount || 0).toLocaleString("vi-VN")} ${currency}`;
    }
  };

  if (loading) {
    return (
      <main className="user-payment">
        <section className="payment-panel">
          <p>Đang xác minh đơn đặt vé...</p>
        </section>
      </main>
    );
  }

  if (error || !booking) {
    return (
      <main className="user-payment">
        <header>
          <span>DVMB AIR / THANH TOÁN</span>
          <h1>Thanh toán đặt vé</h1>
        </header>

        <section className="payment-panel">
          <p className="payment-error">
            {error || "Không có đơn đặt vé hợp lệ."}
          </p>

          <button
            type="button"
            onClick={() => navigate("/user/flights")}
          >
            Quay lại tìm chuyến bay
          </button>
        </section>
      </main>
    );
  }

  return (
    <main className="user-payment">
      <header>
        <span>DVMB AIR / THANH TOÁN</span>
        <h1>Thanh toán đặt vé</h1>
        <p>Kiểm tra thông tin trước khi tiến hành thanh toán.</p>
      </header>

      <section className="payment-panel">
        <h2>Thông tin đặt chỗ</h2>

        <div className="payment-info">
          <p>
            Mã đặt chỗ:{" "}
            <strong>{booking.MaDatCho || "Đang cập nhật"}</strong>
          </p>

          <p>
            Mã đơn hệ thống: <strong>{booking.MaDatVe}</strong>
          </p>

          <p>
            Mã đơn Duffel:{" "}
            <strong>{booking.MaOrderDuffel}</strong>
          </p>

          <p>
            Tổng tiền:{" "}
            <strong>
              {money(booking.TongTien, booking.TienTe || "VND")}
            </strong>
          </p>

          <p>
            Trạng thái: <strong>Chờ thanh toán</strong>
          </p>
        </div>

        <div className="payment-notice">
          <strong>Đơn đặt chỗ đã được xác minh</strong>
          <p>
            Hệ thống đã xác nhận thông tin đơn đặt chỗ. Hiện tại
            chưa ghi nhận thanh toán và vé điện tử chưa được phát hành.
            Vui lòng chờ hệ thống hỗ trợ hoàn tất quy trình thanh toán.
          </p>
        </div>

        <div className="payment-actions">
          <button
            type="button"
            onClick={() => navigate("/user/bookings")}
          >
            Xem lịch sử đặt vé
          </button>

          <button
            type="button"
            className="payment-secondary"
            onClick={() => navigate("/user/dashboard")}
          >
            Về trang tài khoản
          </button>
        </div>
      </section>
    </main>
  );
}
