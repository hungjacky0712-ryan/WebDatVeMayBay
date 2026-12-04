import { useState } from "react";
import { useNavigate } from "react-router-dom";
import "./FlightSearch.css";

const API = (
  import.meta.env.VITE_API_BASE_URL || "http://127.0.0.1:8000"
).replace(/\/$/, "");

// Giá trị gửi backend là mã IATA; người dùng chỉ cần chọn tên sân bay.
const AIRPORTS = [
  { code: "SGN", label: "TP. Hồ Chí Minh – Tân Sơn Nhất (SGN)" },
  { code: "HAN", label: "Hà Nội – Nội Bài (HAN)" },
  { code: "DAD", label: "Đà Nẵng – Đà Nẵng (DAD)" },
  { code: "PQC", label: "Phú Quốc – Phú Quốc (PQC)" },
  { code: "CXR", label: "Nha Trang – Cam Ranh (CXR)" },
];

function localDateValue(date = new Date()) {
  const year = date.getFullYear();
  const month = String(date.getMonth() + 1).padStart(2, "0");
  const day = String(date.getDate()).padStart(2, "0");
  return `${year}-${month}-${day}`;
}

function addDays(dateValue, days) {
  if (!dateValue) return "";
  const date = new Date(`${dateValue}T00:00:00`);
  date.setDate(date.getDate() + days);
  return localDateValue(date);
}

export default function FlightSearch() {
  const navigate = useNavigate();
  const today = localDateValue();

  const [form, setForm] = useState({
    from: "SGN",
    to: "HAN",
    departure: "",
    return_date: "",
    passengers: 1,
    cabin_class: "economy",
    trip_type: "round",
  });

  const [flights, setFlights] = useState([]);
  const [loading, setLoading] = useState(false);
  const [error, setError] = useState("");

  function change(e) {
    const { name, value } = e.target;

    if (name === "passengers") {
      const number = value === "" ? "" : Number(value);
      if (number !== "" && (!Number.isInteger(number) || number < 1 || number > 9)) {
        return;
      }
      setForm((prev) => ({ ...prev, passengers: number }));
      return;
    }

    setForm((prev) => {
      const next = { ...prev, [name]: value };

      // Ngày về phải sau ngày đi. Khi đổi ngày đi làm ngày về không còn hợp lệ,
      // xóa ngày về để người dùng chọn lại thay vì gửi hành trình sai lên API.
      if (
        name === "departure" &&
        next.return_date &&
        next.return_date <= value
      ) {
        next.return_date = "";
      }

      return next;
    });
  }

  async function searchFlights(e) {
    e.preventDefault();
    setError("");
    setFlights([]);

    const passengerCount = Number(form.passengers);

    if (!Number.isInteger(passengerCount) || passengerCount < 1 || passengerCount > 9) {
      setError("Số hành khách phải từ 1 đến 9 người.");
      return;
    }

    if (!form.from || !form.to || form.from === form.to) {
      setError("Vui lòng chọn điểm đi và điểm đến khác nhau.");
      return;
    }

    if (!form.departure) {
      setError("Vui lòng chọn ngày đi.");
      return;
    }

    if (form.trip_type === "round") {
      if (!form.return_date) {
        setError("Vui lòng chọn ngày về.");
        return;
      }

      // Backend Laravel đang dùng after:departure nên ngày về phải lớn hơn,
      // không được trùng ngày đi.
      if (form.return_date <= form.departure) {
        setError("Ngày về phải sau ngày đi ít nhất 1 ngày.");
        return;
      }
    }

    setLoading(true);

    try {
      const response = await fetch(`${API}/api/duffel/flights/search`, {
        method: "POST",
        headers: {
          "Content-Type": "application/json",
          Accept: "application/json",
        },
        body: JSON.stringify({
          from: form.from,
          to: form.to,
          departure: form.departure,
          return_date: form.trip_type === "round" ? form.return_date : null,
          passengers: passengerCount,
          cabin_class: form.cabin_class,
          trip_type: form.trip_type,
        }),
      });

      const result = await response.json();

      if (!response.ok || !result.success) {
        throw new Error(result.message || "Không thể tìm chuyến bay.");
      }

      setFlights(Array.isArray(result.data) ? result.data : []);

      if (!result.data?.length) {
        setError("Không tìm thấy chuyến bay phù hợp cho hành trình đã chọn.");
      }
    } catch (err) {
      setError(err.message || "Lỗi kết nối máy chủ.");
    } finally {
      setLoading(false);
    }
  }

  function selectFlight(flight) {
    navigate("/user/booking", {
      state: {
        flight: {
          ...flight,
          passengerCount: Number(form.passengers),
          trip_type: form.trip_type,
        },
      },
    });
  }

  const money = (value, currency = "VND") =>
    new Intl.NumberFormat("vi-VN", {
      style: "currency",
      currency,
    }).format(Number(value || 0));

  return (
    <main className="user-flight-search">
      <header className="ufs-heading">
        <span>DVMB AIR / KHÁCH HÀNG</span>
        <h1>Tìm chuyến bay</h1>
        <p>Tìm kiếm hành trình và giá vé từ hệ thống Duffel.</p>
      </header>

      <form className="ufs-form" onSubmit={searchFlights}>
        <div className="ufs-trip">
          <label>
            <input
              type="radio"
              name="trip_type"
              value="round"
              checked={form.trip_type === "round"}
              onChange={change}
            />
            Khứ hồi
          </label>

          <label>
            <input
              type="radio"
              name="trip_type"
              value="oneway"
              checked={form.trip_type === "oneway"}
              onChange={change}
            />
            Một chiều
          </label>
        </div>

        <div className="ufs-fields">
          <label>
            Điểm đi
            <select name="from" value={form.from} onChange={change} required>
              <option value="">Chọn sân bay đi</option>
              {AIRPORTS.map((airport) => (
                <option
                  key={airport.code}
                  value={airport.code}
                  disabled={airport.code === form.to}
                >
                  {airport.label}
                </option>
              ))}
            </select>
          </label>

          <label>
            Điểm đến
            <select name="to" value={form.to} onChange={change} required>
              <option value="">Chọn sân bay đến</option>
              {AIRPORTS.map((airport) => (
                <option
                  key={airport.code}
                  value={airport.code}
                  disabled={airport.code === form.from}
                >
                  {airport.label}
                </option>
              ))}
            </select>
          </label>

          <label>
            Ngày đi
            <input
              type="date"
              name="departure"
              value={form.departure}
              onChange={change}
              min={today}
              required
            />
          </label>

          {form.trip_type === "round" && (
            <label>
              Ngày về
              <input
                type="date"
                name="return_date"
                value={form.return_date}
                onChange={change}
                min={form.departure ? addDays(form.departure, 1) : addDays(today, 1)}
                required
              />
            </label>
          )}

          <label>
            Số hành khách (tối đa 9)
            <input
              type="number"
              name="passengers"
              min="1"
              max="9"
              step="1"
              value={form.passengers}
              onChange={change}
              required
            />
          </label>

          <label>
            Hạng vé
            <select
              name="cabin_class"
              value={form.cabin_class}
              onChange={change}
            >
              <option value="economy">Phổ thông</option>
              <option value="premium_economy">Phổ thông đặc biệt</option>
              <option value="business">Thương gia</option>
              <option value="first">Hạng nhất</option>
            </select>
          </label>
        </div>

        <button className="ufs-submit" disabled={loading}>
          {loading ? "Đang tìm chuyến..." : "Tìm chuyến bay"}
        </button>
      </form>

      {error && <p className="ufs-message">{error}</p>}

      <section className="ufs-results">
        <h2>Kết quả tìm kiếm</h2>

        {flights.map((flight, index) => (
          <article className="ufs-flight" key={flight.offer_id || index}>
            <div>
              <strong>{flight.TenHang || "Hãng hàng không"}</strong>
              <p>{flight.SoHieuChuyenBay || "Chuyến bay Duffel"}</p>
            </div>

            <div className="ufs-route">
              <strong>{flight.IATADi || form.from}</strong>
              <span>→</span>
              <strong>{flight.IATADen || form.to}</strong>
            </div>

            <div>
              <strong>{money(flight.TongGia, flight.TienTe || "VND")}</strong>
              <p>{flight.CabinClass || form.cabin_class}</p>
              <p>{Number(form.passengers)} hành khách</p>
            </div>

            <button type="button" onClick={() => selectFlight(flight)}>
              Chọn chuyến
            </button>
          </article>
        ))}
      </section>
    </main>
  );
}
