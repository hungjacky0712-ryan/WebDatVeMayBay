import { useState } from "react";
import { useLocation, useNavigate } from "react-router-dom";
import "./Booking.css";

const API = (
  import.meta.env.VITE_API_BASE_URL || "http://127.0.0.1:8000"
).replace(/\/$/, "");

const createPassenger = () => ({
  HoTen: "",
  CCCD: "",
  NgaySinh: "",
  GioiTinh: "Nam",
  QuocTich: "Việt Nam",
});

export default function Booking() {
  const location = useLocation();
  const navigate = useNavigate();
  const flight = location.state?.flight;

  const passengerCount = Math.min(
    9,
    Math.max(1, Number(flight?.passengerCount) || 1)
  );

  const [passengers, setPassengers] = useState(() =>
    Array.from({ length: passengerCount }, createPassenger)
  );

  const [contact, setContact] = useState({
    EmailLienHe: "",
    SDTLienHe: "",
  });

  const [loading, setLoading] = useState(false);
  const [error, setError] = useState("");

  function updatePassenger(index, e) {
    const { name, value } = e.target;

    setPassengers((prev) =>
      prev.map((passenger, i) =>
        i === index ? { ...passenger, [name]: value } : passenger
      )
    );
  }

  async function submitBooking(e) {
    e.preventDefault();
    setError("");

    if (!flight?.offer_id) {
      setError("Không tìm thấy chuyến bay. Vui lòng chọn chuyến bay lại.");
      return;
    }

    if (
      !Number.isInteger(passengerCount) ||
      passengerCount < 1 ||
      passengerCount > 9 ||
      passengers.length !== passengerCount
    ) {
      setError("Số lượng hành khách không hợp lệ.");
      return;
    }

    const token = sessionStorage.getItem("customer_token");

    if (!token) {
      navigate("/login", {
        replace: true,
        state: { from: "/user/booking" },
      });
      return;
    }

    const incompleteIndex = passengers.findIndex(
      (p) =>
        !p.HoTen.trim() ||
        !p.CCCD.trim() ||
        !p.NgaySinh ||
        !p.QuocTich.trim()
    );

    if (incompleteIndex !== -1) {
      setError(
        `Vui lòng nhập đầy đủ thông tin hành khách thứ ${incompleteIndex + 1}.`
      );
      return;
    }

    if (passengers.some((p) => p.CCCD.trim().length > 20)) {
      setError("Số CCCD / hộ chiếu không được vượt quá 20 ký tự.");
      return;
    }

    if (!contact.EmailLienHe.trim() || !contact.SDTLienHe.trim()) {
      setError("Vui lòng nhập đầy đủ thông tin liên hệ.");
      return;
    }

    setLoading(true);

    try {
      const response = await fetch(`${API}/api/user/bookings`, {
        method: "POST",
        headers: {
          "Content-Type": "application/json",
          Accept: "application/json",
          Authorization: `Bearer ${token}`,
        },
        body: JSON.stringify({
          offer_id: flight.offer_id,
          passengers: passengers.map((p) => ({
            ...p,
            HoTen: p.HoTen.trim(),
            CCCD: p.CCCD.trim(),
            QuocTich: p.QuocTich.trim(),
          })),
          passenger_count: passengerCount,
          contact: {
            EmailLienHe: contact.EmailLienHe.trim(),
            SDTLienHe: contact.SDTLienHe.trim(),
          },
        }),
      });

      const result = await response.json();

      if (!response.ok || !result.success || !result.data?.MaDatVe) {
        throw new Error(result.message || "Không thể tạo đặt chỗ.");
      }

      navigate("/user/payment", {
        replace: true,
        state: {
          booking: result.data,
        },
      });
    } catch (err) {
      setError(err.message || "Có lỗi xảy ra khi đặt chỗ.");
    } finally {
      setLoading(false);
    }
  }

  const money = (value, currency = "VND") =>
    new Intl.NumberFormat("vi-VN", {
      style: "currency",
      currency,
    }).format(Number(value || 0));

  return (
    <main className="user-booking">
      <header>
        <span>DVMB AIR / ĐẶT VÉ</span>
        <h1>Thông tin hành khách</h1>
      </header>

      {!flight ? (
        <section className="booking-alert">
          <p>Chưa có chuyến bay được chọn.</p>
          <button type="button" onClick={() => navigate("/user/flights")}>
            Quay lại tìm chuyến bay
          </button>
        </section>
      ) : (
        <>
          <section className="booking-flight">
            <h2>Thông tin chuyến bay đã chọn</h2>
            <p>
              <strong>{flight.TenHang || "Hãng hàng không"}</strong> –{" "}
              {flight.SoHieuChuyenBay || "Duffel"}
            </p>
            <p>
              {flight.IATADi} → {flight.IATADen}
            </p>
            <p>
              Số hành khách: <strong>{passengerCount}</strong>
            </p>
            <p>
              Tổng giá: {money(flight.TongGia, flight.TienTe || "VND")}
            </p>
          </section>

          <form className="booking-form" onSubmit={submitBooking}>
            <h2>Thông tin hành khách ({passengerCount} người)</h2>

            {passengers.map((passenger, index) => (
              <fieldset className="booking-passenger" key={index}>
                <legend>Hành khách {index + 1}</legend>

                <label>
                  Họ và tên
                  <input
                    name="HoTen"
                    value={passenger.HoTen}
                    onChange={(e) => updatePassenger(index, e)}
                    required
                    maxLength={100}
                  />
                </label>

                <label>
                  Số CCCD / Hộ chiếu
                  <input
                    name="CCCD"
                    value={passenger.CCCD}
                    onChange={(e) => updatePassenger(index, e)}
                    required
                    maxLength={20}
                  />
                </label>

                <label>
                  Ngày sinh
                  <input
                    type="date"
                    name="NgaySinh"
                    value={passenger.NgaySinh}
                    onChange={(e) => updatePassenger(index, e)}
                    required
                  />
                </label>

                <label>
                  Giới tính
                  <select
                    name="GioiTinh"
                    value={passenger.GioiTinh}
                    onChange={(e) => updatePassenger(index, e)}
                  >
                    <option value="Nam">Nam</option>
                    <option value="Nữ">Nữ</option>
                    <option value="Khác">Khác</option>
                  </select>
                </label>

                <label>
                  Quốc tịch
                  <input
                    name="QuocTich"
                    value={passenger.QuocTich}
                    onChange={(e) => updatePassenger(index, e)}
                    required
                    maxLength={50}
                  />
                </label>
              </fieldset>
            ))}

            <h2>Thông tin liên hệ</h2>

            <label>
              Email
              <input
                type="email"
                value={contact.EmailLienHe}
                onChange={(e) =>
                  setContact((prev) => ({
                    ...prev,
                    EmailLienHe: e.target.value,
                  }))
                }
                required
                maxLength={100}
              />
            </label>

            <label>
              Số điện thoại
              <input
                type="tel"
                value={contact.SDTLienHe}
                onChange={(e) =>
                  setContact((prev) => ({
                    ...prev,
                    SDTLienHe: e.target.value,
                  }))
                }
                required
                maxLength={15}
              />
            </label>

            {error && <p className="booking-alert">{error}</p>}

            <button type="submit" disabled={loading}>
              {loading ? "Đang tạo đặt chỗ..." : "Tiếp tục đặt vé"}
            </button>
          </form>
        </>
      )}
    </main>
  );
}
