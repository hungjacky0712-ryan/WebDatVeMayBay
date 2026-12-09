import { useEffect, useState } from "react";
import { useLocation, useNavigate } from "react-router-dom";
import "./Payment.css";

const API = (
  import.meta.env.VITE_API_BASE_URL || "http://127.0.0.1:8000"
).replace(/\/+$/, "");

function formatMoney(amount, currency = "VND") {
  const number = Number(amount);
  if (!Number.isFinite(number)) return "Chưa cập nhật";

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
  if (Number.isNaN(date.getTime())) return String(value);

  return date.toLocaleString("vi-VN", {
    dateStyle: "medium",
    timeStyle: "short",
  });
}

function formatDate(value) {
  if (!value) return "Chưa cập nhật";
  const match = String(value).match(/^(\d{4})-(\d{2})-(\d{2})/);
  if (match) return `${match[3]}/${match[2]}/${match[1]}`;
  return String(value);
}

const paymentStatusText = (status) => {
  const labels = {
    pending: "Chờ chuyển khoản",
    detected: "Đã nhận giao dịch, chờ xác nhận",
    confirmed: "Đã xác nhận thanh toán",
    expired: "Mã thanh toán đã hết hạn",
    rejected: "Yêu cầu thanh toán bị từ chối",
    cancelled: "Yêu cầu thanh toán đã hủy",
  };
  return labels[status] || "Chưa có giao dịch";
};

export default function Payment() {
  const location = useLocation();
  const navigate = useNavigate();

  const [booking, setBooking] = useState(null);
  const [loading, setLoading] = useState(true);
  const [error, setError] = useState("");
  const [paymentRequest, setPaymentRequest] = useState(null);
  const [paymentLoading, setPaymentLoading] = useState(false);
  const [paymentError, setPaymentError] = useState("");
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
      setPaymentRequest(null);
      setPaymentError("");
      setActionNotice("");

      const token = sessionStorage.getItem("customer_token");
      if (!token) {
        setLoading(false);
        navigate("/login", {
          replace: true,
          state: { from: location.pathname + location.search },
        });
        return;
      }

      if (!bookingId) {
        setError("Chưa có mã đơn đặt vé. Vui lòng mở đơn từ lịch sử đặt vé.");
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

        const result = await response.json().catch(() => ({}));
        if (!response.ok || !result.success || !Array.isArray(result.data)) {
          throw new Error(result.message || "Không thể xác minh đơn đặt vé.");
        }

        const verifiedBooking = result.data.find(
          (item) => String(item.MaDatVe) === String(bookingId)
        );

        if (!verifiedBooking) {
          throw new Error("Đơn đặt vé không tồn tại hoặc không thuộc tài khoản của bạn.");
        }

        if (verifiedBooking.TrangThai !== "ChoThanhToan") {
          throw new Error(
            `Đơn đặt vé hiện có trạng thái ${verifiedBooking.TrangThai}.`
          );
        }

        if (verifiedBooking.NguonDatVe !== "Duffel") {
          throw new Error("Đơn đặt vé không có nguồn dữ liệu chuyến bay hợp lệ.");
        }

        if (!cancelled) setBooking(verifiedBooking);
      } catch (err) {
        if (!cancelled) setError(err.message || "Không thể xác minh đơn đặt vé.");
      } finally {
        if (!cancelled) setLoading(false);
      }
    }

    verifyBooking();
    return () => {
      cancelled = true;
    };
  }, [bookingId, location.pathname, location.search, navigate]);

  async function handlePayment() {
    if (!booking || paymentLoading) return;

    const token = sessionStorage.getItem("customer_token");
    if (!token) {
      navigate("/login", {
        replace: true,
        state: { from: location.pathname + location.search },
      });
      return;
    }

    setPaymentLoading(true);
    setPaymentError("");
    setActionNotice("");

    try {
      const response = await fetch(`${API}/api/user/payments/sepay`, {
        method: "POST",
        headers: {
          "Content-Type": "application/json",
          Accept: "application/json",
          Authorization: `Bearer ${token}`,
        },
        body: JSON.stringify({ booking_id: Number(booking.MaDatVe) }),
      });

      const result = await response.json().catch(() => ({}));
      if (!response.ok || !result.success || !result.data?.id) {
        throw new Error(result.message || "Không thể tạo mã QR thanh toán.");
      }

      setPaymentRequest(result.data);
    } catch (err) {
      setPaymentError(err.message || "Không thể tạo mã QR thanh toán.");
    } finally {
      setPaymentLoading(false);
    }
  }

  // Tự cập nhật trạng thái giao dịch sau khi SePay gửi webhook.
  useEffect(() => {
    if (!paymentRequest?.id) return undefined;

    let stopped = false;
    const token = sessionStorage.getItem("customer_token");

    const refreshPayment = async () => {
      if (!token || stopped) return;
      try {
        const response = await fetch(
          `${API}/api/user/payments/sepay/${paymentRequest.id}`,
          {
            headers: {
              Accept: "application/json",
              Authorization: `Bearer ${token}`,
            },
          }
        );
        const result = await response.json().catch(() => ({}));
        if (response.ok && result.success && result.data && !stopped) {
          setPaymentRequest((previous) => ({
            ...previous,
            ...result.data,
          }));
        }
      } catch {
        // Lỗi polling tạm thời không làm mất mã QR đang hiển thị.
      }
    };

    refreshPayment();
    const intervalId = window.setInterval(refreshPayment, 5000);
    return () => {
      stopped = true;
      window.clearInterval(intervalId);
    };
  }, [paymentRequest?.id]);

  function handleCancelBooking() {
    setActionNotice(
      "Đơn chưa bị hủy. Vui lòng sử dụng chức năng hủy đơn trong lịch sử đặt vé nếu chức năng này khả dụng."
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
          <p className="payment-error">{error || "Không có đơn đặt vé hợp lệ."}</p>
          <div className="payment-actions">
            <button type="button" onClick={() => navigate("/user/bookings")}>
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

  const journeys = Array.isArray(booking.HanhTrinh) ? booking.HanhTrinh : [];
  const passengers = Array.isArray(booking.HanhKhach) ? booking.HanhKhach : [];
  const originalPrice = booking.ThongTinGia || {};
  const hasDuffelOrder = Boolean(booking.MaOrderDuffel);
  const currentPaymentStatus = paymentRequest?.status;

  return (
    <main className="user-payment">
      <header>
        <span>DVMB AIR / THANH TOÁN</span>
        <h1>Thanh toán đặt vé</h1>
        <p>Kiểm tra thông tin chuyến bay và đơn đặt vé trước khi thanh toán.</p>
      </header>

      <section className="payment-panel">
        <section className="payment-detail-section">
          <h2>Thông tin đặt chỗ</h2>
          <div className="payment-info">
            <p>Mã đơn DVMB Air:<strong>{booking.MaDatVe}</strong></p>
            <p>Mã tham chiếu:<strong>{booking.MaDatCho || "Đang cập nhật"}</strong></p>
            <p>Nguồn chuyến bay:<strong>{booking.NguonDatVe || "Duffel"}</strong></p>
            <p>Mã Order Duffel:<strong>{booking.MaOrderDuffel || "Chưa có Order HOLD"}</strong></p>
            <p>Ngày đặt:<strong>{formatDateTime(booking.NgayDat)}</strong></p>
            <p>Email liên hệ:<strong>{booking.EmailLienHe || "Chưa cập nhật"}</strong></p>
            <p>Số điện thoại:<strong>{booking.SDTLienHe || "Chưa cập nhật"}</strong></p>
            <p>Trạng thái:<strong className="payment-pending">Chờ thanh toán</strong></p>
          </div>
        </section>

        <section className="payment-detail-section">
          <h2>Thông tin hành trình</h2>
          {journeys.length > 0 ? (
            journeys.map((slice, index) => (
              <div className="payment-detail-card" key={index}>
                <h3>
                  {journeys.length > 1
                    ? index === 0 ? "Chiều đi" : "Chiều về"
                    : "Hành trình"}
                </h3>
                <div className="payment-route-summary">
                  <div>
                    <strong>{slice.IATADi || "--"}</strong>
                    <p>{slice.TenSanBayDi || "Chưa cập nhật"}</p>
                    <small>{formatDateTime(slice.GioKhoiHanh)}</small>
                  </div>
                  <span className="payment-route-arrow">→</span>
                  <div>
                    <strong>{slice.IATADen || "--"}</strong>
                    <p>{slice.TenSanBayDen || "Chưa cập nhật"}</p>
                    <small>{formatDateTime(slice.GioDen)}</small>
                  </div>
                </div>
                {Array.isArray(slice.CacChangBay) && slice.CacChangBay.map((segment, segmentIndex) => (
                  <div className="payment-segment" key={segmentIndex}>
                    <strong>Chặng {segmentIndex + 1}: {segment.TenHang || "Chưa cập nhật hãng"}</strong>
                    <p>Số hiệu chuyến bay: {segment.SoHieuChuyenBay || "Chưa cập nhật"}</p>
                    <p>{segment.IATADi || "--"} → {segment.IATADen || "--"}</p>
                  </div>
                ))}
              </div>
            ))
          ) : (
            <p>Chưa có dữ liệu chi tiết hành trình trong bản sao.</p>
          )}
        </section>

        <section className="payment-detail-section">
          <h2>Thông tin hành khách</h2>
          {passengers.length > 0 ? passengers.map((passenger, index) => (
            <div className="payment-passenger" key={passenger.MaHanhKhach || index}>
              <strong>Hành khách {index + 1}: {passenger.HoTen}</strong>
              <p>Ngày sinh: {formatDate(passenger.NgaySinh)}</p>
              <p>Giới tính: {passenger.GioiTinh || "Chưa cập nhật"}</p>
              <p>Quốc tịch: {passenger.QuocTich || "Chưa cập nhật"}</p>
            </div>
          )) : <p>Chưa có dữ liệu hành khách.</p>}
        </section>

        <section className="payment-detail-section">
          <h2>Chi tiết thanh toán</h2>
          <div className="payment-price-card">
            {originalPrice.GiaGoc != null && (
              <p>Giá gốc:<strong>{formatMoney(originalPrice.GiaGoc, originalPrice.TienTeGoc || "GBP")}</strong></p>
            )}
            {originalPrice.TyGia != null && (
              <p>Tỷ giá quy đổi:<strong>{Number(originalPrice.TyGia).toLocaleString("vi-VN")}</strong></p>
            )}
            <div className="payment-total">
              <span>Tổng tiền cần thanh toán</span>
              <strong>{formatMoney(booking.TongTien, booking.TienTe || "VND")}</strong>
            </div>
          </div>
        </section>

        {!hasDuffelOrder && (
          <div className="payment-notice" role="status">
            <strong>Đơn được lưu bằng bản sao chuyến bay</strong>
            <p>
              Duffel chưa xác nhận giữ chỗ và đơn chưa có Order của hãng. Thanh toán này ghi nhận khoản tiền cho yêu cầu đặt vé tại DVMB Air; không đồng nghĩa hãng đã giữ chỗ hoặc vé điện tử đã được phát hành. Đơn cần được DVMB Air xác nhận tiếp.
            </p>
          </div>
        )}

        {hasDuffelOrder && (
          <div className="payment-notice">
            <strong>Đơn có Order Duffel</strong>
            <p>Đơn đã có mã Order từ Duffel. Vé điện tử chỉ được phát hành sau khi hoàn tất quy trình xác nhận.</p>
          </div>
        )}

        <section className="payment-operation">
          <h2>Thanh toán SePay QR</h2>
          <p>Đơn đặt vé #{booking.MaDatVe} · {formatMoney(booking.TongTien, booking.TienTe || "VND")}</p>

          {!paymentRequest && (
            <button
              type="button"
              className="payment-confirm-button"
              onClick={handlePayment}
              disabled={paymentLoading}
            >
              {paymentLoading ? "Đang tạo mã QR..." : "Tạo mã QR thanh toán"}
            </button>
          )}

          {paymentError && <p className="payment-error" role="alert">{paymentError}</p>}

          {paymentRequest && (
            <div className="payment-qr-section">
              <p><strong>Mã thanh toán:</strong> {paymentRequest.payment_code}</p>
              <p><strong>Số tiền:</strong> {formatMoney(paymentRequest.expected_amount, "VND")}</p>
              <p><strong>Ngân hàng:</strong> {paymentRequest.bank_code}</p>
              <p><strong>Số tài khoản:</strong> {paymentRequest.account_number}</p>
              {paymentRequest.account_holder && <p><strong>Chủ tài khoản:</strong> {paymentRequest.account_holder}</p>}
              {paymentRequest.qr_url && (
                <img
                  src={paymentRequest.qr_url}
                  alt="Mã QR thanh toán SePay"
                  className="payment-qr-image"
                  style={{ display: "block", width: "min(100%, 320px)", height: "auto", margin: "16px auto" }}
                />
              )}
              <p><strong>Trạng thái giao dịch:</strong> {paymentStatusText(currentPaymentStatus)}</p>
              {paymentRequest.expires_at && <p><strong>Hạn thanh toán:</strong> {formatDateTime(paymentRequest.expires_at)}</p>}
              {currentPaymentStatus === "expired" && (
                <button type="button" className="payment-confirm-button" onClick={handlePayment} disabled={paymentLoading}>
                  {paymentLoading ? "Đang tạo lại mã..." : "Tạo mã QR mới"}
                </button>
              )}
              {currentPaymentStatus === "detected" && (
                <p role="status">SePay đã ghi nhận giao dịch. Đơn đang chờ DVMB Air xác nhận thanh toán.</p>
              )}
              {currentPaymentStatus === "confirmed" && (
                <p role="status">Thanh toán đã được DVMB Air xác nhận. Đơn tiếp tục ở bước chờ xác nhận đặt vé.</p>
              )}
            </div>
          )}

          <button type="button" className="payment-cancel-button" onClick={handleCancelBooking}>
            Hủy thao tác thanh toán
          </button>
          {actionNotice && <p className="payment-operation-notice" role="status">{actionNotice}</p>}
        </section>

        <div className="payment-actions">
          <button type="button" onClick={() => navigate("/user/bookings")}>Xem lịch sử đặt vé</button>
          <button type="button" className="payment-secondary" onClick={() => navigate("/user/dashboard")}>Về trang tài khoản</button>
        </div>
      </section>
    </main>
  );
}
