import { useNavigate } from "react-router-dom";
import "./AdminDashboard.css";

function AdminDashboard() {
  const navigate = useNavigate();

  const menuItems = [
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
    {
      title: "Tra cứu chuyến bay",
      description: "Tìm kiếm chuyến bay và giá vé thông qua Duffel API.",
      icon: "✈️",
      color: "blue",
      path: "/admin/flights",
    },
    {
      title: "Tích hợp Duffel API",
      description: "Xem thông tin cấu hình và quy trình tích hợp nhà cung cấp.",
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
              Quản lý hoạt động đặt vé máy bay, khách hàng,
              thanh toán và dữ liệu chuyến bay.
              Chọn phân hệ cần sử dụng bên dưới.
            </p>
          </div>
        </div>

        <div className="dashboard-section-title">
          <div>
            <h2>Các phân hệ quản trị</h2>
            <p>
              Năm phân hệ phục vụ quản lý và vận hành hệ thống.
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
