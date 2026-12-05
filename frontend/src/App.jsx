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

import BookingManagement from "./pages/admin/BookingManagement";
import CustomerManagement from "./pages/admin/CustomerManagement";
import SepayPaymentReview from "./pages/admin/SepayPaymentReview";

import ThanhToan from "./pages/ThanhToan";
import XacNhanThanhToan from "./pages/XacNhanThanhToan";
import UserLayout from "./layouts/UserLayout";
import UserDashboard from "./pages/user/UserDashboard";

// CÃ¡c trang chá»©c nÄƒng khÃ¡ch hÃ ng
import FlightSearch from "./pages/user/FlightSearch";
import Booking from "./pages/user/Booking";
import Payment from "./pages/user/SepayPayment";
import MyBookings from "./pages/user/MyBookings";
import ETicket from "./pages/user/ETicket";
import UserProfile from "./pages/user/UserProfile";

import "./App.css";

// Báº¢O Vá»† ROUTE ADMIN
function ProtectedAdminRoute({ children }) {
  const token = sessionStorage.getItem("admin_token");

  if (!token) {
    return <Navigate to="/admin/login" replace />;
  }

  return children;
}

// Báº¢O Vá»† ROUTE KHÃCH HÃ€NG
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
        {/* TRANG CHá»¦ */}
        <Route path="/" element={<Home />} />
        <Route path="/flights" element={<FlightResults />} />
        <Route path="/login" element={<CustomerLogin />} />
        <Route path="/register" element={<CustomerRegister />} />
        <Route path="/thanh-toan" element={<ThanhToan />} />
        <Route path="/xac-nhan-thanh-toan"element={<XacNhanThanhToan />}/>
        {/* Trang khÃ¡ch hÃ ng Ä‘Ã£ Ä‘Äƒng nháº­p */}

        {/* Káº¾T QUáº¢ TÃŒM CHUYáº¾N BAY CÃ”NG KHAI */}
        <Route
          path="/flights"
          element={<FlightResults />}
        />

        {/* ÄÄ‚NG NHáº¬P / ÄÄ‚NG KÃ KHÃCH HÃ€NG */}
        <Route
          path="/login"
          element={<CustomerLogin />}
        />

        <Route
          path="/register"
          element={<CustomerRegister />}
        />

        {/* KHU Vá»°C KHÃCH HÃ€NG */}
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

        {/* ÄÄ‚NG NHáº¬P ADMIN */}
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

        {/* QUáº¢N LÃ Äáº¶T VÃ‰ */}
        <Route
          path="/admin/bookings"
          element={
            <ProtectedAdminRoute>
              <BookingManagement />
            </ProtectedAdminRoute>
          }
        />

        {/* QUáº¢N LÃ KHÃCH HÃ€NG */}
        <Route
          path="/admin/customers"
          element={
            <ProtectedAdminRoute>
              <CustomerManagement />
            </ProtectedAdminRoute>
          }
        />

        {/* QUáº¢N LÃ THANH TOÃN */}
        <Route
          path="/admin/payments"
          element={
            <ProtectedAdminRoute>
              <SepayPaymentReview />
            </ProtectedAdminRoute>
          }
        />

        {/* ROUTE KHÃ”NG Tá»’N Táº I */}
        <Route
          path="*"
          element={<Navigate to="/" replace />}
        />
      </Routes>
    </BrowserRouter>
  );
}

export default App;

