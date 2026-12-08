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
    throw new Error(
      data.message || `Yêu cầu thất bại (HTTP ${response.status}).`
    );
  }

  return data;
};

const paymentStatusLabel = (status) => ({
  pending: "Chờ chuyển khoản",
  detected: "Chờ Admin xác nhận",
  confirmed: "Đã thanh toán",
  expired: "Hết hạn",
  rejected: "Bị từ chối",
  cancelled: "Đã hủy",
}[status] || status || "Chưa cập nhật");

const matchStatusLabel = (status) => ({
  matched: "Giao dịch đã khớp",
  confirmed: "Đã đối soát",
  unmatched: "Chưa khớp giao dịch",
  cancellation_in_progress: "Đơn đang hủy",
  account_mismatch: "Sai tài khoản",
  amount_mismatch: "Sai số tiền",
}[status] || status || "Chưa có giao dịch");

const bookingStatusLabel = (status) => ({
  ChoThanhToan: "Chờ thanh toán",
  ChoXacNhan: "Chờ xác nhận vé",
  DaXacNhan: "Đã xác nhận vé",
  DaHuy: "Đã hủy",
}[status] || status || "—");

const refundStatusLabel = (status) => ({
  pending_review: "Chờ Admin duyệt",
  approved: "Đã duyệt, chờ chuyển tiền",
  rejected: "Đã từ chối",
  refunded: "Đã hoàn tiền",
}[status] || status || "Chưa cập nhật");

export default function SepayPaymentReview() {
  const [items, setItems] = useState([]);
  const [pagination, setPagination] = useState({});
  const [status, setStatus] = useState("");
  const [search, setSearch] = useState("");
  const [page, setPage] = useState(1);

  const [refundItems, setRefundItems] = useState([]);
  const [refundPagination, setRefundPagination] = useState({});
  const [refundStatus, setRefundStatus] = useState("");
  const [refundSearch, setRefundSearch] = useState("");
  const [refundPage, setRefundPage] = useState(1);

  const [loading, setLoading] = useState(false);
  const [refundLoading, setRefundLoading] = useState(false);
  const [busyId, setBusyId] = useState(null);
  const [busyRefundId, setBusyRefundId] = useState(null);

  const [error, setError] = useState("");
  const [notice, setNotice] = useState("");

  const token = () => sessionStorage.getItem("admin_token") || "";

  const load = useCallback(async () => {
    const adminToken = token();

    if (!adminToken) {
      setError("Phiên Admin không tồn tại. Vui lòng đăng nhập lại.");
      return;
    }

    setLoading(true);
    setError("");

    try {
      const params = new URLSearchParams({ page: String(page) });

      if (status) params.set("status", status);
      if (search.trim()) params.set("search", search.trim());

      const response = await fetch(
        `${API}/api/admin/sepay-payments?${params}`,
        {
          headers: {
            Accept: "application/json",
            Authorization: `Bearer ${adminToken}`,
          },
        }
      );

      const data = await readJson(response);

      setItems(Array.isArray(data.data) ? data.data : []);
      setPagination(data.pagination || {});
    } catch (err) {
      setError(err.message || "Không thể tải giao dịch SePay.");
    } finally {
      setLoading(false);
    }
  }, [page, status, search]);

  const loadRefunds = useCallback(async () => {
    const adminToken = token();

    if (!adminToken) {
      setError("Phiên Admin không tồn tại. Vui lòng đăng nhập lại.");
      return;
    }

    setRefundLoading(true);

    try {
      const params = new URLSearchParams({
        page: String(refundPage),
      });

      if (refundStatus) params.set("status", refundStatus);
      if (refundSearch.trim()) {
        params.set("search", refundSearch.trim());
      }

      const response = await fetch(
        `${API}/api/admin/sepay-payments/refund-requests?${params}`,
        {
          headers: {
            Accept: "application/json",
            Authorization: `Bearer ${adminToken}`,
          },
        }
      );

      const data = await readJson(response);

      setRefundItems(Array.isArray(data.data) ? data.data : []);
      setRefundPagination(data.pagination || {});
    } catch (err) {
      setError(err.message || "Không thể tải yêu cầu hoàn tiền.");
    } finally {
      setRefundLoading(false);
    }
  }, [refundPage, refundStatus, refundSearch]);

  useEffect(() => {
    load();
  }, [load]);

  useEffect(() => {
    loadRefunds();
  }, [loadRefunds]);

  const refreshAll = async () => {
    await Promise.all([load(), loadRefunds()]);
  };

  const confirm = async (eventId) => {
    const ok = window.confirm(
      "Xác nhận đã kiểm tra và nhận đủ tiền vào tài khoản DVMB Air?"
    );

    if (!ok) return;

    setBusyId(eventId);
    setError("");
    setNotice("");

    try {
      const response = await fetch(
        `${API}/api/admin/sepay-payments/${eventId}/confirm`,
        {
          method: "POST",
          headers: {
            Accept: "application/json",
            "Content-Type": "application/json",
            Authorization: `Bearer ${token()}`,
          },
          body: JSON.stringify({}),
        }
      );

      const data = await readJson(response);

      setNotice(data.message || "Đã xác nhận giao dịch.");
      await load();
    } catch (err) {
      setError(err.message || "Không thể xác nhận giao dịch.");
    } finally {
      setBusyId(null);
    }
  };

  const runRefundAction = async (id, action, payload) => {
    setBusyRefundId(id);
    setError("");
    setNotice("");

    try {
      const response = await fetch(
        `${API}/api/admin/sepay-payments/refund-requests/${id}/${action}`,
        {
          method: "POST",
          headers: {
            Accept: "application/json",
            "Content-Type": "application/json",
            Authorization: `Bearer ${token()}`,
          },
          body: JSON.stringify(payload),
        }
      );

      const data = await readJson(response);

      setNotice(data.message || "Đã cập nhật yêu cầu hoàn tiền.");
      await loadRefunds();
    } catch (err) {
      setError(err.message || "Không thể xử lý yêu cầu hoàn tiền.");
    } finally {
      setBusyRefundId(null);
    }
  };

  const approveRefund = (item) => {
    const ok = window.confirm(
      `Duyệt yêu cầu hoàn ${money(item.amount)} cho đơn ${item.MaDatCho || item.booking_id}?\n\nDuyệt yêu cầu không có nghĩa là tiền đã được chuyển.`
    );

    if (!ok) return;

    runRefundAction(item.id, "approve", {
      admin_note: "",
    });
  };

  const rejectRefund = (item) => {
    const reason = window.prompt(
      "Nhập lý do từ chối yêu cầu hoàn tiền:"
    );

    if (reason === null) return;

    if (reason.trim().length < 3) {
      setError("Lý do từ chối phải có ít nhất 3 ký tự.");
      return;
    }

    runRefundAction(item.id, "reject", {
      admin_note: reason.trim(),
    });
  };

  const markRefunded = (item) => {
    const transactionId = window.prompt(
      "Nhập mã giao dịch chuyển tiền hoàn thực tế:"
    );

    if (transactionId === null) return;

    if (!transactionId.trim()) {
      setError("Phải nhập mã giao dịch hoàn tiền.");
      return;
    }

    const ok = window.confirm(
      `Xác nhận DVMB Air đã thực sự chuyển ${money(item.amount)} cho khách?`
    );

    if (!ok) return;

    runRefundAction(item.id, "refunded", {
      refund_transaction_id: transactionId.trim(),
      admin_note: "",
    });
  };

  return (
    <main className="sepay-admin-page">
      <header className="sepay-admin-heading">
        <div>
          <span>DVMB AIR / ADMIN</span>
          <h1>Đối soát thanh toán SePay</h1>
          <p>
            Webhook ghi nhận giao dịch; Admin xác nhận sau khi đối chiếu thực tế.
          </p>
        </div>

        <button
          type="button"
          onClick={refreshAll}
          disabled={loading || refundLoading}
        >
          {loading || refundLoading ? "Đang tải..." : "Làm mới"}
        </button>
      </header>

      {error && (
        <div className="sepay-admin-alert error">{error}</div>
      )}

      {notice && (
        <div className="sepay-admin-alert success">{notice}</div>
      )}

      <section className="sepay-admin-filters">
        <input
          value={search}
          onChange={(e) => {
            setSearch(e.target.value);
            setPage(1);
          }}
          placeholder="Tìm mã DVMB, mã giao dịch, mã đặt chỗ..."
        />

        <select
          value={status}
          onChange={(e) => {
            setStatus(e.target.value);
            setPage(1);
          }}
        >
          <option value="">Tất cả trạng thái</option>
          <option value="pending">Chờ chuyển khoản</option>
          <option value="detected">Chờ Admin xác nhận</option>
          <option value="confirmed">Đã xác nhận</option>
          <option value="expired">Hết hạn</option>
          <option value="cancelled">Đã hủy</option>
        </select>
      </section>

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
              {!loading && items.length === 0 && (
                <tr>
                  <td colSpan="8" className="empty">
                    Chưa có yêu cầu thanh toán SePay.
                  </td>
                </tr>
              )}

              {items.map((item) => {
                const canConfirm =
                  item.webhook_event_id &&
                  item.match_status === "matched" &&
                  item.payment_status === "detected";

                return (
                  <tr
                    key={`${item.payment_request_id}-${item.webhook_event_id || "none"}`}
                  >
                    <td>
                      <strong>{item.payment_code}</strong>
                      <small>
                        SePay #{item.sepay_transaction_id || "Chưa nhận"}
                      </small>
                    </td>

                    <td>
                      {item.MaDatCho || `#${item.booking_id}`}
                      <small>
                        {bookingStatusLabel(item.booking_status)}
                      </small>
                    </td>

                    <td>
                      {item.customer_name || "—"}
                      <small>{item.customer_email || ""}</small>
                    </td>

                    <td>{money(item.expected_amount)}</td>

                    <td>
                      {item.transfer_amount == null
                        ? "Chưa nhận"
                        : money(item.transfer_amount)}
                    </td>

                    <td>
                      {item.gateway || "—"}
                      <small>{item.account_number || ""}</small>
                    </td>

                    <td>
                      <span
                        className={`sepay-admin-status ${item.payment_status}`}
                      >
                        {paymentStatusLabel(item.payment_status)}
                      </span>
                      <small>{matchStatusLabel(item.match_status)}</small>
                    </td>

                    <td>
                      {canConfirm ? (
                        <button
                          type="button"
                          onClick={() => confirm(item.webhook_event_id)}
                          disabled={busyId === item.webhook_event_id}
                        >
                          {busyId === item.webhook_event_id
                            ? "Đang xác nhận..."
                            : "Xác nhận đã nhận tiền"}
                        </button>
                      ) : item.payment_status === "confirmed" ? (
                        <span className="sepay-admin-status confirmed">
                          Đã thanh toán
                        </span>
                      ) : (
                        <span className="muted">Chưa đủ điều kiện</span>
                      )}
                    </td>
                  </tr>
                );
              })}
            </tbody>
          </table>
        </div>

        <footer className="sepay-admin-pagination">
          <span>
            Trang {pagination.current_page || page} / {pagination.last_page || 1}
          </span>

          <div>
            <button
              type="button"
              disabled={page <= 1 || loading}
              onClick={() => setPage((value) => value - 1)}
            >
              Trước
            </button>

            <button
              type="button"
              disabled={
                loading ||
                !pagination.last_page ||
                page >= pagination.last_page
              }
              onClick={() => setPage((value) => value + 1)}
            >
              Sau
            </button>
          </div>
        </footer>
      </section>

      <p className="sepay-admin-footnote">
        Xác nhận SePay chỉ cập nhật trạng thái tiền nhận vào DVMB Air.
        Đơn sẽ chuyển sang “Chờ xác nhận”. Việc thanh toán cho Duffel
        và phát hành vé là bước riêng.
      </p>

      <section className="sepay-admin-filters">
        <input
          value={refundSearch}
          onChange={(e) => {
            setRefundSearch(e.target.value);
            setRefundPage(1);
          }}
          placeholder="Tìm mã đặt chỗ, tên, email hoặc lý do hoàn tiền..."
        />

        <select
          value={refundStatus}
          onChange={(e) => {
            setRefundStatus(e.target.value);
            setRefundPage(1);
          }}
        >
          <option value="">Tất cả yêu cầu hoàn tiền</option>
          <option value="pending_review">Chờ Admin duyệt</option>
          <option value="approved">Đã duyệt, chờ chuyển tiền</option>
          <option value="rejected">Đã từ chối</option>
          <option value="refunded">Đã hoàn tiền</option>
        </select>
      </section>

      <section className="sepay-admin-table-card">
        <div className="sepay-admin-table-head">
          <h2>Quản lý yêu cầu hoàn tiền</h2>
          <span>
            {refundPagination.total ?? refundItems.length} yêu cầu
          </span>
        </div>

        <div className="sepay-admin-table-wrap">
          <table>
            <thead>
              <tr>
                <th>Mã yêu cầu</th>
                <th>Đơn đặt vé</th>
                <th>Khách hàng</th>
                <th>Số tiền hoàn</th>
                <th>Lý do</th>
                <th>Trạng thái</th>
                <th>Giao dịch hoàn</th>
                <th>Thao tác</th>
              </tr>
            </thead>

            <tbody>
              {!refundLoading && refundItems.length === 0 && (
                <tr>
                  <td colSpan="8" className="empty">
                    Chưa có yêu cầu hoàn tiền.
                  </td>
                </tr>
              )}

              {refundItems.map((item) => (
                <tr key={item.id}>
                  <td>
                    <strong>#{item.id}</strong>
                    <small>
                      {item.requested_at
                        ? new Date(item.requested_at).toLocaleString("vi-VN")
                        : ""}
                    </small>
                  </td>

                  <td>
                    {item.MaDatCho || `#${item.booking_id}`}
                    <small>
                      {bookingStatusLabel(item.booking_status)}
                    </small>
                  </td>

                  <td>
                    {item.customer_name || "—"}
                    <small>{item.customer_email || ""}</small>
                  </td>

                  <td>{money(item.amount)}</td>

                  <td>{item.reason || "—"}</td>

                  <td>
                    <span
                      className={`sepay-admin-status ${item.status}`}
                    >
                      {refundStatusLabel(item.status)}
                    </span>
                  </td>

                  <td>
                    {item.refund_transaction_id || "Chưa hoàn"}
                  </td>

                  <td>
                    {item.status === "pending_review" ? (
                      <>
                        <button
                          type="button"
                          disabled={busyRefundId === item.id}
                          onClick={() => approveRefund(item)}
                        >
                          Duyệt
                        </button>

                        <button
                          type="button"
                          disabled={busyRefundId === item.id}
                          onClick={() => rejectRefund(item)}
                        >
                          Từ chối
                        </button>
                      </>
                    ) : item.status === "approved" ? (
                      <button
                        type="button"
                        disabled={busyRefundId === item.id}
                        onClick={() => markRefunded(item)}
                      >
                        {busyRefundId === item.id
                          ? "Đang cập nhật..."
                          : "Xác nhận đã chuyển tiền"}
                      </button>
                    ) : item.status === "refunded" ? (
                      <span className="sepay-admin-status confirmed">
                        Đã hoàn tất
                      </span>
                    ) : (
                      <span className="muted">Đã xử lý</span>
                    )}
                  </td>
                </tr>
              ))}
            </tbody>
          </table>
        </div>

        <footer className="sepay-admin-pagination">
          <span>
            Trang {refundPagination.current_page || refundPage} / {refundPagination.last_page || 1}
          </span>

          <div>
            <button
              type="button"
              disabled={refundPage <= 1 || refundLoading}
              onClick={() => setRefundPage((value) => value - 1)}
            >
              Trước
            </button>

            <button
              type="button"
              disabled={
                refundLoading ||
                !refundPagination.last_page ||
                refundPage >= refundPagination.last_page
              }
              onClick={() => setRefundPage((value) => value + 1)}
            >
              Sau
            </button>
          </div>
        </footer>
      </section>

      <p className="sepay-admin-footnote">
        Duyệt yêu cầu chỉ là chấp thuận hoàn tiền, không phải giao dịch chuyển tiền.
        Admin chỉ xác nhận “Đã hoàn tiền” sau khi tiền đã được chuyển thực tế
        và có mã giao dịch đối chiếu.
      </p>
    </main>
  );
}