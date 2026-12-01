import { useState } from "react";
import "./FlightLookup.css";

const API = (import.meta.env.VITE_API_BASE_URL || "http://127.0.0.1:8000").replace(/\/$/, "");

const formatMoney = (amount, currency = "VND") => {
  const value = Number(amount);
  if (!Number.isFinite(value)) return "—";
  return new Intl.NumberFormat("vi-VN", {
    style: "currency",
    currency: currency || "VND",
    maximumFractionDigits: 0,
  }).format(value);
};

const formatDate = (value) => {
  if (!value) return "—";
  const date = new Date(value);
  return Number.isNaN(date.getTime()) ? value : date.toLocaleString("vi-VN");
};

export default function FlightLookup() {
  const [form, setForm] = useState({
    from: "SGN",
    to: "HAN",
    departure: "",
    passengers: 1,
    cabin_class: "economy",
  });
  const [flights, setFlights] = useState([]);
  const [loading, setLoading] = useState(false);
  const [error, setError] = useState("");
  const [message, setMessage] = useState("");

  const update = (key, value) => setForm((old) => ({ ...old, [key]: value }));

  const searchFlights = async (event) => {
    event.preventDefault();
    setError("");
    setMessage("");
    setFlights([]);

    if (!/^[A-Z]{3}$/.test(form.from) || !/^[A-Z]{3}$/.test(form.to)) {
      setError("Mã sân bay phải gồm đúng 3 chữ cái IATA.");
      return;
    }
    if (form.from === form.to) {
      setError("Sân bay đi và sân bay đến không được trùng nhau.");
      return;
    }
    if (!form.departure) {
      setError("Vui lòng chọn ngày khởi hành.");
      return;
    }

    setLoading(true);
    try {
      const token = sessionStorage.getItem("admin_token");
      const response = await fetch(`${API}/api/duffel/flights/search`, {
        method: "POST",
        headers: {
          Accept: "application/json",
          "Content-Type": "application/json",
          ...(token ? { Authorization: `Bearer ${token}` } : {}),
        },
        body: JSON.stringify(form),
      });

      const result = await response.json();
      if (!response.ok || result.success === false) {
        throw new Error(result.message || `Không thể tìm chuyến bay (HTTP ${response.status}).`);
      }

      setFlights(Array.isArray(result.data) ? result.data : []);
      setMessage(result.message || "Đã nhận kết quả từ Duffel.");
    } catch (err) {
      setError(err.message || "Không thể kết nối dịch vụ tìm chuyến bay.");
    } finally {
      setLoading(false);
    }
  };

  return (
    <main className="flight-lookup">
      <header className="flight-lookup-heading">
        <div>
          <span>DVMB AIR / ADMIN</span>
          <h1>Tra cứu chuyến bay</h1>
          <p>Tìm kiếm hành trình trực tiếp qua dịch vụ Duffel.</p>
        </div>
        <div className="flight-provider">DUFFEL API</div>
      </header>

      <form className="flight-search-form" onSubmit={searchFlights}>
        <div className="flight-form-grid">
          <label>
            Sân bay đi (IATA)
            <input maxLength="3" value={form.from}
              onChange={(e) => update("from", e.target.value.toUpperCase())}
              placeholder="SGN" required />
          </label>
          <label>
            Sân bay đến (IATA)
            <input maxLength="3" value={form.to}
              onChange={(e) => update("to", e.target.value.toUpperCase())}
              placeholder="HAN" required />
          </label>
          <label>
            Ngày khởi hành
            <input type="date" value={form.departure}
              min={new Date().toLocaleDateString("en-CA")}
              onChange={(e) => update("departure", e.target.value)} required />
          </label>
          <label>
            Số hành khách
            <select value={form.passengers}
              onChange={(e) => update("passengers", Number(e.target.value))}>
              {[1, 2, 3, 4, 5, 6, 7, 8, 9].map((n) =>
                <option key={n} value={n}>{n} hành khách</option>
              )}
            </select>
          </label>
          <label>
            Hạng ghế
            <select value={form.cabin_class}
              onChange={(e) => update("cabin_class", e.target.value)}>
              <option value="economy">Phổ thông</option>
              <option value="premium_economy">Phổ thông đặc biệt</option>
              <option value="business">Thương gia</option>
              <option value="first">Hạng nhất</option>
            </select>
          </label>
        </div>
        <button className="flight-search-button" disabled={loading}>
          {loading ? "Đang tìm chuyến bay..." : "Tìm chuyến bay"}
        </button>
      </form>

      {error && <div className="flight-alert flight-alert-error">{error}</div>}
      {message && !error && <div className="flight-alert">{message}</div>}

      <section className="flight-results">
        <div className="flight-results-head">
          <div>
            <h2>Kết quả tìm kiếm</h2>
            <p>{flights.length} lựa chọn được trả về từ nhà cung cấp</p>
          </div>
        </div>

        {!loading && flights.length === 0 && !error && (
          <div className="flight-empty">
            Nhập hành trình và ngày khởi hành để tra cứu dữ liệu chuyến bay.
          </div>
        )}

        {flights.map((flight, index) => (
          <article className="flight-result-card" key={flight.offer_id || flight.MaChuyenBay || index}>
            <div className="flight-result-top">
              <strong>{flight.TenHang || flight.HangHangKhong || "Hãng hàng không"}</strong>
              <span>{flight.SoHieuChuyenBay || "Chưa có số hiệu"}</span>
            </div>

            <div className="flight-route">
              <div>
                <strong>{flight.IATADi || flight.SanBayDi || form.from}</strong>
                <span>{formatDate(flight.GioKhoiHanh)}</span>
              </div>
              <div className="flight-route-middle">
                <span>{flight.SoDiemDung === 0 ? "Bay thẳng" :
                  flight.SoDiemDung != null ? `${flight.SoDiemDung} điểm dừng` : "Hành trình"}</span>
                <div></div>
                <small>{flight.SoChang != null ? `${flight.SoChang} chặng` : ""}</small>
              </div>
              <div>
                <strong>{flight.IATADen || flight.SanBayDen || form.to}</strong>
                <span>{formatDate(flight.GioDen)}</span>
              </div>
            </div>

            {Array.isArray(flight.CacChangBay) && flight.CacChangBay.length > 0 && (
              <details className="flight-segments">
                <summary>Chi tiết các chặng bay ({flight.CacChangBay.length})</summary>
                {flight.CacChangBay.map((segment, i) => (
                  <div className="flight-segment" key={`${segment.SoHieuChuyenBay || "segment"}-${i}`}>
                    <strong>{segment.HangHangKhong || "Hãng bay"} {segment.SoHieuChuyenBay || ""}</strong>
                    <span>{segment.SanBayDi || "—"} → {segment.SanBayDen || "—"}</span>
                    <small>{formatDate(segment.GioKhoiHanh)} – {formatDate(segment.GioDen)}</small>
                  </div>
                ))}
              </details>
            )}

            <div className="flight-result-bottom">
              <span>Giá tham khảo từ Duffel</span>
              <strong>{formatMoney(flight.TongGia, flight.TienTe || "VND")}</strong>
            </div>

            {Array.isArray(flight.GiaVe) && flight.GiaVe.length > 0 && (
              <div className="flight-fares">
                {flight.GiaVe.map((fare, i) => (
                  <div key={fare.MaGiaVe || i}>
                    <span>{fare.TenHangVe || "Hạng vé"}</span>
                    <strong>{formatMoney(fare.GiaVe, fare.TienTe || flight.TienTe || "VND")}</strong>
                  </div>
                ))}
              </div>
            )}
          </article>
        ))}
      </section>
    </main>
  );
}
