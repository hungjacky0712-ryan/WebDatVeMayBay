import { useCallback, useEffect, useState } from "react";
import "./CustomerManagement.css";

const API = (import.meta.env.VITE_API_BASE_URL || "http://127.0.0.1:8000").replace(/\/$/, "");

const moneyDate = (value) => value
  ? new Date(value).toLocaleDateString("vi-VN")
  : "—";

export default function CustomerManagement() {
  const [items, setItems] = useState([]);
  const [pagination, setPagination] = useState({});
  const [search, setSearch] = useState("");
  const [role, setRole] = useState("");
  const [status, setStatus] = useState("");
  const [page, setPage] = useState(1);
  const [detail, setDetail] = useState(null);
  const [loading, setLoading] = useState(false);
  const [error, setError] = useState("");
  const [notice, setNotice] = useState("");

  const headers = {
    Accept: "application/json",
    Authorization: `Bearer ${sessionStorage.getItem("admin_token") || ""}`,
  };

  const loadCustomers = useCallback(async () => {
    setLoading(true);
    setError("");
    try {
      const params = new URLSearchParams({ page: String(page) });
      if (search.trim()) params.set("search", search.trim());
      if (role) params.set("vaiTro", role);
      if (status !== "") params.set("hoatDong", status);

      const response = await fetch(`${API}/api/admin/customers?${params}`, { headers });
      const result = await response.json();

      if (!response.ok) throw new Error(result.message || `HTTP ${response.status}`);

      setItems(result.data || []);
      setPagination(result.pagination || {});
    } catch (err) {
      setError(err.message || "Không thể tải danh sách khách hàng.");
    } finally {
      setLoading(false);
    }
  }, [page, search, role, status]);

  useEffect(() => {
    loadCustomers();
  }, [loadCustomers]);

  const showDetail = async (id) => {
    try {
      const response = await fetch(`${API}/api/admin/customers/${id}`, { headers });
      const result = await response.json();
      if (!response.ok) throw new Error(result.message || "Không thể tải chi tiết.");
      setDetail(result.data);
    } catch (err) {
      setError(err.message);
    }
  };

  const changeStatus = async (customer) => {
    const nextStatus = !Boolean(customer.HoatDong);
    const confirmed = window.confirm(
      `${nextStatus ? "Mở khóa" : "Khóa"} tài khoản ${customer.HoTen}?`
    );
    if (!confirmed) return;

    try {
      const response = await fetch(`${API}/api/admin/customers/${customer.MaNguoiDung}/status`, {
        method: "PATCH",
        headers: { ...headers, "Content-Type": "application/json" },
        body: JSON.stringify({ hoatDong: nextStatus }),
      });
      const result = await response.json();
      if (!response.ok) throw new Error(result.message || "Không thể cập nhật trạng thái.");

      setNotice(result.message);
      setDetail(null);
      await loadCustomers();
    } catch (err) {
      setError(err.message);
    }
  };

  return (
    <main className="customer-page">
      <header className="customer-heading">
        <div>
          <span className="customer-eyebrow">DVMB AIR / ADMIN</span>
          <h1>Quản lý khách hàng</h1>
          <p>Tra cứu và quản lý tài khoản khách hàng trong hệ thống.</p>
        </div>
        <button className="customer-refresh" onClick={loadCustomers}>↻ Làm mới</button>
      </header>

      <section className="customer-toolbar">
        <input
          value={search}
          onChange={(e) => { setSearch(e.target.value); setPage(1); }}
          placeholder="Tìm mã khách hàng, họ tên, email, số điện thoại..."
        />
        <select value={role} onChange={(e) => { setRole(e.target.value); setPage(1); }}>
          <option value="">Tất cả vai trò</option>
          <option value="KhachHang">Khách hàng</option>
          <option value="QuanTri">Quản trị</option>
        </select>
        <select value={status} onChange={(e) => { setStatus(e.target.value); setPage(1); }}>
          <option value="">Tất cả trạng thái</option>
          <option value="true">Đang hoạt động</option>
          <option value="false">Đã khóa</option>
        </select>
      </section>

      {notice && <div className="customer-notice">{notice}</div>}
      {error && <div className="customer-error">{error}</div>}

      <section className="customer-panel">
        <div className="customer-panel-head">
          <div>
            <h2>Danh sách tài khoản</h2>
            <span>{pagination.total ?? 0} tài khoản</span>
          </div>
          <span>{loading ? "Đang tải..." : "Dữ liệu hệ thống"}</span>
        </div>

        <div className="customer-table-wrap">
          <table className="customer-table">
            <thead>
              <tr>
                <th>Mã</th><th>Khách hàng</th><th>Email</th>
                <th>Số điện thoại</th><th>Vai trò</th><th>Trạng thái</th>
                <th>Ngày tạo</th><th>Thao tác</th>
              </tr>
            </thead>
            <tbody>
              {!loading && items.length === 0 && (
                <tr><td colSpan="8" className="customer-empty">Không có dữ liệu khách hàng.</td></tr>
              )}
              {items.map((item) => (
                <tr key={item.MaNguoiDung}>
                  <td>#{item.MaNguoiDung}</td>
                  <td className="customer-name">{item.HoTen}</td>
                  <td>{item.Email}</td>
                  <td>{item.SoDienThoai || "—"}</td>
                  <td>{item.VaiTro === "QuanTri" ? "Quản trị" : "Khách hàng"}</td>
                  <td>
                    <span className={`customer-status ${item.HoatDong ? "is-active" : "is-locked"}`}>
                      {item.HoatDong ? "Hoạt động" : "Đã khóa"}
                    </span>
                  </td>
                  <td>{moneyDate(item.NgayTao)}</td>
                  <td>
                    <div className="customer-actions">
                      <button onClick={() => showDetail(item.MaNguoiDung)}>Chi tiết</button>
                      {item.VaiTro !== "QuanTri" && (
                        <button
                          className={item.HoatDong ? "danger" : "restore"}
                          onClick={() => changeStatus(item)}
                        >
                          {item.HoatDong ? "Khóa" : "Mở khóa"}
                        </button>
                      )}
                    </div>
                  </td>
                </tr>
              ))}
            </tbody>
          </table>
        </div>

        <footer className="customer-pagination">
          <span>Trang {pagination.current_page || 1} / {pagination.last_page || 1}</span>
          <div>
            <button disabled={!pagination.current_page || pagination.current_page <= 1 || loading}
              onClick={() => setPage((p) => Math.max(1, p - 1))}>Trước</button>
            <button disabled={!pagination.last_page || page >= pagination.last_page || loading}
              onClick={() => setPage((p) => p + 1)}>Sau</button>
          </div>
        </footer>
      </section>

      {detail && (
        <div className="customer-overlay" onClick={() => setDetail(null)}>
          <section className="customer-modal" onClick={(e) => e.stopPropagation()}>
            <div className="customer-modal-head">
              <h2>Thông tin khách hàng</h2>
              <button onClick={() => setDetail(null)}>×</button>
            </div>
            <dl>
              <dt>Mã khách hàng</dt><dd>#{detail.MaNguoiDung}</dd>
              <dt>Họ và tên</dt><dd>{detail.HoTen}</dd>
              <dt>Email</dt><dd>{detail.Email}</dd>
              <dt>Số điện thoại</dt><dd>{detail.SoDienThoai || "—"}</dd>
              <dt>Vai trò</dt><dd>{detail.VaiTro}</dd>
              <dt>Trạng thái</dt><dd>{detail.HoatDong ? "Đang hoạt động" : "Đã khóa"}</dd>
              <dt>Ngày tạo</dt><dd>{detail.NgayTao || "—"}</dd>
            </dl>
            <div className="customer-modal-actions">
              {detail.VaiTro !== "QuanTri" && (
                <button className="customer-refresh" onClick={() => changeStatus(detail)}>
                  {detail.HoatDong ? "Khóa tài khoản" : "Mở khóa tài khoản"}
                </button>
              )}
              <button onClick={() => setDetail(null)}>Đóng</button>
            </div>
          </section>
        </div>
      )}
    </main>
  );
}
