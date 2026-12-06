import { useCallback, useEffect, useState } from "react";
import "./SepayPaymentReview.css";

const API = (
  import.meta.env.VITE_API_BASE_URL || "http://127.0.0.1:8000"
).replace(/\/+$/, "");

const money = (value) => new Intl.NumberFormat("vi-VN", {
  style: "currency",
  currency: "VND",
  maximumFractionDigits: 0,
}).format(Number(value || 0));

const readJson = async (response) => {
  const data = await response.json().catch(() => ({}));
  if (!response.ok || data.success === false) {
    throw new Error(data.message || `Yêu cầu thất bại (HTTP ${response.status}).`);
  }
  return data;
};

const paymentStatusLabel = (status) => ({
  pending: "Chờ chuyển khoản",
  detected: "Chờ Admin xác nhận",
  confirmed: "Đã thanh toán",
  expired: "Hết hạn",
  rejected: "Bị từ chối",
}[status] || status || "Chưa cập nhật");

const matchStatusLabel = (status) => ({
  matched: "Giao dịch đã khớp",
  confirmed: "Đã đối soát",
  unmatched: "Chưa khớp giao dịch",
}[status] || status || "Chưa có giao dịch");

const bookingStatusLabel = (status) => ({
  ChoThanhToan: "Chờ thanh toán",
  ChoXacNhan: "Chờ xác nhận vé",
  DaXacNhan: "Đã xác nhận vé",
  DaHuy: "Đã hủy",
}[status] || status || "—");

export default function SepayPaymentReview() {
  const [items, setItems] = useState([]);
  const [pagination, setPagination] = useState({});
  const [status, setStatus] = useState("");
  const [search, setSearch] = useState("");
  const [page, setPage] = useState(1);
  const [loading, setLoading] = useState(false);
  const [busyId, setBusyId] = useState(null);
  const [error, setError] = useState("");
  const [notice, setNotice] = useState("");

  const load = useCallback(async () => {
    const token = sessionStorage.getItem("admin_token") || "";
    if (!token) {
      setError("Phiên Admin không tồn tại. Vui lòng đăng nhập lại.");
      return;
    }

    setLoading(true);
    setError("");
    try {
      const params = new URLSearchParams({ page: String(page) });
      if (status) params.set("status", status);
      if (search.trim()) params.set("search", search.trim());
      const response = await fetch(`${API}/api/admin/sepay-payments?${params}`, {
        headers: { Accept: "application/json", Authorization: `Bearer ${token}` },
      });
      const data = await readJson(response);
      setItems(Array.isArray(data.data) ? data.data : []);
      setPagination(data.pagination || {});
    } catch (err) {
      setError(err.message || "Không thể tải giao dịch SePay.");
    } finally {
      setLoading(false);
    }
  }, [page, status, search]);

  useEffect(() => { load(); }, [load]);

  const confirm = async (eventId) => {
    const ok = window.confirm("Xác nhận đã kiểm tra và nhận đủ tiền vào tài khoản DVMB Air?");
    if (!ok) return;

    const token = sessionStorage.getItem("admin_token") || "";
    setBusyId(eventId);
    setError("");
    setNotice("");
    try {
      const response = await fetch(`${API}/api/admin/sepay-payments/${eventId}/confirm`, {
        method: "POST",
        headers: {
          Accept: "application/json",
          "Content-Type": "application/json",
          Authorization: `Bearer ${token}`,
        },
        body: JSON.stringify({}),
      });
      const data = await readJson(response);
      setNotice(data.message || "Đã xác nhận giao dịch.");
      await load();
    } catch (err) {
      setError(err.message || "Không thể xác nhận giao dịch.");
    } finally {
      setBusyId(null);
    }
  };

  return (
    <main className="sepay-admin-page">
      <header className="sepay-admin-heading">
        <div>
          <span>DVMB AIR / ADMIN</span>
          <h1>Đối soát thanh toán SePay</h1>
          <p>Webhook ghi nhận giao dịch; Admin xác nhận sau khi đối chiếu thực tế.</p>
        </div>
        <button type="button" onClick={load} disabled={loading}>{loading ? "Đang tải..." : "Làm mới"}</button>
      </header>

      <section className="sepay-admin-filters">
        <input value={search} onChange={(e) => { setSearch(e.target.value); setPage(1); }} placeholder="Tìm mã DVMB, mã giao dịch, mã đặt chỗ..." />
        <select value={status} onChange={(e) => { setStatus(e.target.value); setPage(1); }}>
          <option value="">Tất cả trạng thái</option>
          <option value="pending">Chờ chuyển khoản</option>
          <option value="detected">Chờ Admin xác nhận</option>
          <option value="confirmed">Đã xác nhận</option>
          <option value="expired">Hết hạn</option>
        </select>
      </section>

      {error && <div className="sepay-admin-alert error">{error}</div>}
      {notice && <div className="sepay-admin-alert success">{notice}</div>}

      <section className="sepay-admin-table-card">
        <div className="sepay-admin-table-head">
          <h2>Yêu cầu và giao dịch nhận được</h2>
          <span>{pagination.total ?? items.length} bản ghi</span>
        </div>
        <div className="sepay-admin-table-wrap">
          <table>
            <thead>
              <tr>
                <th>Mã thanh toán</th>
                <th>Đơn đặt vé</th>
                <th>Khách hàng</th>
                <th>Số tiền yêu cầu</th>
                <th>Tiền SePay báo</th>
                <th>Mã ngân hàng</th>
                <th>Đối soát</th>
                <th>Thao tác</th>
              </tr>
            </thead>
            <tbody>
              {!loading && items.length === 0 && <tr><td colSpan="8" className="empty">Chưa có yêu cầu thanh toán SePay.</td></tr>}
              {items.map((item) => {
                const canConfirm = item.webhook_event_id && item.match_status === "matched" && item.payment_status === "detected";
                return (
                  <tr key={`${item.payment_request_id}-${item.webhook_event_id || "none"}`}>
                    <td><strong>{item.payment_code}</strong><small>SePay #{item.sepay_transaction_id || "Chưa nhận"}</small></td>
                    <td>{item.MaDatCho || `#${item.booking_id}`}<small>{bookingStatusLabel(item.booking_status)}</small></td>
                    <td>{item.customer_name || "—"}<small>{item.customer_email || ""}</small></td>
                    <td>{money(item.expected_amount)}</td>
                    <td>{item.transfer_amount == null ? "Chưa nhận" : money(item.transfer_amount)}</td>
                    <td>{item.gateway || "—"}<small>{item.account_number || ""}</small></td>
                    <td>
                      <span className={`sepay-admin-status ${item.payment_status}`}>
                        {paymentStatusLabel(item.payment_status)}
                      </span>
                      <small>{matchStatusLabel(item.match_status)}</small>
                    </td>
                    <td>
                      {canConfirm ? (
                        <button type="button" onClick={() => confirm(item.webhook_event_id)} disabled={busyId === item.webhook_event_id}>
                          {busyId === item.webhook_event_id ? "Đang xác nhận..." : "Xác nhận đã nhận tiền"}
                        </button>
                      ) : item.payment_status === "confirmed" ? (
                        <span className="sepay-admin-status confirmed">Đã thanh toán</span>
                      ) : <span className="muted">Chưa đủ điều kiện</span>}
                    </td>
                  </tr>
                );
              })}
            </tbody>
          </table>
        </div>
        <footer className="sepay-admin-pagination">
          <span>Trang {pagination.current_page || page} / {pagination.last_page || 1}</span>
          <div>
            <button type="button" disabled={page <= 1 || loading} onClick={() => setPage((value) => value - 1)}>Trước</button>
            <button type="button" disabled={loading || !pagination.last_page || page >= pagination.last_page} onClick={() => setPage((value) => value + 1)}>Sau</button>
          </div>
        </footer>
      </section>

      <p className="sepay-admin-footnote">Xác nhận SePay chỉ cập nhật trạng thái tiền nhận vào DVMB Air: đơn sẽ chuyển sang “Chờ xác nhận”. Việc thanh toán cho Duffel và phát hành vé là bước riêng, không tự động thực hiện ở đây.</p>
    </main>
  );
}
