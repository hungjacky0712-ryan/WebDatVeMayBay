import {
  BrowserRouter,
  Routes,
  Route,
  Navigate,
} from "react-router-dom";

import Home from "./pages/Home";
import FlightResults from "./pages/FlightResults";

import CustomerLogin from "./pages/CustomerLogin";
import CustomerRegister from "./pages/CustomerRegister";

import AdminLogin from "./pages/admin/AdminLogin";
import AdminDashboard from "./pages/admin/AdminDashboard";
import BookingManagement from "./pages/admin/BookingManagement";
import CustomerManagement from "./pages/admin/CustomerManagement";
import PaymentManagement from "./pages/admin/PaymentManagement";
import FlightLookup from "./pages/admin/FlightLookup";
import DuffelIntegration from "./pages/admin/DuffelIntegration";

import UserLayout from "./layouts/UserLayout";
import UserDashboard from "./pages/user/UserDashboard";

import "./App.css";

// ==========================================
// BAO VE ROUTE ADMIN
// ==========================================
function ProtectedAdminRoute({ children }) {
  const token = sessionStorage.getItem("admin_token");

  if (!token) {
    return <Navigate to="/admin/login" replace />;
  }

  return children;
}

// ==========================================
// BAO VE ROUTE KHACH HANG
// ==========================================
function ProtectedCustomerRoute({ children }) {
  const token = sessionStorage.getItem("customer_token");

  if (!token) {
    return <Navigate to="/login" replace />;
  }

  return children;
}

// ==========================================
// APP
// ==========================================
function App() {
  return (
    <BrowserRouter>
      <Routes>

        {/* ==================================
            TRANG KHACH HANG
        ================================== */}
        <Route path="/" element={<Home />} />

        <Route
          path="/flights"
          element={<FlightResults />}
        />

        <Route
          path="/login"
          element={<CustomerLogin />}
        />

        <Route
          path="/register"
          element={<CustomerRegister />}
        />

        {/* ==================================
            KHU VUC KHACH HANG
        ================================== */}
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

          <Route
            path="dashboard"
            element={<UserDashboard />}
          />
        </Route>

        {/* ==================================
            DANG NHAP ADMIN
        ================================== */}
        <Route
          path="/admin/login"
          element={<AdminLogin />}
        />

        {/* ==================================
            DASHBOARD ADMIN
        ================================== */}
        <Route
          path="/admin/dashboard"
          element={
            <ProtectedAdminRoute>
              <AdminDashboard />
            </ProtectedAdminRoute>
          }
        />

        {/* ==================================
            1. QUAN LY DAT VE
        ================================== */}
        <Route
          path="/admin/bookings"
          element={
            <ProtectedAdminRoute>
              <BookingManagement />
            </ProtectedAdminRoute>
          }
        />

        {/* ==================================
            2. QUAN LY KHACH HANG
        ================================== */}
        <Route
          path="/admin/customers"
          element={
            <ProtectedAdminRoute>
              <CustomerManagement />
            </ProtectedAdminRoute>
          }
        />

        {/* ==================================
            3. QUAN LY THANH TOAN
        ================================== */}
        <Route
          path="/admin/payments"
          element={
            <ProtectedAdminRoute>
              <PaymentManagement />
            </ProtectedAdminRoute>
          }
        />

        {/* ==================================
            4. TRA CUU CHUYEN BAY
        ================================== */}
        <Route
          path="/admin/flights"
          element={
            <ProtectedAdminRoute>
              <FlightLookup />
            </ProtectedAdminRoute>
          }
        />

        {/* ==================================
            5. TICH HOP DUFFEL API
        ================================== */}
        <Route
          path="/admin/integrations"
          element={
            <ProtectedAdminRoute>
              <DuffelIntegration />
            </ProtectedAdminRoute>
          }
        />

        {/* ==================================
            DUONG DAN KHONG TON TAI
        ================================== */}
        <Route
          path="*"
          element={<Navigate to="/" replace />}
        />

      </Routes>
    </BrowserRouter>
  );
}

export default App;
