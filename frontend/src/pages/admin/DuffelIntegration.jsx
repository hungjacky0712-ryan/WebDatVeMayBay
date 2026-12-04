import { useNavigate } from "react-router-dom";
import "./DuffelIntegration.css";

export default function DuffelIntegration() {
  const navigate = useNavigate();

  return (
    <main className="duffel-page">
      <header className="duffel-heading">
        <div>
          <span>DVMB AIR / ADMIN</span>
          <h1>Tích hợp Duffel API</h1>
          <p>
            Thông tin cấu hình và quy trình sử dụng nhà cung cấp
            dữ liệu chuyến bay.
          </p>
        </div>

        <div className="duffel-logo">DUFFEL</div>
      </header>

      <section className="duffel-hero">
        <div className="duffel-hero-icon">D</div>

        <div>
          <h2>Duffel Flight API</h2>
          <p>
            Dịch vụ tìm kiếm chuyến bay và giá vé từ nhà cung cấp Duffel.
          </p>
          <span className="duffel-mode">
            Chế độ Test theo cấu hình dự án
          </span>
        </div>
      </section>

      <section className="duffel-grid">
        <article className="duffel-card">
          <span className="duffel-card-label">API Base URL</span>
          <strong>https://api.duffel.com</strong>
          <p>Địa chỉ API được cấu hình phía backend.</p>
        </article>

        <article className="duffel-card">
          <span className="duffel-card-label">
            Phương thức tìm kiếm
          </span>
          <strong>POST</strong>
          <p>/api/duffel/flights/search</p>
        </article>

        <article className="duffel-card">
          <span className="duffel-card-label">
            Xác thực nhà cung cấp
          </span>
          <strong>Server-side token</strong>
          <p>
            Access Token chỉ được lưu và sử dụng ở backend.
          </p>
        </article>
      </section>

      <section className="duffel-panel">
        <h2>Cấu hình backend</h2>

        <div className="duffel-check-row">
          <span className="duffel-check-icon">✓</span>

          <div>
            <strong>Thông tin xác thực</strong>
            <p>
              Backend sử dụng biến DUFFEL_ACCESS_TOKEN để xác thực
              với Duffel API. Không hiển thị Access Token trên giao diện.
            </p>
          </div>
        </div>

        <div className="duffel-check-row">
          <span className="duffel-check-icon">✓</span>

          <div>
            <strong>API tìm kiếm chuyến bay</strong>
            <p>
              Sử dụng endpoint POST /api/duffel/flights/search
              để gửi yêu cầu tra cứu từ giao diện quản trị.
            </p>
          </div>
        </div>

        <div className="duffel-check-row">
          <span className="duffel-check-icon">i</span>

          <div>
            <strong>Kiểm tra kết nối</strong>
            <p>
              Trang này không tự gửi yêu cầu đến Duffel.
              Hãy thực hiện tra cứu với hành trình hợp lệ để kiểm tra
              hoạt động thực tế của API.
            </p>
          </div>
        </div>

        <button
          type="button"
          onClick={() => navigate("/admin/flights")}
        >
          Mở tra cứu chuyến bay
        </button>
      </section>
    </main>
  );
}
