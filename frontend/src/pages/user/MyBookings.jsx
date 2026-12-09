import { useCallback, useEffect, useState } from "react";
import { useLocation, useNavigate } from "react-router-dom";
import "./MyBookings.css";

const API = (
  import.meta.env.VITE_API_BASE_URL || "http://127.0.0.1:8000"
).replace(/\/+$/, "");

const money = (value, currency = "VND") =>
  new Intl.NumberFormat("vi-VN", {
    style: "currency",
    currency: currency || "VND",
    maximumFractionDigits: 0,
  }).format(Number(value || 0));

const formatDate = (value) => {
  if (!value) return "—";

  const date = new Date(value);

  return Number.isNaN(date.getTime())
    ? value
    : date.toLocaleString("vi-VN");
};

const getToken = () => sessionStorage.getItem("customer_token") || "";

const requestJson = async (path, options = {}) => {
  const token = getToken();

  const response = await fetch(`${API}${path}`, {
    ...options,
    headers: {
      Accept: "application/json",
      Authorization: `Bearer ${token}`,
      ...(options.headers || {}),
    },
  });

  const result = await response.json().catch(() => ({}));

  if (!response.ok || result.success === false) {
    const error = new Error(
      result.message || `Yêu cầu thất bại (HTTP ${response.status}).`
    );
    error.status = response.status;
    throw error;
  }

  return result;
};

const cancellationLabel = (status) => ({
  quoting: "Đang tạo báo giá hủy",
  quoted: "Đang chờ xác nhận hủy",
  confirming: "Đang xác nhận hủy",
  confirmed: "Đã hủy",
  expired: "Báo giá hủy đã hết hạn",
  failed: "Tạo báo giá hủy thất bại",
}[status] || "");

const refundLabel = (status) => ({
  pending_review: "Chờ Admin duyệt",
  approved: "Đã duyệt, chờ chuyển tiền",
  rejected: "Yêu cầu bị từ chối",
  refunded: "Đã hoàn tiền",
}[status] || "");

const bookingStatusLabel = (item) => {
  if (item.CancellationStatus === "confirmed") {
    return "Đã hủy";
  }

  return ({
    ChoThanhToan: "Chờ thanh toán",
    ChoXacNhan: "Chờ xác nhận vé",
    DaXacNhan: "Đã xác nhận vé",
    DaHuy: "Đã hủy",
  }[item.TrangThai] || item.TrangThai || "Đang xử lý");
};

export default function MyBookings() {
  const navigate = useNavigate();
  const location = useLocation();

  const handleAuthenticationError = useCallback((error) => {
    if (
      error?.status !== 401 &&
      String(error?.message || "").trim().toLowerCase() !== "unauthenticated."
    ) {
      return false;
    }

    sessionStorage.removeItem("customer_token");
    sessionStorage.removeItem("customer_user");
    navigate("/login", {
      replace: true,
      state: { from: `${location.pathname}${location.search}` },
    });
    return true;
  }, [navigate, location.pathname, location.search]);

  const [bookings, setBookings] = useState([]);
  const [loading, setLoading] = useState(true);
  const [error, setError] = useState("");
  const [notice, setNotice] = useState("");
  const [busyAction, setBusyAction] = useState("");
  const [quotes, setQuotes] = useState({});
  const [reloadKey, setReloadKey] = useState(0);

  useEffect(() => {
    let cancelled = false;
    let inFlight = false;
    let firstLoad = true;

    const token = getToken();

    if (!token) {
      navigate("/login", {
        replace: true,
        state: { from: `${location.pathname}${location.search}` },
      });
      setLoading(false);
      return undefined;
    }

    const loadBookings = async () => {
      if (inFlight) return;

      inFlight = true;

      if (firstLoad) {
        setLoading(true);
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
          const requestError = new Error(
            result.message || "Không tải được lịch sử đặt vé."
          );
          requestError.status = response.status;
          throw requestError;
        }

        if (!cancelled) {
          setBookings(result.data || []);
          setError("");
        }
      } catch (err) {
        if (!cancelled && !handleAuthenticationError(err)) {
          setError(err.message || "Không tải được lịch sử đặt vé.");
        }
      } finally {
        inFlight = false;

        if (!cancelled) {
          setLoading(false);
        }

        firstLoad = false;
      }
    };

    loadBookings();

    const timer = window.setInterval(loadBookings, 5000);

    return () => {
      cancelled = true;
      window.clearInterval(timer);
    };
  }, [reloadKey, handleAuthenticationError, navigate, location.pathname, location.search]);

  const refreshBookings = () => {
    setReloadKey((value) => value + 1);
  };

  const createCancellationQuote = async (item) => {
    const id = item.MaDatVe;
    const actionKey = `quote-${id}`;

    setBusyAction(actionKey);
    setError("");
    setNotice("");

    try {
      const result = await requestJson(
        `/api/user/bookings/${id}/cancel/quote`,
        {
          method: "POST",
          headers: { "Content-Type": "application/json" },
          body: JSON.stringify({}),
        }
      );

      setQuotes((previous) => ({
        ...previous,
        [id]: result.data,
      }));

      setNotice(
        result.message || "Đã tạo báo giá hủy. Vui lòng kiểm tra trước khi xác nhận."
      );

      refreshBookings();
    } catch (err) {
      if (!handleAuthenticationError(err)) {
        setError(err.message || "Không thể tạo báo giá hủy.");
      }
    } finally {
      setBusyAction("");
    }
  };

  const confirmCancellation = async (item, quote) => {
    const id = item.MaDatVe;

    const ok = window.confirm(
      "Bạn xác nhận hủy đơn đặt chỗ này?\n\nSau khi xác nhận với Duffel, thao tác hủy có thể không khôi phục được."
    );

    if (!ok) return;

    setBusyAction(`cancel-${id}`);
    setError("");
    setNotice("");

    try {
      const result = await requestJson(
        `/api/user/bookings/${id}/cancel`,
        {
          method: "POST",
          headers: { "Content-Type": "application/json" },
          body: JSON.stringify({
            cancellation_id: quote.cancellation_id,
          }),
        }
      );

      setQuotes((previous) => {
        const next = { ...previous };
        delete next[id];
        return next;
      });

      setNotice(
        result.warning
          ? `${result.message} ${result.warning}`
          : result.message || "Đã hủy đơn đặt chỗ."
      );

      refreshBookings();
    } catch (err) {
      if (!handleAuthenticationError(err)) {
        setError(err.message || "Không thể xác nhận hủy đơn.");
      }
    } finally {
      setBusyAction("");
    }
  };

  const createRefundRequest = async (item) => {
    const reason = window.prompt(
      "Nhập lý do yêu cầu hoàn tiền:"
    );

    if (reason === null) return;

    if (reason.trim().length < 5) {
      setError("Lý do hoàn tiền phải có ít nhất 5 ký tự.");
      return;
    }

    const id = item.MaDatVe;

    setBusyAction(`refund-${id}`);
    setError("");
    setNotice("");

    try {
      const result = await requestJson(
        `/api/user/bookings/${id}/refund-request`,
        {
          method: "POST",
          headers: { "Content-Type": "application/json" },
          body: JSON.stringify({ reason: reason.trim() }),
        }
      );

      setNotice(result.message || "Đã gửi yêu cầu hoàn tiền.");
      refreshBookings();
    } catch (err) {
      if (!handleAuthenticationError(err)) {
        setError(err.message || "Không thể gửi yêu cầu hoàn tiền.");
      }
    } finally {
      setBusyAction("");
    }
  };

  const downloadTicket = async (item) => {
    const id = item.MaDatVe;

    setBusyAction(`ticket-${id}`);
    setError("");
    setNotice("");

    try {
      const response = await fetch(
        `${API}/api/user/bookings/${id}/ticket`,
        {
          headers: {
            Accept: "application/pdf, application/json",
            Authorization: `Bearer ${getToken()}`,
          },
        }
      );

      if (!response.ok) {
        const result = await response.json().catch(() => ({}));
        const requestError = new Error(
          result.message || `Không thể tải vé (HTTP ${response.status}).`
        );
        requestError.status = response.status;
        throw requestError;
      }

      const blob = await response.blob();

      if (!blob.size) {
        throw new Error("Tệp PDF không có dữ liệu.");
      }

      const url = window.URL.createObjectURL(blob);
      const link = document.createElement("a");

      link.href = url;
      link.download = `DVMB-Air-${item.MaDatCho || id}.pdf`;

      document.body.appendChild(link);
      link.click();
      link.remove();

      // Không thu hồi Blob URL ngay sau click: một số trình duyệt cần thêm
      // thời gian để bắt đầu xử lý tải xuống.
      window.setTimeout(() => {
        window.URL.revokeObjectURL(url);
      }, 60_000);

      setNotice("Đã tải vé điện tử PDF.");
    } catch (err) {
      if (!handleAuthenticationError(err)) {
        setError(err.message || "Không thể tải vé điện tử.");
      }
    } finally {
      setBusyAction("");
    }
  };

  return (
    <main className="my-bookings">
      <header>
        <span>DVMB AIR / KHÁCH HÀNG</span>
        <h1>Lịch sử đặt vé</h1>
        <p>Quản lý các đặt chỗ của bạn.</p>
      </header>

      {loading && <p>Đang tải dữ liệu...</p>}

      {error && (
        <p className="my-bookings-error">{error}</p>
      )}

      {notice && (
        <p className="my-bookings-notice">{notice}</p>
      )}

      {!loading && !error && bookings.length === 0 && (
        <p className="my-bookings-empty">
          Bạn chưa có đặt chỗ nào.
        </p>
      )}

      <section className="my-bookings-list">
        {bookings.map((item) => {
          const id = item.MaDatVe;
          const paid = item.TrangThaiThanhToan === "DaThanhToan";

          const cancellationStatus = item.CancellationStatus;
          const refundStatus = item.RefundStatus;

          const cancellationLocked = [
            "quoting",
            "quoted",
            "confirming",
            "confirmed",
          ].includes(cancellationStatus);

          const quote = quotes[id] || (
            cancellationStatus === "quoted" && item.CancellationId
              ? {
                  cancellation_id: item.CancellationId,
                  refund_amount: item.CancellationRefundAmount,
                  refund_currency: item.CancellationRefundCurrency,
                  refund_to: item.CancellationRefundTo,
                  expires_at: item.CancellationExpiresAt,
                }
              : null
          );

          const canCancel =
            item.NguonDatVe === "Duffel" &&
            Boolean(item.MaOrderDuffel) &&
            item.TrangThai === "ChoThanhToan" &&
            !paid &&
            !cancellationLocked &&
            cancellationStatus !== "confirmed";

          const canRequestRefund =
            paid &&
            !["pending_review", "approved", "refunded"].includes(refundStatus);

          const hasTickets = Number(item.SoLuongVeDienTu || 0) > 0;

          return (
            <article className="my-booking-card" key={id}>
              <div>
                <small>MÃ ĐẶT CHỖ</small>
                <strong>{item.MaDatCho || id}</strong>
              </div>

              <div>
                <small>NGÀY ĐẶT</small>
                <strong>{formatDate(item.NgayDat)}</strong>
              </div>

              <div>
                <small>TỔNG TIỀN</small>
                <strong>
                  {money(item.TongTien, item.TienTe || "VND")}
                </strong>
              </div>

              <div className="my-booking-status">
                <small>TRẠNG THÁI THANH TOÁN</small>

                <strong
                  className={
                    paid
                      ? "my-booking-paid"
                      : "my-booking-pending"
                  }
                >
                  {paid
                    ? "Đã thanh toán"
                    : item.TrangThaiThanhToan === "ChoThanhToan" ||
                      item.TrangThai === "ChoThanhToan"
                    ? "Chờ thanh toán"
                    : item.TrangThaiThanhToan || "Chưa có giao dịch"}
                </strong>

                <small>
                  Trạng thái đặt vé: {bookingStatusLabel(item)}
                </small>

                {cancellationStatus && (
                  <small className="my-booking-action-note">
                    Hủy đặt chỗ: {cancellationLabel(cancellationStatus)}
                  </small>
                )}

                {refundStatus && (
                  <small className="my-booking-action-note">
                    Hoàn tiền: {refundLabel(refundStatus)}
                  </small>
                )}
              </div>

              <div className="my-booking-actions">
                {!cancellationLocked && (
                  <button
                    type="button"
                    onClick={() =>
                      navigate(`/user/payment?bookingId=${encodeURIComponent(item.MaDatVe)}`, {
                        state: { booking: item },
                      })
                    }
                  >
                    {paid ? "Xem biên nhận" : "Xem thanh toán"}
                  </button>
                )}

                {canCancel && !quote && (
                  <button
                    type="button"
                    disabled={busyAction === `quote-${id}`}
                    onClick={() => createCancellationQuote(item)}
                  >
                    {busyAction === `quote-${id}`
                      ? "Đang tạo báo giá..."
                      : "Hủy đặt chỗ"}
                  </button>
                )}

                {quote && cancellationStatus !== "confirmed" && (
                  <div className="my-booking-quote">
                    <strong>Thông tin báo giá hủy</strong>

                    <p>
                      Số tiền hoàn theo báo giá:{" "}
                      <b>
                        {money(
                          quote.refund_amount,
                          quote.refund_currency || "VND"
                        )}
                      </b>
                    </p>

                    <p>
                      Hình thức hoàn: {quote.refund_to || "Theo thông tin Duffel"}
                    </p>

                    <p>
                      Hạn báo giá: {formatDate(quote.expires_at)}
                    </p>

                    <button
                      type="button"
                      disabled={busyAction === `cancel-${id}`}
                      onClick={() => confirmCancellation(item, quote)}
                    >
                      {busyAction === `cancel-${id}`
                        ? "Đang xác nhận hủy..."
                        : "Xác nhận hủy đặt chỗ"}
                    </button>
                  </div>
                )}

                {canRequestRefund && (
                  <button
                    type="button"
                    disabled={busyAction === `refund-${id}`}
                    onClick={() => createRefundRequest(item)}
                  >
                    {busyAction === `refund-${id}`
                      ? "Đang gửi..."
                      : "Yêu cầu hoàn tiền"}
                  </button>
                )}

                {hasTickets ? (
                  <button
                    type="button"
                    disabled={busyAction === `ticket-${id}`}
                    onClick={() => downloadTicket(item)}
                  >
                    {busyAction === `ticket-${id}`
                      ? "Đang tải PDF..."
                      : "Tải vé điện tử PDF"}
                  </button>
                ) : (
                  <small className="my-booking-action-note">
                    Vé điện tử chưa được phát hành
                  </small>
                )}
              </div>
            </article>
          );
        })}
      </section>
    </main>
  );
}