import { useState } from "react";
import { useNavigate } from "react-router-dom";
import "./FlightSearch.css";

const API = (
  import.meta.env.VITE_API_BASE_URL || "http://127.0.0.1:8000"
).replace(/\/$/, "");

export default function FlightSearch() {
  const navigate = useNavigate();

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

      if (number !== "" && (number < 1 || number > 10)) {
        return;
      }

      setForm((prev) => ({ ...prev, passengers: number }));
      return;
    }

    setForm((prev) => ({ ...prev, [name]: value }));
  }

  async function searchFlights(e) {
    e.preventDefault();
    setError("");
    setFlights([]);

    const passengerCount = Number(form.passengers);

    if (!Number.isInteger(passengerCount) || passengerCount < 1 || passengerCount > 10) {
      setError("Số hành khách phải từ 1 đến 10 người.");
      return;
    }

    if (form.from.trim().toUpperCase() === form.to.trim().toUpperCase()) {
      setError("Điểm đi và điểm đến không được trùng nhau.");
      return;
    }

    if (
      form.trip_type === "round" &&
      form.return_date < form.departure
    ) {
      setError("Ngày về phải bằng hoặc sau ngày đi.");
      return;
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
          from: form.from.trim().toUpperCase(),
          to: form.to.trim().toUpperCase(),
          departure: form.departure,
          return_date:
            form.trip_type === "round" ? form.return_date : null,
          passengers: passengerCount,
          cabin_class: form.cabin_class,
          trip_type: form.trip_type,
        }),
      });

      const result = await response.json();

      if (!response.ok || !result.success) {
        throw new Error(result.message || "Không thể tìm chuyến bay.");
      }

      setFlights(result.data || []);

      if (!result.data?.length) {
        setError("Không tìm thấy chuyến bay phù hợp.");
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
            Điểm đi (IATA)
            <input
              name="from"
              maxLength="3"
              value={form.from}
              onChange={change}
              required
            />
          </label>

          <label>
            Điểm đến (IATA)
            <input
              name="to"
              maxLength="3"
              value={form.to}
              onChange={change}
              required
            />
          </label>

          <label>
            Ngày đi
            <input
              type="date"
              name="departure"
              value={form.departure}
              onChange={change}
              min={new Date().toISOString().slice(0, 10)}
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
                min={
                  form.departure ||
                  new Date().toISOString().slice(0, 10)
                }
                required
              />
            </label>
          )}

          <label>
            Số hành khách (tối đa 10)
            <input
              type="number"
              name="passengers"
              min="1"
              max="10"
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
              <option value="premium_economy">
                Phổ thông đặc biệt
              </option>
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
          <article
            className="ufs-flight"
            key={flight.offer_id || index}
          >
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
              <strong>
                {money(flight.TongGia, flight.TienTe || "VND")}
              </strong>
              <p>{flight.CabinClass || form.cabin_class}</p>
              <p>{Number(form.passengers)} hành khách</p>
            </div>

            <button
              type="button"
              onClick={() => selectFlight(flight)}
            >
              Chọn chuyến
            </button>
          </article>
        ))}
      </section>
    </main>
  );
}