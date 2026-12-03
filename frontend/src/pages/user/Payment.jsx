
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
      setLoading(true);
      setError("");
      setBooking(null);

      const token = sessionStorage.getItem("customer_token");

      // Hỗ trợ cả navigation state và bookingId trên URL.
      const bookingId =
        location.state?.booking?.MaDatVe ??
        new URLSearchParams(location.search).get("bookingId");

      if (!token) {
        navigate("/login", {
          replace: true,
          state: {
            from: location.pathname + location.search,
          },
        });
        return;
      }

      if (!bookingId) {
        setError(
          "Chưa chọn đơn đặt vé. Vui lòng mở đơn từ lịch sử đặt vé."
        );
        setLoading(false);
        return;
      }

      try {
        const response = await fetch(`${API}/api/user/bookings`, {
          method: "GET",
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

        if (!Array.isArray(result.data)) {
          throw new Error(
            "Dữ liệu lịch sử đặt vé không đúng định dạng."
          );
        }

        // API chỉ trả về lịch sử thuộc tài khoản đang đăng nhập.
        const verifiedBooking = result.data.find(
          (item) =>
            String(item.MaDatVe) === String(bookingId)
        );

        if (!verifiedBooking) {
          throw new Error(
            "Đơn đặt vé không tồn tại hoặc không thuộc tài khoản của bạn."
          );
        }

        if (verifiedBooking.TrangThai !== "ChoThanhToan") {
          throw new Error(
            `Đơn đặt vé hiện có trạng thái ${verifiedBooking.TrangThai}. Không thể tiếp tục thanh toán từ trang này.`
          );
        }

        if (!verifiedBooking.MaOrderDuffel) {
          throw new Error(
            "Đơn đặt chỗ chưa có mã Order từ hãng hàng không."
          );
        }

        if (verifiedBooking.NguonDatVe !== "Duffel") {
          throw new Error(
            "Đơn đặt vé không có nguồn dữ liệu Duffel hợp lệ."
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
  }, [location.state, location.search, location.pathname, navigate]);

  function formatMoney(amount, currency = "VND") {
    try {
      return new Intl.NumberFormat("vi-VN", {
        style: "currency",
        currency,
      }).format(Number(amount || 0));
    } catch {
      return `${Number(amount || 0).toLocaleString("vi-VN")} ${currency}`;
    }
  }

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

  return (
    <main className="user-payment">
      <header>
        <span>DVMB AIR / THANH TOÁN</span>
        <h1>Thanh toán đặt vé</h1>
        <p>
          Kiểm tra thông tin đơn đặt chỗ trước khi tiến hành thanh toán.
        </p>
      </header>

      <section className="payment-panel">
        <h2>Thông tin đặt chỗ</h2>

        <div className="payment-info">
          <p>
            Mã đặt chỗ:{" "}
            <strong>{booking.MaDatCho || "Đang cập nhật"}</strong>
          </p>

          <p>
            Mã đơn hệ thống:{" "}
            <strong>{booking.MaDatVe}</strong>
          </p>

          <p>
            Mã Order Duffel:{" "}
            <strong>{booking.MaOrderDuffel}</strong>
          </p>

          <p>
            Nguồn đặt vé:{" "}
            <strong>{booking.NguonDatVe}</strong>
          </p>

          <p>
            Tổng tiền:{" "}
            <strong>
              {formatMoney(
                booking.TongTien,
                booking.TienTe || "VND"
              )}
            </strong>
          </p>

          <p>
            Trạng thái:{" "}
            <strong>Chờ thanh toán</strong>
          </p>
        </div>

        <div className="payment-notice">
          <strong>Đơn đặt chỗ đã được xác minh</strong>

          <p>
            DVMB AIR đã xác minh đơn đặt chỗ với dữ liệu nội bộ.
            Đơn hiện đang chờ thanh toán. Chưa ghi nhận thanh toán
            và vé điện tử chưa được phát hành.
          </p>

          <p>
            Chức năng thanh toán trực tuyến hiện chưa được tích hợp
            hoàn chỉnh.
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
