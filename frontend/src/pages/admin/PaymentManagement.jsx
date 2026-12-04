import { useCallback, useEffect, useState } from "react";
import "./PaymentManagement.css";

const API = (
  import.meta.env.VITE_API_BASE_URL || "http://127.0.0.1:8000"
).replace(/\/$/, "");

const getHeaders = () => ({
  Accept: "application/json",
  Authorization: `Bearer ${sessionStorage.getItem("admin_token") || ""}`,
});

const money = (value) => {
  const number = Number(value);

  if (!Number.isFinite(number)) return "—";

  return new Intl.NumberFormat("vi-VN", {
    style: "currency",
    currency: "VND",
    maximumFractionDigits: 0,
  }).format(number);
};

const dateTime = (value) => {
  if (!value) return "—";

  const date = new Date(value);

  return Number.isNaN(date.getTime())
    ? "—"
    : date.toLocaleString("vi-VN");
};

const readResponse = async (response) => {
  const result = await response.json().catch(() => ({}));

  if (response.status === 401) {
    throw new Error("Phiên đăng nhập đã hết hạn. Vui lòng đăng nhập Admin lại.");
  }

  if (response.status === 403) {
    throw new Error("Tài khoản không có quyền truy cập chức năng này.");
  }

  if (!response.ok) {
    throw new Error(
      result.message || `Không thể xử lý yêu cầu (HTTP ${response.status}).`
    );
  }

  return result;
};

export default function PaymentManagement() {
  const [items, setItems] = useState([]);
  const [pagination, setPagination] = useState({});
  const [search, setSearch] = useState("");
  const [status, setStatus] = useState("");
  const [method, setMethod] = useState("");
  const [page, setPage] = useState(1);

  const [detail, setDetail] = useState(null);
  const [loading, setLoading] = useState(false);
  const [detailLoading, setDetailLoading] = useState(false);
  const [error, setError] = useState("");
  const [detailError, setDetailError] = useState("");

  const loadPayments = useCallback(async () => {
    setLoading(true);
    setError("");

    try {
      const params = new URLSearchParams({
        page: String(page),
      });

      if (search.trim()) {
        params.set("search", search.trim());
      }

      if (status.trim()) {
        params.set("trangThai", status.trim());
      }

      if (method.trim()) {
        params.set("phuongThuc", method.trim());
      }

      const response = await fetch(
        `${API}/api/admin/payments?${params.toString()}`,
        { headers: getHeaders() }
      );

      const result = await readResponse(response);

      setItems(Array.isArray(result.data) ? result.data : []);
      setPagination(result.pagination || {});
    } catch (err) {
      setItems([]);
      setPagination({});
      setError(err.message || "Không thể tải danh sách thanh toán.");
    } finally {
      setLoading(false);
    }
  }, [page, search, status, method]);

  useEffect(() => {
    loadPayments();
  }, [loadPayments]);

  const showDetail = async (id) => {
    setDetail(null);
    setDetailError("");
    setDetailLoading(true);

    try {
      const response = await fetch(
        `${API}/api/admin/payments/${id}`,
        { headers: getHeaders() }
      );

      const result = await readResponse(response);

      if (!result.data) {
        throw new Error("API không trả về dữ liệu giao dịch.");
      }

      setDetail(result.data);
    } catch (err) {
      setDetailError(err.message || "Không thể tải chi tiết giao dịch.");
    } finally {
      setDetailLoading(false);
    }
  };

  const closeDetail = () => {
    setDetail(null);
    setDetailError("");
  };

  return (
    <main className="payment-page">
      <header className="payment-heading">
        <div>
          <span>DVMB AIR / ADMIN</span>
          <h1>Quản lý thanh toán</h1>
          <p>Theo dõi các giao dịch thanh toán gắn với đơn đặt vé.</p>
        </div>

        <button
          type="button"
          onClick={loadPayments}
          disabled={loading}
        >
          {loading ? "Đang tải..." : "↻ Làm mới"}
        </button>
      </header>

      <section className="payment-filters">
        <input
          type="text"
          value={search}
          onChange={(e) => {
            setSearch(e.target.value);
            setPage(1);
          }}
          placeholder="Tìm mã giao dịch, mã đặt chỗ, tên hoặc email..."
        />

        <input
          type="text"
          value={status}
          onChange={(e) => {
            setStatus(e.target.value);
            setPage(1);
          }}
          placeholder="Lọc theo trạng thái giao dịch..."
        />

        <input
          type="text"
          value={method}
          onChange={(e) => {
            setMethod(e.target.value);
            setPage(1);
          }}
          placeholder="Lọc theo phương thức thanh toán..."
        />
      </section>

      {error && (
        <div className="payment-error" role="alert">
          {error}
        </div>
      )}

      <section className="payment-panel">
        <div className="payment-panel-head">
          <h2>Danh sách giao dịch</h2>
          <span>
            {loading
              ? "Đang tải dữ liệu..."
              : `${pagination.total ?? items.length} giao dịch`}
          </span>
        </div>

        <div className="payment-table-wrap">
          <table className="payment-table">
            <thead>
              <tr>
                <th>Mã giao dịch</th>
                <th>Mã đặt chỗ</th>
                <th>Khách hàng</th>
                <th>Phương thức</th>
                <th>Số tiền</th>
                <th>Trạng thái</th>
                <th>Thời gian</th>
                <th>Thao tác</th>
              </tr>
            </thead>

            <tbody>
              {!loading && items.length === 0 && (
                <tr>
                  <td colSpan="8" className="payment-empty">
                    {error
                      ? "Không thể hiển thị dữ liệu."
                      : "Chưa có dữ liệu thanh toán."}
                  </td>
                </tr>
              )}

              {items.map((item) => (
                <tr key={item.MaThanhToan}>
                  <td>
                    #{item.MaThanhToan}
                    <small>
                      {item.MaGiaoDich || "Chưa có mã giao dịch"}
                    </small>
                  </td>

                  <td>
                    {item.MaDatCho || `#${item.MaDatVe}`}
                  </td>

                  <td>
                    {item.HoTen || item.EmailLienHe || "—"}
                    <small>
                      {item.Email || item.EmailLienHe || ""}
                    </small>
                  </td>

                  <td>{item.PhuongThuc || "—"}</td>

                  <td className="payment-amount">
                    {money(item.SoTien)}
                  </td>

                  <td>
                    <span className="payment-status">
                      {item.TrangThai || "Chưa xác định"}
                    </span>
                  </td>

                  <td>{dateTime(item.NgayThanhToan)}</td>

                  <td>
                    <button
                      type="button"
                      className="payment-detail-btn"
                      onClick={() => showDetail(item.MaThanhToan)}
                      disabled={detailLoading}
                    >
                      Chi tiết
                    </button>
                  </td>
                </tr>
              ))}
            </tbody>
          </table>
        </div>

        <footer className="payment-pagination">
          <span>
            Trang {pagination.current_page || page} /{" "}
            {pagination.last_page || 1}
          </span>

          <div>
            <button
              type="button"
              disabled={page <= 1 || loading}
              onClick={() => setPage((current) => current - 1)}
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
              onClick={() => setPage((current) => current + 1)}
            >
              Sau
            </button>
          </div>
        </footer>
      </section>

      {detailLoading && (
        <div className="payment-overlay">
          <section className="payment-modal">
            <p>Đang tải chi tiết giao dịch...</p>
          </section>
        </div>
      )}

      {detailError && (
        <div className="payment-overlay" onClick={closeDetail}>
          <section
            className="payment-modal"
            onClick={(e) => e.stopPropagation()}
          >
            <div className="payment-modal-head">
              <h2>Không thể tải giao dịch</h2>
              <button type="button" onClick={closeDetail}>
                ×
              </button>
            </div>

            <p className="payment-error">{detailError}</p>
          </section>
        </div>
      )}

      {detail && (
        <div className="payment-overlay" onClick={closeDetail}>
          <section
            className="payment-modal"
            onClick={(e) => e.stopPropagation()}
          >
            <div className="payment-modal-head">
              <h2>
                Chi tiết giao dịch #{detail.MaThanhToan}
              </h2>

              <button type="button" onClick={closeDetail}>
                ×
              </button>
            </div>

            <dl>
              <dt>Mã giao dịch</dt>
              <dd>{detail.MaGiaoDich || "—"}</dd>

              <dt>Mã đặt vé</dt>
              <dd>{detail.MaDatCho || `#${detail.MaDatVe}`}</dd>

              <dt>Khách hàng</dt>
              <dd>{detail.HoTen || "—"}</dd>

              <dt>Email</dt>
              <dd>{detail.Email || detail.EmailLienHe || "—"}</dd>

              <dt>Số điện thoại</dt>
              <dd>{detail.SoDienThoai || detail.SDTLienHe || "—"}</dd>

              <dt>Phương thức</dt>
              <dd>{detail.PhuongThuc || "—"}</dd>

              <dt>Số tiền thanh toán</dt>
              <dd>{money(detail.SoTien)}</dd>

              <dt>Trạng thái giao dịch</dt>
              <dd>{detail.TrangThai || "—"}</dd>

              <dt>Trạng thái đặt vé</dt>
              <dd>{detail.TrangThaiDatVe || "—"}</dd>

              <dt>Ngày thanh toán</dt>
              <dd>{dateTime(detail.NgayThanhToan)}</dd>

              <dt>Ngày đặt vé</dt>
              <dd>{dateTime(detail.NgayDat)}</dd>
            </dl>

            <p className="payment-readonly">
              Thông tin giao dịch chỉ được tra cứu tại phân hệ này.
              Không chỉnh sửa hoặc thay đổi trạng thái thanh toán tại đây.
            </p>
          </section>
        </div>
      )}
    </main>
  );
}
