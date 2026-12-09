import { useMemo, useState } from "react";
import { useLocation, useNavigate } from "react-router-dom";
import "./FlightSearch.css";

const AIRPORTS = [
  { code: "SGN", label: "TP. Hồ Chí Minh – Tân Sơn Nhất (SGN)" },
  { code: "HAN", label: "Hà Nội – Nội Bài (HAN)" },
  { code: "DAD", label: "Đà Nẵng – Đà Nẵng (DAD)" },
  { code: "PQC", label: "Phú Quốc – Phú Quốc (PQC)" },
  { code: "CXR", label: "Nha Trang – Cam Ranh (CXR)" },
];

const TIME_OPTIONS = [
  { value: "any", label: "Tất cả khung giờ" },
  { value: "early_morning", label: "Sáng sớm (00:00–06:00)" },
  { value: "morning", label: "Buổi sáng (06:00–12:00)" },
  { value: "afternoon", label: "Buổi chiều (12:00–18:00)" },
  { value: "evening", label: "Buổi tối (18:00–24:00)" },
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

function readSavedSearch() {
  try {
    const saved = JSON.parse(sessionStorage.getItem("dvmb_flight_search") || "null");
    if (!saved?.search || Date.now() - Number(saved.savedAt) > 7200000) return {};
    return saved.search;
  } catch {
    return {};
  }
}

export default function FlightSearch() {
  const navigate = useNavigate();
  const location = useLocation();
  const today = localDateValue();
  const savedSearch = useMemo(() => readSavedSearch(), []);
  const routeSearch = location.state?.search || location.state || {};

  const [form, setForm] = useState(() => {
    const initial = { ...savedSearch, ...routeSearch };
    const returnDate = initial.returnDate || initial.return_date || "";
    return {
      from: initial.from || "SGN",
      to: initial.to || "HAN",
      departure: initial.departure || "",
      returnDate,
      trip: initial.trip || "round",
      passengers: Number(initial.passengers || 1),
      cabinClass: initial.cabinClass || initial.cabin_class || "economy",
      departureTime: initial.departureTime || "any",
    };
  });
  const [error, setError] = useState("");

  function change(event) {
    const { name, value } = event.target;
    setForm((previous) => {
      const next = { ...previous, [name]: value };
      if (name === "departure" && next.returnDate && next.returnDate <= value) {
        next.returnDate = "";
      }
      return next;
    });
    setError("");
  }

  function submitSearch(event) {
    event.preventDefault();
    setError("");

    const passengerCount = Number(form.passengers);
    if (!form.from || !form.to || form.from === form.to) {
      setError("Vui lòng chọn điểm đi và điểm đến khác nhau.");
      return;
    }
    if (!form.departure || form.departure < today) {
      setError("Vui lòng chọn ngày khởi hành hợp lệ.");
      return;
    }
    if (!Number.isInteger(passengerCount) || passengerCount < 1 || passengerCount > 9) {
      setError("Số hành khách phải từ 1 đến 9 người.");
      return;
    }
    if (form.trip === "round" && (!form.returnDate || form.returnDate <= form.departure)) {
      setError("Ngày về phải sau ngày đi ít nhất một ngày.");
      return;
    }

    const fromAirport = AIRPORTS.find((airport) => airport.code === form.from);
    const toAirport = AIRPORTS.find((airport) => airport.code === form.to);
    const search = {
      from: form.from,
      to: form.to,
      fromLabel: fromAirport?.label || form.from,
      toLabel: toAirport?.label || form.to,
      departure: form.departure,
      returnDate: form.trip === "round" ? form.returnDate : "",
      passengers: passengerCount,
      trip: form.trip,
      cabinClass: form.cabinClass,
      departureTime: form.departureTime,
    };

    try {
      sessionStorage.setItem(
        "dvmb_flight_search",
        JSON.stringify({ savedAt: Date.now(), search })
      );
    } catch {
      // Tiếp tục tìm kiếm nếu trình duyệt không cho lưu session.
    }

    navigate("/user/flight-results", { state: search });
  }

  return (
    <main className="user-flight-search">
      <header className="ufs-heading">
        <span>DVMB AIR / KHÁCH HÀNG</span>
        <h1>Tìm chuyến bay</h1>
        <p>Chọn hành trình trước. Hệ thống sẽ yêu cầu ngày sinh hành khách để tìm Offer đúng nhóm tuổi.</p>
      </header>

      <form className="ufs-form" onSubmit={submitSearch}>
        <div className="ufs-trip">
          <label>
            <input
              type="radio"
              name="trip"
              value="round"
              checked={form.trip === "round"}
              onChange={change}
            />
            Khứ hồi
          </label>
          <label>
            <input
              type="radio"
              name="trip"
              value="oneway"
              checked={form.trip === "oneway"}
              onChange={change}
            />
            Một chiều
          </label>
        </div>

        <div className="ufs-fields">
          <label>
            Điểm đi
            <select name="from" value={form.from} onChange={change} required>
              {AIRPORTS.map((airport) => (
                <option key={airport.code} value={airport.code} disabled={airport.code === form.to}>
                  {airport.label}
                </option>
              ))}
            </select>
          </label>
          <label>
            Điểm đến
            <select name="to" value={form.to} onChange={change} required>
              {AIRPORTS.map((airport) => (
                <option key={airport.code} value={airport.code} disabled={airport.code === form.from}>
                  {airport.label}
                </option>
              ))}
            </select>
          </label>
          <label>
            Ngày đi
            <input type="date" name="departure" value={form.departure} onChange={change} min={today} required />
          </label>
          {form.trip === "round" && (
            <label>
              Ngày về
              <input
                type="date"
                name="returnDate"
                value={form.returnDate}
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
            <select name="cabinClass" value={form.cabinClass} onChange={change}>
              <option value="economy">Phổ thông</option>
              <option value="premium_economy">Phổ thông đặc biệt</option>
              <option value="business">Thương gia</option>
              <option value="first">Hạng nhất</option>
            </select>
          </label>
          <label>
            Khung giờ khởi hành
            <select name="departureTime" value={form.departureTime} onChange={change}>
              {TIME_OPTIONS.map((option) => (
                <option key={option.value} value={option.value}>{option.label}</option>
              ))}
            </select>
          </label>
        </div>

        {error && <p className="ufs-message" role="alert">{error}</p>}
        <button className="ufs-submit" type="submit">Tiếp tục nhập hành khách</button>
      </form>
    </main>
  );
}
