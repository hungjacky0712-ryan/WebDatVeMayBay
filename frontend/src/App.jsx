import {
  BrowserRouter,
  Routes,
  Route,
  Navigate,
  useLocation,
} from "react-router-dom";
import Home from "./pages/Home";
import FlightResults from "./pages/FlightResults";

import CustomerLogin from "./pages/CustomerLogin";
import CustomerRegister from "./pages/CustomerRegister";

import AdminLogin from "./pages/admin/AdminLogin";
import AdminDashboard from "./pages/admin/AdminDashboard";
<<<<<<< HEAD
import FlightManagement from "./pages/admin/FlightManagement";
import PassengerManagement from "./pages/admin/PassengerManagement";
import ThanhToan from "./pages/ThanhToan";
import XacNhanThanhToan from "./pages/XacNhanThanhToan";
=======
import BookingManagement from "./pages/admin/BookingManagement";
import CustomerManagement from "./pages/admin/CustomerManagement";
import PaymentManagement from "./pages/admin/PaymentManagement";
import FlightLookup from "./pages/admin/FlightLookup";
import DuffelIntegration from "./pages/admin/DuffelIntegration";
>>>>>>> 748fc4ea7c1bceeb7e692cbfa0405130fe47316e

import UserLayout from "./layouts/UserLayout";
import UserDashboard from "./pages/user/UserDashboard";

// Các trang chức năng khách hàng
import FlightSearch from "./pages/user/FlightSearch";
import Booking from "./pages/user/Booking";
import Payment from "./pages/user/Payment";
import MyBookings from "./pages/user/MyBookings";
import ETicket from "./pages/user/ETicket";
import UserProfile from "./pages/user/UserProfile";

import "./App.css";

// BẢO VỆ ROUTE ADMIN
function ProtectedAdminRoute({ children }) {
  const token = sessionStorage.getItem("admin_token");

  if (!token) {
    return <Navigate to="/admin/login" replace />;
  }

  return children;
}

// BẢO VỆ ROUTE KHÁCH HÀNG
function ProtectedCustomerRoute({ children }) {
  const location = useLocation();
  const token = sessionStorage.getItem("customer_token");

  if (!token) {
    return (
      <Navigate
        to="/login"
        replace
        state={{ from: location }}
      />
    );
  }

  return children;
}
function App() {
  return (
    <BrowserRouter>
      <Routes>
        {/* TRANG CHỦ */}
        <Route path="/" element={<Home />} />
        <Route path="/flights" element={<FlightResults />} />
        <Route path="/login" element={<CustomerLogin />} />
        <Route path="/register" element={<CustomerRegister />} />
        <Route path="/thanh-toan" element={<ThanhToan />} />
        <Route path="/xac-nhan-thanh-toan"element={<XacNhanThanhToan />}/>
        {/* Trang khách hàng đã đăng nhập */}

        {/* KẾT QUẢ TÌM CHUYẾN BAY CÔNG KHAI */}
        <Route
          path="/flights"
          element={<FlightResults />}
        />

        {/* ĐĂNG NHẬP / ĐĂNG KÝ KHÁCH HÀNG */}
        <Route
          path="/login"
          element={<CustomerLogin />}
        />

        <Route
          path="/register"
          element={<CustomerRegister />}
        />

        {/* KHU VỰC KHÁCH HÀNG */}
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
            element={
              <Navigate
                to="/user/dashboard"
                replace
              />
            }
          />

          <Route
            path="dashboard"
            element={<UserDashboard />}
          />

          <Route
            path="flights"
            element={<FlightSearch />}
          />

          <Route
            path="booking"
            element={<Booking />}
          />

          <Route
            path="payment"
            element={<Payment />}
          />

          <Route
            path="bookings"
            element={<MyBookings />}
          />

          <Route
            path="tickets"
            element={<ETicket />}
          />

          <Route
            path="profile"
            element={<UserProfile />}
          />
        </Route>

        {/* ĐĂNG NHẬP ADMIN */}
        <Route
          path="/admin/login"
          element={<AdminLogin />}
        />

        {/* DASHBOARD ADMIN */}
        <Route
          path="/admin/dashboard"
          element={
            <ProtectedAdminRoute>
              <AdminDashboard />
            </ProtectedAdminRoute>
          }
        />

        {/* QUẢN LÝ ĐẶT VÉ */}
        <Route
          path="/admin/bookings"
          element={
            <ProtectedAdminRoute>
              <BookingManagement />
            </ProtectedAdminRoute>
          }
        />

        {/* QUẢN LÝ KHÁCH HÀNG */}
        <Route
          path="/admin/customers"
          element={
            <ProtectedAdminRoute>
              <CustomerManagement />
            </ProtectedAdminRoute>
          }
        />

        {/* QUẢN LÝ THANH TOÁN */}
        <Route
          path="/admin/payments"
          element={
            <ProtectedAdminRoute>
              <PaymentManagement />
            </ProtectedAdminRoute>
          }
        />

        {/* TRA CỨU CHUYẾN BAY */}
        <Route
          path="/admin/flights"
          element={
            <ProtectedAdminRoute>
              <FlightLookup />
            </ProtectedAdminRoute>
          }
        />

        {/* TÍCH HỢP DUFFEL */}
        <Route
          path="/admin/integrations"
          element={
            <ProtectedAdminRoute>
              <DuffelIntegration />
            </ProtectedAdminRoute>
          }
        />

        {/* ROUTE KHÔNG TỒN TẠI */}
        <Route
          path="*"
          element={<Navigate to="/" replace />}
        />
      </Routes>
    </BrowserRouter>
  );
}

export default App;
