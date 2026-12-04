import { useEffect, useState } from "react";
import { useLocation, useNavigate } from "react-router-dom";
import "./Payment.css";

const API = (
  import.meta.env.VITE_API_BASE_URL || "http://127.0.0.1:8000"
).replace(/\/+$/, "");

function formatMoney(amount, currency = "VND") {
  const number = Number(amount);

  if (!Number.isFinite(number)) {
    return "Chưa cập nhật";
  }

  try {
    return new Intl.NumberFormat("vi-VN", {
      style: "currency",
      currency,
      maximumFractionDigits: currency === "VND" ? 0 : 2,
    }).format(number);
  } catch {
    return `${number.toLocaleString("vi-VN")} ${currency}`;
  }
}

function formatDateTime(value) {
  if (!value) return "Chưa cập nhật";

  const date = new Date(value);

  if (Number.isNaN(date.getTime())) {
    return String(value);
  }

  return date.toLocaleString("vi-VN", {
    dateStyle: "medium",
    timeStyle: "short",
  });
}

function formatDate(value) {
  if (!value) return "Chưa cập nhật";

  const match = String(value).match(
    /^(\d{4})-(\d{2})-(\d{2})/
  );

  if (match) {
    return `${match[3]}/${match[2]}/${match[1]}`;
  }

  return String(value);
}

export default function Payment() {
  const location = useLocation();
  const navigate = useNavigate();

  const [booking, setBooking] = useState(null);
  const [loading, setLoading] = useState(true);
  const [error, setError] = useState("");
  const [actionNotice, setActionNotice] = useState("");

  const bookingId =
    location.state?.booking?.MaDatVe ??
    new URLSearchParams(location.search).get("bookingId");

  useEffect(() => {
    let cancelled = false;

    async function verifyBooking() {
      setLoading(true);
      setError("");
      setBooking(null);
      setActionNotice("");

      const token = sessionStorage.getItem("customer_token");

      if (!token) {
        setLoading(false);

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
          "Chưa có mã đơn đặt vé. Vui lòng mở đơn từ lịch sử đặt vé."
        );
        setLoading(false);
        return;
      }

      try {
        const response = await fetch(
          `${API}/api/user/bookings`,
          {
            method: "GET",
            headers: {
              Accept: "application/json",
              Authorization: `Bearer ${token}`,
            },
          }
        );

        const result = await response.json().catch(() => ({}));

        if (!response.ok || !result.success) {
          throw new Error(
            result.message ||
            "Không thể xác minh đơn đặt vé."
          );
        }

        if (!Array.isArray(result.data)) {
          throw new Error(
            "Dữ liệu đơn đặt vé không đúng định dạng."
          );
        }

        // Chỉ lấy booking thuộc tài khoản đang đăng nhập.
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
            `Đơn đặt vé hiện có trạng thái ${verifiedBooking.TrangThai}.`
          );
        }

        if (!verifiedBooking.MaOrderDuffel) {
          throw new Error(
            "Đơn đặt chỗ chưa có mã Order Duffel."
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
            err.message ||
            "Không thể xác minh đơn đặt vé."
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
  }, [
    bookingId,
    location.pathname,
    location.search,
    navigate,
  ]);

  // Nút xem trước: chưa kết nối cổng thanh toán.
  function handlePayment() {
    setActionNotice(
      "Cổng thanh toán trực tuyến chưa được tích hợp. Đơn đặt vé vẫn đang chờ thanh toán và chưa phát sinh giao dịch."
    );
  }

  // Nút xem trước: chưa thực hiện hủy Order Duffel.
  function handleCancelBooking() {
    setActionNotice(
      "Chức năng hủy đơn chưa được tích hợp. Đơn đặt vé chưa bị hủy và vẫn giữ trạng thái Chờ thanh toán."
    );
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

  const journeys = Array.isArray(booking.HanhTrinh)
    ? booking.HanhTrinh
    : [];

  const passengers = Array.isArray(booking.HanhKhach)
    ? booking.HanhKhach
    : [];

  const originalPrice = booking.ThongTinGia;

  return (
    <main className="user-payment">
      <header>
        <span>DVMB AIR / THANH TOÁN</span>

        <h1>Thanh toán đặt vé</h1>

        <p>
          Kiểm tra thông tin chuyến bay và đơn đặt chỗ
          trước khi tiến hành thanh toán.
        </p>
      </header>

      <section className="payment-panel">

        {/* THÔNG TIN ĐƠN */}
        <section className="payment-detail-section">
          <h2>Thông tin đặt chỗ</h2>

          <div className="payment-info">
            <p>
              Mã đặt vé:
              <strong>{booking.MaDatVe}</strong>
            </p>

            <p>
              Mã đặt chỗ Duffel:
              <strong>
                {booking.MaDatCho || "Đang cập nhật"}
              </strong>
            </p>

            <p>
              Nguồn đặt vé:
              <strong>{booking.NguonDatVe}</strong>
            </p>

            <p>
              Mã Order Duffel:
              <strong>{booking.MaOrderDuffel}</strong>
            </p>

            <p>
              Ngày đặt:
              <strong>{formatDateTime(booking.NgayDat)}</strong>
            </p>

            <p>
              Email liên hệ:
              <strong>
                {booking.EmailLienHe || "Chưa cập nhật"}
              </strong>
            </p>

            <p>
              Số điện thoại:
              <strong>
                {booking.SDTLienHe || "Chưa cập nhật"}
              </strong>
            </p>

            <p>
              Trạng thái:
              <strong className="payment-pending">
                Chờ thanh toán
              </strong>
            </p>
          </div>
        </section>

        {/* HÀNH TRÌNH */}
        <section className="payment-detail-section">
          <h2>Thông tin hành trình</h2>

          {journeys.length > 0 ? (
            journeys.map((slice, index) => (
              <div
                className="payment-detail-card"
                key={index}
              >
                <h3>
                  {journeys.length > 1
                    ? index === 0
                      ? "Chiều đi"
                      : "Chiều về"
                    : "Hành trình"}
                </h3>

                <div className="payment-route-summary">
                  <div>
                    <strong>{slice.IATADi || "--"}</strong>

                    <p>
                      {slice.TenSanBayDi || "Chưa cập nhật"}
                    </p>

                    <small>
                      {formatDateTime(slice.GioKhoiHanh)}
                    </small>
                  </div>

                  <span className="payment-route-arrow">
                    →
                  </span>

                  <div>
                    <strong>{slice.IATADen || "--"}</strong>

                    <p>
                      {slice.TenSanBayDen || "Chưa cập nhật"}
                    </p>

                    <small>
                      {formatDateTime(slice.GioDen)}
                    </small>
                  </div>
                </div>

                {Array.isArray(slice.CacChangBay) &&
                  slice.CacChangBay.map(
                    (segment, segmentIndex) => (
                      <div
                        className="payment-segment"
                        key={segmentIndex}
                      >
                        <strong>
                          Chặng {segmentIndex + 1}:{" "}
                          {segment.TenHang || "Chưa cập nhật hãng"}
                        </strong>

                        <p>
                          Số hiệu chuyến bay:{" "}
                          {segment.SoHieuChuyenBay || "Chưa cập nhật"}
                        </p>

                        <p>
                          {segment.IATADi || "--"}
                          {" → "}
                          {segment.IATADen || "--"}
                        </p>
                      </div>
                    )
                  )}
              </div>
            ))
          ) : (
            <p>Chưa có dữ liệu chi tiết hành trình.</p>
          )}
        </section>

        {/* HÀNH KHÁCH */}
        <section className="payment-detail-section">
          <h2>Thông tin hành khách</h2>

          {passengers.length > 0 ? (
            passengers.map((passenger, index) => (
              <div
                className="payment-passenger"
                key={passenger.MaHanhKhach || index}
              >
                <strong>
                  Hành khách {index + 1}: {passenger.HoTen}
                </strong>

                <p>
                  Ngày sinh:{" "}
                  {formatDate(passenger.NgaySinh)}
                </p>

                <p>
                  Giới tính:{" "}
                  {passenger.GioiTinh || "Chưa cập nhật"}
                </p>

                <p>
                  Quốc tịch:{" "}
                  {passenger.QuocTich || "Chưa cập nhật"}
                </p>
              </div>
            ))
          ) : (
            <p>Chưa có dữ liệu hành khách.</p>
          )}
        </section>

        {/* CHI TIẾT GIÁ */}
        <section className="payment-detail-section">
          <h2>Chi tiết thanh toán</h2>

          <div className="payment-price-card">
            {originalPrice?.GiaGoc != null && (
              <p>
                Giá gốc:
                <strong>
                  {formatMoney(
                    originalPrice.GiaGoc,
                    originalPrice.TienTeGoc || "GBP"
                  )}
                </strong>
              </p>
            )}

            {originalPrice?.TyGia != null && (
              <p>
                Tỷ giá quy đổi:
                <strong>
                  {Number(originalPrice.TyGia).toLocaleString("vi-VN")}
                </strong>
              </p>
            )}

            <div className="payment-total">
              <span>Tổng tiền cần thanh toán</span>

              <strong>
                {formatMoney(
                  booking.TongTien,
                  booking.TienTe || "VND"
                )}
              </strong>
            </div>
          </div>
        </section>

        {/* TRẠNG THÁI */}
        <div className="payment-notice">
          <strong>Đơn đặt chỗ đã được xác minh</strong>

          <p>
            DVMB AIR đã xác minh thông tin đơn đặt chỗ.
            Đơn hiện đang ở trạng thái chờ thanh toán.
          </p>

          <p>
            Cổng thanh toán trực tuyến chưa được tích hợp.
            Chưa ghi nhận giao dịch và vé điện tử chưa được phát hành.
          </p>
        </div>

        {/* NÚT THANH TOÁN VÀ HỦY ĐƠN */}
        <section className="payment-operation">
          <h2>Thao tác đơn đặt vé</h2>

          <p>
            Đơn đặt vé #{booking.MaDatVe} đang chờ thanh toán.
          </p>

          <div className="payment-operation-buttons">
            <button
              type="button"
              className="payment-confirm-button"
              onClick={handlePayment}
            >
              <span>▣</span>
              Thanh toán
            </button>

            <button
              type="button"
              className="payment-cancel-button"
              onClick={handleCancelBooking}
            >
              <span>✕</span>
              Hủy đơn
            </button>
          </div>

          {actionNotice && (
            <p
              className="payment-operation-notice"
              role="status"
              aria-live="polite"
            >
              {actionNotice}
            </p>
          )}
        </section>

        {/* ĐIỀU HƯỚNG */}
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
