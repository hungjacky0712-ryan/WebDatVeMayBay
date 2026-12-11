import { useCallback, useEffect, useMemo, useState } from "react";
import { useLocation, useNavigate } from "react-router-dom";
import "./SepayPayment.css";

const API = (
  import.meta.env.VITE_API_BASE_URL || "http://127.0.0.1:8000"
).replace(/\/+$/, "");

const TERMINAL_STATUSES = new Set([
  "confirmed",
  "expired",
  "rejected",
]);

function money(value) {
  const amount = Number(value);
  if (!Number.isFinite(amount)) return "—";

  return new Intl.NumberFormat("vi-VN", {
    style: "currency",
    currency: "VND",
    maximumFractionDigits: 0,
  }).format(amount);
}

function dateTime(value) {
  if (!value) return "—";
  const parsed = new Date(value);
  return Number.isNaN(parsed.getTime())
    ? String(value)
    : parsed.toLocaleString("vi-VN");
}

async function readJson(response) {
  const data = await response.json().catch(() => ({}));
  if (!response.ok || data.success === false) {
    const error = new Error(
      data.message || `Yêu cầu thất bại (HTTP ${response.status}).`
    );
    error.status = response.status;
    error.payload = data;
    throw error;
  }
  return data;
}

export default function SepayPayment() {
  const location = useLocation();
  const navigate = useNavigate();
  const token = sessionStorage.getItem("customer_token") || "";

  const bookingId = useMemo(() => {
    const value =
      location.state?.booking?.MaDatVe ??
      location.state?.MaDatVe ??
      new URLSearchParams(location.search).get("bookingId");
    return value ? String(value) : "";
  }, [location.state, location.search]);

  const [payment, setPayment] = useState(null);
  const [loading, setLoading] = useState(true);
  const [error, setError] = useState("");
  const [copied, setCopied] = useState(false);
  const [refreshing, setRefreshing] = useState(false);

  const redirectToLogin = useCallback(() => {
    sessionStorage.removeItem("customer_token");
    sessionStorage.removeItem("customer_user");
    navigate("/login", {
      replace: true,
      state: { from: `${location.pathname}${location.search}` },
    });
  }, [navigate, location.pathname, location.search]);

  const loadPayment = useCallback(async (create = false) => {
    if (!token) {
      redirectToLogin();
      return;
    }

    if (!bookingId) {
      setError("Không tìm thấy mã đơn đặt vé cần thanh toán.");
      setLoading(false);
      setRefreshing(false);
      return;
    }

    if (!create && !payment?.id) {
      setLoading(false);
      setRefreshing(false);
      return;
    }

    try {
      const response = await fetch(
        create
          ? `${API}/api/user/payments/sepay`
          : `${API}/api/user/payments/sepay/${payment.id}`,
        {
          method: create ? "POST" : "GET",
          headers: {
            Accept: "application/json",
            Authorization: `Bearer ${token}`,
            ...(create ? { "Content-Type": "application/json" } : {}),
          },
          ...(create
            ? { body: JSON.stringify({ booking_id: Number(bookingId) }) }
            : {}),
        }
      );

      const result = await readJson(response);
      if (result.data) setPayment(result.data);
      setError("");
    } catch (err) {
      if (
        err.status === 401 ||
        String(err.message || "").trim().toLowerCase() === "unauthenticated."
      ) {
        redirectToLogin();
        return;
      }

      setError(err.message || "Không thể tải thông tin thanh toán.");
    } finally {
      setLoading(false);
      setRefreshing(false);
    }
  }, [token, bookingId, payment?.id, redirectToLogin]);

  // POST tạo yêu cầu thanh toán chỉ một lần khi mở trang.
  // Backend phải trả lại yêu cầu đang hoạt động nếu khách tải lại trang.
  useEffect(() => {
    loadPayment(true);
    // eslint-disable-next-line react-hooks/exhaustive-deps
  }, []);

  // Chỉ polling các trạng thái chưa kết thúc.
  // Không tiếp tục gọi API khi đã xác nhận, hết hạn hoặc bị từ chối.
  useEffect(() => {
    if (!payment?.id || TERMINAL_STATUSES.has(payment.status)) {
      return undefined;
    }

    const timer = window.setInterval(() => {
      loadPayment(false);
    }, 5000);

    return () => window.clearInterval(timer);
  }, [payment?.id, payment?.status, loadPayment]);

  async function copyCode() {
    if (!payment?.payment_code) return;

    try {
      await navigator.clipboard.writeText(payment.payment_code);
      setCopied(true);
      window.setTimeout(() => setCopied(false), 1800);
    } catch {
      setError(
        "Trình duyệt không cho phép sao chép tự động. Hãy chọn và sao chép mã chuyển khoản."
      );
    }
  }

  function refreshNow() {
    if (!payment?.id || TERMINAL_STATUSES.has(payment.status)) return;
    setRefreshing(true);
    loadPayment(false);
  }

  return (
    <main className="sepay-customer-page">
      <header className="sepay-customer-heading">
        <span>DVMB AIR / THANH TOÁN</span>
        <h1>
          {payment?.status === "confirmed"
            ? "Biên nhận thanh toán"
            : "Thanh toán chuyển khoản SePay"}
        </h1>
        <p>
          {payment?.status === "confirmed"
            ? "Giao dịch đã được DVMB Air xác nhận."
            : "Quét mã QR hoặc dùng thông tin chuyển khoản bên dưới."}
        </p>
      </header>

      {loading && (
        <section className="sepay-card">
          Đang tải thông tin thanh toán...
        </section>
      )}

      {error && (
        <section className="sepay-alert sepay-alert-error" role="alert">
          {error}
          <div className="sepay-actions">
            <button
              type="button"
              onClick={() => navigate("/user/bookings")}
            >
              Mở lịch sử đặt vé
            </button>
          </div>
        </section>
      )}

      {!loading && !error && !bookingId && (
        <section className="sepay-card">
          <h2>Không tìm thấy đơn cần thanh toán</h2>
          <p>Hãy mở thanh toán từ một đơn trong lịch sử đặt vé.</p>
          <button type="button" onClick={() => navigate("/user/bookings")}>
            Mở lịch sử đặt vé
          </button>
        </section>
      )}

      {!loading && payment?.status === "confirmed" && (
        <section className="sepay-card sepay-receipt-card">
          <div className="sepay-receipt-heading">
            <span className="sepay-receipt-check">✓</span>
            <div>
              <h2>Biên nhận thanh toán</h2>
              <strong>ĐÃ THANH TOÁN</strong>
            </div>
          </div>

          <p className="sepay-receipt-description">
            DVMB Air đã xác nhận khoản tiền chuyển vào tài khoản.
          </p>

          <dl className="sepay-receipt-details">
            <dt>Mã đơn đặt vé</dt>
            <dd>#{payment.booking_id}</dd>

            <dt>Mã thanh toán</dt>
            <dd>{payment.payment_code || "—"}</dd>

            <dt>Số tiền đã thanh toán</dt>
            <dd>
              {money(
                payment.payment_record?.SoTien ??
                payment.latest_event?.transfer_amount ??
                payment.expected_amount
              )}
            </dd>

            <dt>Phương thức</dt>
            <dd>{payment.payment_record?.PhuongThuc || "SePay QR"}</dd>

            <dt>Mã giao dịch</dt>
            <dd>
              {payment.payment_record?.MaGiaoDich ||
                payment.latest_event?.sepay_transaction_id ||
                "—"}
            </dd>

            <dt>Thời gian xác nhận</dt>
            <dd>
              {dateTime(
                payment.payment_record?.NgayThanhToan ||
                payment.confirmed_at ||
                payment.latest_event?.transaction_date
              )}
            </dd>

            <dt>Trạng thái thanh toán</dt>
            <dd className="sepay-receipt-paid">Đã thanh toán</dd>

            <dt>Trạng thái đặt vé</dt>
            <dd>Chờ xử lý / xác nhận với hãng</dd>
          </dl>

          <div className="sepay-alert sepay-alert-success">
            Biên nhận xác nhận DVMB Air đã ghi nhận khoản tiền.
            Đây chưa phải vé điện tử và không chứng minh hãng đã giữ chỗ
            hoặc phát hành vé.
          </div>

          <div className="sepay-actions">
            <button type="button" onClick={() => navigate("/user/bookings")}>
              Quay lại lịch sử đặt vé
            </button>
            <button
              type="button"
              className="sepay-secondary"
              onClick={() => navigate("/user/dashboard")}
            >
              Về tài khoản
            </button>
          </div>
        </section>
      )}

      {!loading && payment && payment.status !== "confirmed" && (
        <section className="sepay-layout">
          <div className="sepay-card sepay-qr-card">
            <div className="sepay-amount-label">Số tiền cần chuyển</div>
            <div className="sepay-amount">
              {money(payment.expected_amount)}
            </div>

            {payment.qr_url && (
              <div className="sepay-qr-frame">
                <img
                  src={payment.qr_url}
                  alt="Mã QR chuyển khoản DVMB Air"
                />
              </div>
            )}

            <p className="sepay-qr-caption">
              Dùng chức năng quét QR trong ứng dụng ngân hàng.
            </p>

            <div className={`sepay-status sepay-status-${payment.status}`}>
              {payment.status === "detected" &&
                "SePay đã ghi nhận — chờ Admin xác nhận"}
              {payment.status === "pending" && "Đang chờ chuyển khoản"}
              {payment.status === "expired" && "Yêu cầu thanh toán đã hết hạn"}
              {payment.status === "rejected" && "Yêu cầu thanh toán bị từ chối"}
            </div>
          </div>

          <div className="sepay-card sepay-transfer-card">
            <h2>Thông tin chuyển khoản</h2>
            <dl>
              <dt>Đơn đặt vé</dt>
              <dd>#{payment.booking_id}</dd>

              <dt>Ngân hàng</dt>
              <dd>{payment.bank_code}</dd>

              <dt>Số tài khoản</dt>
              <dd>{payment.account_number}</dd>

              <dt>Chủ tài khoản</dt>
              <dd>{payment.account_holder || "Theo thông tin QR"}</dd>

              <dt>Nội dung chuyển khoản bắt buộc</dt>
              <dd className="sepay-code-row">
                <strong>{payment.payment_code}</strong>
                <button type="button" onClick={copyCode}>
                  {copied ? "Đã sao chép" : "Sao chép"}
                </button>
              </dd>

              <dt>Hạn thanh toán</dt>
              <dd>{dateTime(payment.expires_at)}</dd>
            </dl>

            {payment.status === "detected" && (
              <div className="sepay-alert sepay-alert-info">
                SePay đã gửi giao dịch phù hợp. Vui lòng chờ Admin đối soát
                và xác nhận.
              </div>
            )}

            {payment.status === "expired" && (
              <div className="sepay-alert sepay-alert-error">
                Mã thanh toán đã hết hạn. Hãy quay lại lịch sử đặt vé
                để kiểm tra trạng thái đơn trước khi tạo yêu cầu mới.
              </div>
            )}

            {payment.status === "rejected" && (
              <div className="sepay-alert sepay-alert-error">
                Yêu cầu thanh toán bị từ chối. Không tiếp tục chuyển khoản
                theo mã này. Vui lòng kiểm tra đơn trong lịch sử đặt vé.
              </div>
            )}

            {payment.status === "pending" && (
              <div className="sepay-alert sepay-alert-info">
                Chỉ chuyển đúng số tiền và nội dung mã ở trên.
                Trang tự kiểm tra trạng thái mỗi 5 giây.
              </div>
            )}

            <div className="sepay-actions">
              {["pending", "detected"].includes(payment.status) && (
                <button
                  type="button"
                  onClick={refreshNow}
                  disabled={refreshing || loading}
                >
                  {refreshing ? "Đang kiểm tra..." : "Kiểm tra trạng thái"}
                </button>
              )}
              <button
                type="button"
                className="sepay-secondary"
                onClick={() => navigate("/user/bookings")}
              >
                Lịch sử đặt vé
              </button>
            </div>
          </div>
        </section>
      )}
    </main>
  );
}
