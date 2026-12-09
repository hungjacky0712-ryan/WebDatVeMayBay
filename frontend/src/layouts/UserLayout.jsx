import { NavLink, Outlet, useNavigate } from "react-router-dom";
import { useState, useMemo } from "react";
import "./UserLayout.css";

const API = (
  import.meta.env.VITE_API_BASE_URL || "http://127.0.0.1:8000"
).replace(/\/$/, "");

const menuItems = [
  {
    path: "/user/dashboard",
    icon: "⌂",
    label: "Tổng quan",
    end: true,
  },
  {
    path: "/user/flights",
    icon: "✈",
    label: "Tìm chuyến bay",
  },
  {
    path: "/user/booking",
    icon: "▣",
    label: "Đặt vé máy bay",
  },
  {
    path: "/user/payment",
    icon: "▤",
    label: "Thanh toán",
  },
  {
    path: "/user/bookings",
    icon: "▥",
    label: "Lịch sử đặt vé",
  },
  {
    path: "/user/tickets",
    icon: "▧",
    label: "Vé điện tử",
  },
  {
    path: "/user/profile",
    icon: "♙",
    label: "Thông tin cá nhân",
  },
];

export default function UserLayout() {
  const navigate = useNavigate();
  const [sidebarOpen, setSidebarOpen] = useState(false);

  const customer = useMemo(() => {
    try {
      return JSON.parse(
        sessionStorage.getItem("customer_user") || "{}"
      );
    } catch {
      return {};
    }
  }, []);

  const customerName =
    customer.HoTen ||
    customer.hoTen ||
    customer.name ||
    customer.TenDangNhap ||
    customer.tenDangNhap ||
    "Khách hàng";

  const avatarText =
    customerName.trim().charAt(0).toUpperCase() || "U";

  const handleLogout = async () => {
    const token = sessionStorage.getItem("customer_token");

    try {
      if (token) {
        await fetch(`${API}/api/logout`, {
          method: "POST",
          headers: {
            Accept: "application/json",
            Authorization: `Bearer ${token}`,
          },
        });
      }
    } catch (error) {
      // Vẫn xóa phiên cục bộ nếu máy chủ tạm thời không phản hồi.
      console.error("CUSTOMER LOGOUT ERROR:", error);
    } finally {
      sessionStorage.removeItem("customer_token");
      sessionStorage.removeItem("customer_user");
      navigate("/login", { replace: true });
    }
  };

  return (
    <div className="user-layout">
      {/* SIDEBAR */}
      <aside
        className={`user-sidebar ${sidebarOpen ? "open" : ""}`}
      >
        <div className="user-brand">
          <div className="user-brand-icon">✈</div>

          <div>
            <h2>DVMB AIR</h2>
            <span>FLIGHT BOOKING</span>
          </div>
        </div>

        <div className="user-menu-title">
          MENU KHÁCH HÀNG
        </div>

        <nav className="user-navigation">
          {menuItems.map((item) => (
            <NavLink
              key={item.path}
              to={item.path}
              end={item.end}
              className={({ isActive }) =>
                `user-nav-link ${isActive ? "active" : ""}`
              }
              onClick={() => setSidebarOpen(false)}
            >
              <span className="user-nav-icon">
                {item.icon}
              </span>

              <span className="user-nav-label">
                {item.label}
              </span>
            </NavLink>
          ))}
        </nav>

        {/* SIDEBAR BOTTOM */}
        <div className="user-sidebar-bottom">
          <div className="user-support">
            <span>?</span>

            <div>
              <strong>Trung tâm hỗ trợ</strong>
              <small>Chúng tôi luôn sẵn sàng</small>
            </div>
          </div>

          <button
            className="user-logout"
            onClick={handleLogout}
          >
            ↪ Đăng xuất
          </button>
        </div>
      </aside>

      {/* MAIN CONTENT */}
      <div className="user-main">
        <header className="user-header">
          <button
            className="user-menu-toggle"
            onClick={() => setSidebarOpen(!sidebarOpen)}
            aria-label="Mở menu"
          >
            ☰
          </button>

          <div className="user-header-title">
            <strong>Khu vực khách hàng</strong>
            <span>Quản lý hành trình bay của bạn</span>
          </div>

          <div className="user-header-account">
            <div className="user-avatar">
              {avatarText}
            </div>

            <div>
              <strong>{customerName}</strong>
              <small>Tài khoản User</small>
            </div>
          </div>
        </header>

        {/* PAGE CONTENT */}
        <main className="user-content">
          <Outlet />
        </main>

        <footer className="user-footer">
          © 2026 DVMB Air - Hệ thống đặt vé máy bay
        </footer>
      </div>
    </div>
  );
}
