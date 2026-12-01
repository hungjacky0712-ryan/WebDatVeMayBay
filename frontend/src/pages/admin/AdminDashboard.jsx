import { useNavigate } from "react-router-dom";
import "./AdminDashboard.css";

function AdminDashboard() {
  const navigate = useNavigate();

  const menuItems = [
    {
      title: "Tổng quan",
      description: "Theo dõi tình hình hoạt động của hệ thống DVMB AIR.",
      icon: "📊",
      color: "blue",
      path: "/admin/dashboard",
    },
    {
      title: "Quản lý đặt vé",
      description: "Theo dõi danh sách đơn đặt vé và thông tin hành trình.",
      icon: "🎫",
      color: "green",
      path: "/admin/bookings",
    },
    {
      title: "Quản lý khách hàng",
      description: "Quản lý tài khoản và thông tin khách hàng.",
      icon: "👥",
      color: "orange",
      path: "/admin/customers",
    },
    {
      title: "Quản lý thanh toán",
      description: "Theo dõi giao dịch và trạng thái thanh toán.",
      icon: "💳",
      color: "purple",
      path: "/admin/payments",
    },
    {
      title: "Tra cứu chuyến bay",
      description: "Tra cứu thông tin chuyến bay và giá vé từ Duffel API.",
      icon: "✈️",
      color: "blue",
      path: "/admin/flights",
    },
    {
      title: "Tích hợp Duffel API",
      description: "Theo dõi kết nối và trạng thái tích hợp Duffel API.",
      icon: "🔌",
      color: "green",
      path: "/admin/integrations",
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

          <button onClick={() => navigate("/")}>
            Trang chủ
          </button>

          <button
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

            <h1>Bảng điều khiển</h1>

            <p>
              Chào mừng bạn đến với hệ thống quản trị đặt vé máy bay
              DVMB AIR. Chọn phân hệ cần quản lý bên dưới.
            </p>
          </div>
        </div>

        <div className="dashboard-section-title">
          <div>
            <h2>Chức năng quản trị</h2>
            <p>
              Quản lý hoạt động website đặt vé máy bay và tích hợp API.
            </p>
          </div>
        </div>

        <div className="dashboard-grid">
          {menuItems.map((item) => (
            <article
              className={`dashboard-card ${item.color}`}
              key={item.title}
            >
              <div className="dashboard-card-icon">
                {item.icon}
              </div>

              <h3>{item.title}</h3>

              <p>{item.description}</p>

              <button onClick={() => navigate(item.path)}>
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