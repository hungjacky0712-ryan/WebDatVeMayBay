import { useEffect, useState } from "react";
import { useNavigate } from "react-router-dom";
import "./AdminDashboard.css";

const API_BASE = (
  import.meta.env.VITE_API_BASE_URL || "http://127.0.0.1:8000"
).replace(/\/$/, "");

function AdminDashboard() {
  const navigate = useNavigate();
  const [statistics, setStatistics] = useState(null);
  const [statisticsLoading, setStatisticsLoading] = useState(true);
  const [statisticsError, setStatisticsError] = useState("");

  useEffect(() => {
    let active = true;

    const loadStatistics = async () => {
      setStatisticsLoading(true);
      setStatisticsError("");

      try {
        const token = sessionStorage.getItem("admin_token");
        const response = await fetch(`${API_BASE}/api/admin/dashboard-stats`, {
          headers: {
            Accept: "application/json",
            ...(token ? { Authorization: `Bearer ${token}` } : {}),
          },
        });
        const result = await response.json().catch(() => ({}));

        if (!response.ok || !result.success) {
          throw new Error(
            result.message || `Không tải được thống kê (${response.status}).`
          );
        }

        if (active) setStatistics(result.data || {});
      } catch (error) {
        if (active) {
          setStatisticsError(error.message || "Không tải được thống kê.");
        }
      } finally {
        if (active) setStatisticsLoading(false);
      }
    };

    loadStatistics();
    return () => { active = false; };
  }, []);

  const statisticCards = [
    { label: "Tổng đơn đặt vé", field: "tongDonDatVe", hint: "Số đơn đặt vé trong hệ thống" },
    { label: "Đơn đã xác nhận", field: "donDaXacNhan", hint: "Trạng thái DaXacNhan hoặc HoanThanh" },
    { label: "Chờ xác nhận", field: "choXacNhan", hint: "Đã thanh toán, đang chờ Admin xử lý" },
    { label: "QR nội bộ đã phát hành", field: "qrNoiBoDaPhatHanh", hint: "Số đơn nội bộ có bản ghi QR" },
  ];

  const menuItems = [
    {
      title: "Thống kê doanh thu",
      description: "Theo dõi doanh thu thực thu, giá trị đơn đặt vé và giao dịch thanh toán.",
      icon: "📊",
      color: "blue",
      path: "/admin/revenue-statistics",
    },
    {
      title: "Quản lý đặt vé",
      description: "Theo dõi danh sách đơn đặt vé, khách hàng và hành trình.",
      icon: "🎫",
      color: "green",
      path: "/admin/bookings",
    },
    {
      title: "Quản lý khách hàng",
      description: "Tra cứu tài khoản và quản lý trạng thái khách hàng.",
      icon: "👥",
      color: "orange",
      path: "/admin/customers",
    },
    {
      title: "Quản lý thanh toán",
      description: "Theo dõi giao dịch, phương thức và trạng thái thanh toán.",
      icon: "💳",
      color: "purple",
      path: "/admin/payments",
    },
  ];

  const handleLogout = () => {
    sessionStorage.removeItem("admin_token");
    sessionStorage.removeItem("admin_user");
    navigate("/admin/login", { replace: true });
  };

  return (
    <div className="admin-dashboard">
      <header className="dashboard-header">
        <div className="dashboard-brand">
          <span className="dashboard-logo">✈</span>

          <div>
            <h2>DVMB AIR</h2>
            <p>ADMINISTRATION SYSTEM</p>
          </div>
        </div>

        <div className="dashboard-header-actions">
          <span className="admin-badge">QUẢN TRỊ VIÊN</span>

          <button
            type="button"
            onClick={() => navigate("/")}
          >
            Trang chủ
          </button>

          <button
            type="button"
            className="dashboard-logout"
            onClick={handleLogout}
          >
            Đăng xuất
          </button>
        </div>
      </header>

      <main className="dashboard-main">
        <div className="dashboard-welcome">
          <div>
            <span className="dashboard-eyebrow">
              ADMIN CONTROL PANEL
            </span>

            <h1>Hệ thống quản trị DVMB AIR</h1>

            <p>
              Quản lý đơn đặt vé, khách hàng và đối soát thanh toán.
              Chọn phân hệ cần sử dụng bên dưới.
            </p>
          </div>
        </div>

        <section className="dashboard-statistics" aria-label="Thống kê đặt vé">
          <div className="dashboard-statistics-heading">
            <div>
              <h2>Thống kê đặt vé</h2>
              <p>Dữ liệu tổng hợp trực tiếp từ cơ sở dữ liệu.</p>
            </div>
            {statisticsLoading && <span>Đang cập nhật...</span>}
          </div>

          {statisticsError && (
            <p className="dashboard-statistics-error">{statisticsError}</p>
          )}

          <div className="dashboard-statistics-grid">
            {statisticCards.map((item) => (
              <article className="dashboard-stat-card" key={item.field}>
                <span>{item.label}</span>
                <strong>
                  {statistics?.[item.field] == null
                    ? (statisticsLoading ? "—" : "0")
                    : Number(statistics[item.field]).toLocaleString("vi-VN")}
                </strong>
                <small>{item.hint}</small>
              </article>
            ))}
          </div>
          <p className="dashboard-statistics-note">
            Thống kê tính theo mã đơn đặt vé, không cộng số hành khách hoặc chặng bay.
          </p>
        </section>

        <div className="dashboard-section-title">
          <div>
            <h2>Các phân hệ quản trị</h2>
            <p>
              Ba phân hệ chính phục vụ quản lý và vận hành hệ thống.
            </p>
          </div>
        </div>

        <div className="dashboard-grid">
          {menuItems.map((item) => (
            <article
              className={`dashboard-card ${item.color}`}
              key={item.path}
            >
              <div className="dashboard-card-icon">
                {item.icon}
              </div>

              <h3>{item.title}</h3>

              <p>{item.description}</p>

              <button
                type="button"
                onClick={() => navigate(item.path)}
              >
                Truy cập chức năng →
              </button>
            </article>
          ))}
        </div>
      </main>

      <footer className="dashboard-footer">
        © 2026 DVMB AIR - Hệ thống đặt vé máy bay
      </footer>
    </div>
  );
}

export default AdminDashboard;
