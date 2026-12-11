import { useCallback, useEffect, useMemo, useState } from "react";
import { useLocation, useNavigate } from "react-router-dom";
import "./SepayPayment.css";

const API = (
  import.meta.env.VITE_API_BASE_URL || "http://127.0.0.1:8000"
).replace(/\/+$/, "");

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
    const error = new Error(data.message || `Yêu cầu thất bại (HTTP ${response.status}).`);
    error.status = response.status;
    throw error;
  }
  return data;
}

export default function SepayPayment() {
  const location = useLocation();
  const navigate = useNavigate();
  const token = sessionStorage.getItem("customer_token") || "";
  const bookingId = useMemo(() => (
    location.state?.booking?.MaDatVe ??
    location.state?.MaDatVe ??
    new URLSearchParams(location.search).get("bookingId")
  ), [location.state, location.search]);

  const [payment, setPayment] = useState(null);
  const [loading, setLoading] = useState(true);
  const [error, setError] = useState("");
  const [copied, setCopied] = useState(false);
  const [refreshing, setRefreshing] = useState(false);

  const loadPayment = useCallback(async (create = false) => {
    if (!token) {
      navigate("/login", {
        replace: true,
        state: { from: location.pathname + location.search },
      });
      return;
    }

    if (!bookingId) {
      setError("");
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
        create ? `${API}/api/user/payments/sepay` : `${API}/api/user/payments/sepay/${payment?.id}`,
        {
          method: create ? "POST" : "GET",
          headers: {
            Accept: "application/json",
            Authorization: `Bearer ${token}`,
            ...(create ? { "Content-Type": "application/json" } : {}),
          },
          ...(create ? { body: JSON.stringify({ booking_id: Number(bookingId) }) } : {}),
        }
      );
      const result = await readJson(response);
      if (result.data) setPayment(result.data);
      setError("");
    } catch (err) {
      if (err.status === 401 || String(err.message || "").trim().toLowerCase() === "unauthenticated.") {
        sessionStorage.removeItem("customer_token");
        sessionStorage.removeItem("customer_user");
        navigate("/login", {
          replace: true,
          state: { from: `${location.pathname}${location.search}` },
        });
        return;
      }
      setError(err.message || "Không thể tải thông tin thanh toán.");
    } finally {
      setLoading(false);
      setRefreshing(false);
    }
  }, [token, bookingId, payment?.id, navigate, location.pathname, location.search]);

  useEffect(() => {
    loadPayment(true);
    // Tạo một yêu cầu thanh toán khi mở trang; API trả lại yêu cầu đang hoạt động nếu đã tồn tại.
    // eslint-disable-next-line react-hooks/exhaustive-deps
  }, []);

  useEffect(() => {
    if (!payment?.id || payment.status === "confirmed" || payment.status === "expired") return undefined;

    const timer = window.setInterval(() => {
      loadPayment(false);
    }, 5000);

    return () => window.clearInterval(timer);
  }, [payment?.id, payment?.status, loadPayment]);

  const copyCode = async () => {
    if (!payment?.payment_code) return;
    try {
      await navigator.clipboard.writeText(payment.payment_code);
      setCopied(true);
      window.setTimeout(() => setCopied(false), 1800);
    } catch {
      setError("Trình duyệt không cho phép sao chép tự động. Hãy chọn và sao chép mã chuyển khoản.");
    }
  };

  const refreshNow = () => {
    setRefreshing(true);
    loadPayment(false);
  };

  return (
    <main className="sepay-customer-page">
      <header className="sepay-customer-heading">
        <span>DVMB AIR / THANH TOÁN</span>
        <h1>{payment?.status === "confirmed" ? "Biên nhận thanh toán" : "Thanh toán chuyển khoản SePay"}</h1>
        <p>{payment?.status === "confirmed" ? "Giao dịch đã được DVMB Air xác nhận." : "Quét mã QR hoặc dùng thông tin chuyển khoản bên dưới."}</p>
      </header>


      {loading && <section className="sepay-card">Đang tạo thông tin thanh toán...</section>}
      {error && <section className="sepay-alert sepay-alert-error" role="alert">{error}</section>}
      {!loading && payment && payment.status !== "confirmed" && (
        <section className="sepay-alert sepay-alert-info" role="status">
          Đây là yêu cầu đặt chỗ nội bộ. Giá đã được kiểm tra từ Offer Duffel tại thời điểm tạo đơn,
          nhưng hãng hàng không chưa xác nhận đặt chỗ và DVMB Air chưa giữ ghế. Thanh toán không
          đồng nghĩa với vé đã được phát hành.
        </section>
      )}
      {!loading && !bookingId && (
        <section className="sepay-card">
          <h2>Chọn đơn cần thanh toán</h2>
          <p>Trang thanh toán cần mã đơn đặt vé. Hãy mở thanh toán từ một đơn trong lịch sử đặt vé.</p>
          <button type="button" onClick={() => navigate("/user/bookings")}>Mở lịch sử đặt vé</button>
        </section>
      )}

      {!loading && payment && payment.status === "confirmed" && (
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
            Thông tin dưới đây được lấy từ bản ghi thanh toán và giao dịch SePay.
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
            <dd>Chờ xác nhận / xử lý vé</dd>
          </dl>

          <div className="sepay-alert sepay-alert-success">
            Biên nhận này chỉ xác nhận DVMB Air đã ghi nhận khoản tiền.
            Hãng hàng không chưa xác nhận đặt chỗ; DVMB Air chưa giữ ghế và đây chưa phải vé điện tử.
          </div>

          <div className="sepay-actions">
            <button
              type="button"
              onClick={() => navigate("/user/bookings")}
            >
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
            <div className="sepay-amount">{money(payment.expected_amount)}</div>
            <div className="sepay-qr-frame">
              <img src={payment.qr_url} alt="Mã QR chuyển khoản DVMB Air" />
            </div>
            <p className="sepay-qr-caption">Dùng chức năng quét QR trong ứng dụng ngân hàng.</p>
            <div className={`sepay-status sepay-status-${payment.status}`}>
              {payment.status === "confirmed" && "Admin đã xác nhận thanh toán"}
              {payment.status === "detected" && "SePay đã ghi nhận — chờ Admin xác nhận"}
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
                <button type="button" onClick={copyCode}>{copied ? "Đã sao chép" : "Sao chép"}</button>
              </dd>
              <dt>Hạn thanh toán</dt>
              <dd>{dateTime(payment.expires_at)}</dd>
            </dl>

            {payment.status === "confirmed" ? (
              <div className="sepay-alert sepay-alert-success">
                DVMB Air đã xác nhận đã nhận tiền. Đơn đang chờ xử lý/phát hành vé riêng; trạng thái này không có nghĩa Duffel đã phát hành vé.
              </div>
            ) : payment.status === "detected" ? (
              <div className="sepay-alert sepay-alert-info">
                SePay đã gửi giao dịch phù hợp. Vui lòng chờ Admin đối soát và xác nhận.
              </div>
            ) : payment.status === "expired" ? (
              <div className="sepay-alert sepay-alert-error">
                Mã thanh toán đã hết hạn. Vui lòng quay lại lịch sử đặt vé để kiểm tra đơn trước khi tạo yêu cầu mới.
              </div>
            ) : (
              <div className="sepay-alert sepay-alert-info">
                Chỉ chuyển đúng số tiền và nội dung mã ở trên. Trang sẽ tự kiểm tra trạng thái mỗi 5 giây.
              </div>
            )}

            <div className="sepay-actions">
              <button type="button" onClick={refreshNow} disabled={refreshing || loading}>
                {refreshing ? "Đang kiểm tra..." : "Kiểm tra trạng thái"}
              </button>
              <button type="button" className="sepay-secondary" onClick={() => navigate("/user/bookings")}>
                Lịch sử đặt vé
              </button>
            </div>
          </div>
        </section>
      )}
    </main>
  );
}
