import { useNavigate } from "react-router-dom";
import "./UserDashboard.css";

const features = [
  {
    icon: "✈",
    title: "Tìm chuyến bay",
    description: "Tìm kiếm chuyến bay và lựa chọn hành trình phù hợp.",
    path: "/user/flights",
  },
  {
    icon: "▣",
    title: "Đặt vé máy bay",
    description: "Hoàn tất thông tin hành khách sau khi chọn chuyến bay.",
    path: "/user/booking",
  },
  {
    icon: "▤",
    title: "Thanh toán",
    description: "Theo dõi và thực hiện thanh toán đơn đặt vé.",
    path: "/user/payment",
  },
  {
    icon: "▥",
    title: "Lịch sử đặt vé",
    description: "Theo dõi các đơn đặt vé và trạng thái hành trình.",
    path: "/user/bookings",
  },
  {
    icon: "▧",
    title: "Vé điện tử",
    description: "Tra cứu thông tin và xem vé điện tử.",
    path: "/user/tickets",
  },
  {
    icon: "♙",
    title: "Thông tin cá nhân",
    description: "Quản lý và cập nhật thông tin tài khoản.",
    path: "/user/profile",
  },
];

export default function UserDashboard() {
  const navigate = useNavigate();

  return (
    <div className="user-dashboard">
      <section className="user-welcome">
        <div>
          <span className="welcome-label">DVMB AIR CUSTOMER PORTAL</span>
          <h1>Xin chào, Quý khách!</h1>
          <p>
            Chào mừng bạn đến với DVMB AIR.
            Quản lý hành trình, đặt vé và theo dõi chuyến bay
            của bạn tại một nơi.
          </p>

          <button onClick={() => navigate("/user/flights")}>
            <span>✈</span> Tìm chuyến bay ngay
          </button>
        </div>

        <div className="welcome-plane">✈</div>
      </section>

      <section className="user-section">
        <div className="user-section-heading">
          <div>
            <h2>Trung tâm khách hàng</h2>
            <p>Toàn bộ tiện ích dành cho tài khoản DVMB AIR</p>
          </div>
        </div>

        <div className="user-feature-grid">
          {features.map((feature) => (
            <article
              className="user-feature-card available"
              key={`${feature.path}-${feature.title}`}
            >
              <div className="feature-top">
                <div className="feature-icon">{feature.icon}</div>
                <span className="feature-status ready">
                  Truy cập
                </span>
              </div>

              <h3>{feature.title}</h3>
              <p>{feature.description}</p>

              <button onClick={() => navigate(feature.path)}>
                Truy cập chức năng →
              </button>
            </article>
          ))}
        </div>
      </section>

      <section className="user-notice">
        <div className="notice-icon">ⓘ</div>
        <div>
          <strong>DVMB AIR – Hệ thống đặt vé máy bay</strong>
          <p>
            Quản lý thông tin cá nhân, đặt vé, thanh toán,
            lịch sử giao dịch và vé điện tử ngay trên tài khoản của bạn.
          </p>
        </div>
      </section>
    </div>
  );
}
