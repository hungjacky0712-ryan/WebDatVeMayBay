import {
  BrowserRouter,
  Routes,
  Route,
  Navigate,
  useNavigate,
} from "react-router-dom";

import Home from "./pages/Home";
import FlightResults from "./pages/FlightResults";

import CustomerLogin from "./pages/CustomerLogin";
import CustomerRegister from "./pages/CustomerRegister";

import AdminLogin from "./pages/admin/AdminLogin";
import AdminDashboard from "./pages/admin/AdminDashboard";

import UserLayout from "./layouts/UserLayout";
import UserDashboard from "./pages/user/UserDashboard";

import "./App.css";

function ProtectedAdminRoute({ children }) {
  const token = sessionStorage.getItem("admin_token");

  if (!token) {
    return <Navigate to="/admin/login" replace />;
  }

  return children;
}

function ProtectedCustomerRoute({ children }) {
  const token = sessionStorage.getItem("customer_token");

  if (!token) {
    return <Navigate to="/login" replace />;
  }

  return children;
}

// Trang khung cho các phân hệ Admin chưa triển khai nghiệp vụ
function AdminComingSoon({ title, description }) {
  const navigate = useNavigate();

  return (
    <div
      style={{
        minHeight: "100vh",
        background: "#f3f6fb",
        padding: "40px 20px",
        fontFamily: "Arial, sans-serif",
      }}
    >
      <div
        style={{
          maxWidth: "1000px",
          margin: "0 auto",
          background: "#ffffff",
          borderRadius: "16px",
          padding: "32px",
          boxShadow: "0 4px 20px rgba(23, 43, 77, 0.08)",
        }}
      >
        <div
          style={{
            color: "#087ee5",
            fontWeight: "700",
            fontSize: "14px",
            marginBottom: "12px",
          }}
        >
          DVMB AIR - ADMINISTRATION
        </div>

        <h1
          style={{
            color: "#172b4d",
            fontSize: "28px",
            marginBottom: "12px",
          }}
        >
          {title}
        </h1>

        <p
          style={{
            color: "#64748b",
            lineHeight: "1.7",
            marginBottom: "28px",
          }}
        >
          {description}
        </p>

        <div
          style={{
            background: "#f3f6fb",
            borderRadius: "12px",
            padding: "24px",
            marginBottom: "24px",
          }}
        >
          <h3 style={{ color: "#172b4d", marginTop: 0 }}>
            Phân hệ đang được chuẩn bị
          </h3>

          <p style={{ color: "#64748b", marginBottom: 0 }}>
            Khu vực này đã được thiết lập trong hệ thống quản trị.
            Chức năng nghiệp vụ sẽ được triển khai trong các bước tiếp theo.
          </p>
        </div>

        <button
          onClick={() => navigate("/admin/dashboard")}
          style={{
            border: "none",
            background: "#087ee5",
            color: "#ffffff",
            padding: "12px 22px",
            borderRadius: "8px",
            cursor: "pointer",
            fontWeight: "600",
          }}
        >
          ← Quay lại Dashboard
        </button>
      </div>
    </div>
  );
}

function App() {
  return (
    <BrowserRouter>
      <Routes>
        {/* Trang khách hàng */}
        <Route path="/" element={<Home />} />
        <Route path="/flights" element={<FlightResults />} />
        <Route path="/login" element={<CustomerLogin />} />
        <Route path="/register" element={<CustomerRegister />} />

        {/* Khu vực khách hàng đã đăng nhập */}
        <Route
          path="/user"
          element={
            <ProtectedCustomerRoute>
              <UserLayout />
            </ProtectedCustomerRoute>
          }
        >
          <Route
            index
            element={<Navigate to="/user/dashboard" replace />}
          />

          <Route path="dashboard" element={<UserDashboard />} />
        </Route>

        {/* Đăng nhập Admin */}
        <Route
          path="/admin/login"
          element={<AdminLogin />}
        />

        {/* Dashboard Admin */}
        <Route
          path="/admin/dashboard"
          element={
            <ProtectedAdminRoute>
              <AdminDashboard />
            </ProtectedAdminRoute>
          }
        />

        {/* 2. Quản lý đặt vé */}
        <Route
          path="/admin/bookings"
          element={
            <ProtectedAdminRoute>
              <AdminComingSoon
                title="Quản lý đặt vé"
                description="Quản lý đơn đặt vé, hành trình, thông tin đặt chỗ và trạng thái vé."
              />
            </ProtectedAdminRoute>
          }
        />

        {/* 3. Quản lý khách hàng */}
        <Route
          path="/admin/customers"
          element={
            <ProtectedAdminRoute>
              <AdminComingSoon
                title="Quản lý khách hàng"
                description="Quản lý tài khoản, thông tin và trạng thái khách hàng."
              />
            </ProtectedAdminRoute>
          }
        />

        {/* 4. Quản lý thanh toán */}
        <Route
          path="/admin/payments"
          element={
            <ProtectedAdminRoute>
              <AdminComingSoon
                title="Quản lý thanh toán"
                description="Theo dõi giao dịch, phương thức thanh toán và trạng thái thanh toán."
              />
            </ProtectedAdminRoute>
          }
        />

        {/* 5. Tra cứu chuyến bay */}
        <Route
          path="/admin/flights"
          element={
            <ProtectedAdminRoute>
              <AdminComingSoon
                title="Tra cứu chuyến bay"
                description="Khu vực tra cứu thông tin chuyến bay và Offer được cung cấp bởi Duffel API. Không quản lý chuyến bay thủ công."
              />
            </ProtectedAdminRoute>
          }
        />

        {/* 6. Tích hợp Duffel API */}
        <Route
          path="/admin/integrations"
          element={
            <ProtectedAdminRoute>
              <AdminComingSoon
                title="Tích hợp Duffel API"
                description="Khu vực theo dõi trạng thái kết nối và cấu hình tích hợp Duffel API."
              />
            </ProtectedAdminRoute>
          }
        />

        {/* Đường dẫn không tồn tại */}
        <Route
          path="*"
          element={<Navigate to="/" replace />}
        />
      </Routes>
    </BrowserRouter>
  );
}

export default App;