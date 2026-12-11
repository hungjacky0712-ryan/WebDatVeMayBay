import { useEffect, useMemo, useState } from "react";
import { useLocation, useNavigate } from "react-router-dom";
import "./FlightResults.css";
import "./user/Booking.css";

const API = (
  import.meta.env.VITE_API_BASE_URL || "http://127.0.0.1:8000"
).replace(/\/+$/, "");

const PAGE_SIZE = 20;

const CABIN_LABELS = {
  economy: "Phổ thông (Economy)",
  premium_economy: "Phổ thông đặc biệt (Premium Economy)",
  business: "Thương gia (Business)",
  first: "Hạng nhất (First)",
};

const TIME_LABELS = {
  any: "Tất cả khung giờ",
  early_morning: "Sáng sớm (00:00 - 06:00)",
  morning: "Buổi sáng (06:00 - 12:00)",
  afternoon: "Buổi chiều (12:00 - 18:00)",
  evening: "Buổi tối (18:00 - 24:00)",
};

const getIATACode = (value) => {
  if (!value) return "";
  const text = String(value).trim();
  const match = text.match(/\(([A-Za-z]{3})\)/);
  return match ? match[1].toUpperCase() : text.toUpperCase();
};

const readSavedSearch = () => {
  try {
    const saved = JSON.parse(
      sessionStorage.getItem("dvmb_flight_search") || "null"
    );
    if (
      !saved?.search ||
      !Number.isFinite(Number(saved.savedAt)) ||
      Date.now() - Number(saved.savedAt) > 2 * 60 * 60 * 1000
    ) {
      return {};
    }
    return saved.search;
  } catch {
    return {};
  }
};

const saveSearch = (search) => {
  if (!search?.from || !search?.to || !search?.departure) return;

  const criteria = {
    from: search.from,
    to: search.to,
    fromLabel: search.fromLabel || search.from,
    toLabel: search.toLabel || search.to,
    departure: search.departure,
    returnDate: search.returnDate || "",
    passengers: Math.min(9, Math.max(1, Number(search.passengers) || 1)),
    trip: search.trip || (search.returnDate ? "round" : "oneway"),
    cabinClass: search.cabinClass || "economy",
    departureTime: search.departureTime || "any",
  };

  try {
    sessionStorage.setItem(
      "dvmb_flight_search",
      JSON.stringify({ savedAt: Date.now(), search: criteria })
    );
  } catch {
    // Không làm gián đoạn thao tác tìm chuyến nếu sessionStorage không khả dụng.
  }
};

const removeDuplicateOffers = (offers) => {
  const seen = new Set();
  return offers.filter((flight) => {
    const id = String(flight?.offer_id || "").trim();
    if (!id || seen.has(id)) return false;
    seen.add(id);
    return true;
  });
};

const getFlightPrice = (flight) => {
  const fares = Array.isArray(flight.GiaVe) ? flight.GiaVe : [];
  if (!fares.length) return Number.MAX_SAFE_INTEGER;

  return Math.min(
    ...fares.map((fare) => {
      const price = Number(fare.GiaVe);
      return Number.isFinite(price) ? price : Number.MAX_SAFE_INTEGER;
    })
  );
};

const getHour = (value) => {
  if (!value) return null;
  const match = String(value).match(/T(\d{2}):(\d{2})/);
  if (match) return Number(match[1]);

  const date = new Date(value);
  return Number.isNaN(date.getTime()) ? null : date.getHours();
};

const matchesTime = (flight, filter) => {
  if (!filter || filter === "any") return true;
  const hour = getHour(flight.GioKhoiHanh);
  if (hour === null) return false;

  switch (filter) {
    case "early_morning": return hour >= 0 && hour < 6;
    case "morning": return hour >= 6 && hour < 12;
    case "afternoon": return hour >= 12 && hour < 18;
    case "evening": return hour >= 18 && hour < 24;
    default: return true;
  }
};

function FlightResults() {
  const location = useLocation();
  const navigate = useNavigate();
  const isUserRoute = location.pathname.startsWith("/user/");

  const nestedSearch =
    location.state?.search && typeof location.state.search === "object"
      ? location.state.search
      : {};

  const routeSearch = { ...nestedSearch, ...(location.state || {}) };
  delete routeSearch.search;

  const validRouteSearch = Object.fromEntries(
    Object.entries(routeSearch).filter(
      ([, value]) => value !== undefined && value !== null && value !== ""
    )
  );

  const search = { ...readSavedSearch(), ...validRouteSearch };

  const from = search.from;
  const to = search.to;
  const departure = search.departure;
  const returnDate = search.returnDate || "";
  const passengerCount = Math.min(
    9,
    Math.max(1, Math.trunc(Number(search.passengers) || 1))
  );
  const cabinClass = search.cabinClass || "economy";
  const departureTime = search.departureTime || "any";

  const [flights, setFlights] = useState([]);
  const [loading, setLoading] = useState(true);
  const [error, setError] = useState("");
  const [sortBy, setSortBy] = useState("departure");
  const [displayCount, setDisplayCount] = useState(PAGE_SIZE);
  const [retryKey, setRetryKey] = useState(0);

  useEffect(() => {
    saveSearch({
      from,
      to,
      fromLabel: search.fromLabel,
      toLabel: search.toLabel,
      departure,
      returnDate,
      passengers: passengerCount,
      trip: search.trip,
      cabinClass,
      departureTime,
    });
  }, [
    from,
    to,
    departure,
    returnDate,
    passengerCount,
    cabinClass,
    departureTime,
    search.fromLabel,
    search.toLabel,
    search.trip,
  ]);

  // Một lần gọi Duffel cho mỗi bộ tiêu chí tìm kiếm.
  // Không gửi passenger_ages; Duffel nhận số lượng hành khách adult.
  // Ngày sinh/giấy tờ chỉ được nhập sau khi khách chọn Offer ở Booking.jsx.
  useEffect(() => {
    let cancelled = false;

    async function fetchOffers() {
      if (!from || !to || !departure) {
        setFlights([]);
        setError("Thiếu thông tin hành trình. Vui lòng quay lại trang tìm kiếm.");
        setLoading(false);
        return;
      }

      setLoading(true);
      setError("");
      setFlights([]);
      setDisplayCount(PAGE_SIZE);

      const payload = {
        from: getIATACode(from),
        to: getIATACode(to),
        departure,
        return_date: returnDate || null,
        passengers: passengerCount,
        cabin_class: cabinClass,
      };

      try {
        const response = await fetch(`${API}/api/duffel/flights/search`, {
          method: "POST",
          headers: {
            Accept: "application/json",
            "Content-Type": "application/json",
          },
          body: JSON.stringify(payload),
        });

        const result = await response.json().catch(() => ({}));

        if (!response.ok || result.success !== true) {
          const validation = result.errors
            ? Object.entries(result.errors)
                .map(([field, messages]) =>
                  `${field}: ${Array.isArray(messages) ? messages.join(", ") : String(messages)}`
                )
                .join("\n")
            : "";

          throw new Error(
            validation ||
              result.message ||
              `Không thể tìm chuyến bay (HTTP ${response.status}).`
          );
        }

        if (!cancelled) {
          setFlights(Array.isArray(result.data) ? result.data : []);
        }
      } catch (err) {
        if (!cancelled) {
          setFlights([]);
          setError(
            err.message === "Failed to fetch"
              ? "Không thể kết nối máy chủ DVMB Air."
              : err.message || "Không thể tìm chuyến bay."
          );
        }
      } finally {
        if (!cancelled) setLoading(false);
      }
    }

    fetchOffers();

    return () => {
      cancelled = true;
    };
  }, [from, to, departure, returnDate, passengerCount, cabinClass, retryKey]);

  const formatTime = (value) => {
    if (!value) return "--:--";
    const match = String(value).match(/T(\d{2}):(\d{2})/);
    if (match) return `${match[1]}:${match[2]}`;

    const date = new Date(value);
    return Number.isNaN(date.getTime())
      ? "--:--"
      : date.toLocaleTimeString("vi-VN", {
          hour: "2-digit",
          minute: "2-digit",
          hour12: false,
        });
  };

  const formatDate = (value) => {
    if (!value) return "";
    const match = String(value).match(/^(\d{4})-(\d{2})-(\d{2})/);
    if (match) return `${match[3]}/${match[2]}/${match[1]}`;

    const date = new Date(value);
    return Number.isNaN(date.getTime()) ? "" : date.toLocaleDateString("vi-VN");
  };

  const getDuration = (start, end) => {
    if (!start || !end) return "Chưa cập nhật";
    const minutes = Math.round((new Date(end) - new Date(start)) / 60000);
    if (!Number.isFinite(minutes) || minutes <= 0) return "Chưa cập nhật";

    const hours = Math.floor(minutes / 60);
    const remaining = minutes % 60;
    return `${hours ? `${hours} giờ ` : ""}${remaining} phút`;
  };

  const getStopLabel = (segmentCount) => {
    const count = Number(segmentCount);
    if (!Number.isFinite(count) || count <= 0) return "Chưa cập nhật";
    const stops = Math.max(0, count - 1);
    if (stops === 0) return "Bay thẳng";
    return `${stops} điểm dừng`;
  };

  const formatPrice = (value, currency) => {
    const amount = Number(value);
    if (!Number.isFinite(amount)) return "Chưa có giá";

    return `${amount.toLocaleString("vi-VN", {
      minimumFractionDigits: 0,
      maximumFractionDigits: 0,
    })} ${currency || ""}`.trim();
  };

  const sortedFlights = useMemo(() => {
    const list = removeDuplicateOffers(flights).filter((flight) =>
      matchesTime(flight, departureTime)
    );

    return [...list].sort((a, b) => {
      if (sortBy === "arrival") {
        return new Date(a.GioDen) - new Date(b.GioDen);
      }
      if (sortBy === "price") {
        return getFlightPrice(a) - getFlightPrice(b);
      }
      return new Date(a.GioKhoiHanh) - new Date(b.GioKhoiHanh);
    });
  }, [flights, sortBy, departureTime]);

  function handleSelectFlight(flight, fare) {
    const offerId = String(flight?.offer_id || "").trim();
    const snapshotToken = String(flight?.snapshot_token || "").trim();

    if (!offerId) {
      setError("Chuyến bay không có mã Offer hợp lệ từ Duffel.");
      return;
    }

    if (!snapshotToken) {
      setError("Offer thiếu mã đối chiếu giá an toàn. Vui lòng tìm chuyến mới.");
      return;
    }

    if (!fare || !Number.isFinite(Number(fare.GiaVe)) || Number(fare.GiaVe) <= 0) {
      setError("Offer chưa có giá hợp lệ. Vui lòng chọn chuyến khác.");
      return;
    }

    navigate("/user/booking", {
      state: {
        flight: {
          ...flight,
          passengerCount,
          SelectedFare: fare,
          trip_type: returnDate ? "round_trip" : "one_way",
        },
        search: {
          from,
          to,
          fromLabel: search.fromLabel || from,
          toLabel: search.toLabel || to,
          departure,
          returnDate,
          passengers: passengerCount,
          cabinClass,
          departureTime,
          trip: search.trip || (returnDate ? "round" : "oneway"),
        },
        offerId,
        snapshotToken,
        selectedFare: fare,
        selectionMessage: "Bạn đã chọn chuyến bay thành công. Vui lòng nhập thông tin hành khách để tiếp tục.",
      },
    });
  }

  const renderReturnFlight = (back) => {
    if (!back) return null;

    return (
      <div className="return-flight-info">
        <strong className="return-flight-title">↩ Chiều về</strong>
        <div className="return-flight-times">
          <div>
            <strong>{formatTime(back.GioKhoiHanh)}</strong>
            <small>{back.IATADi || "--"}</small>
            <small>{formatDate(back.GioKhoiHanh)}</small>
          </div>
          <div className="return-flight-duration">
            <small>{getDuration(back.GioKhoiHanh, back.GioDen)}</small>
            <div className="flight-line"></div>
            <small>{getStopLabel(back.SoChang)}</small>
          </div>
          <div>
            <strong>{formatTime(back.GioDen)}</strong>
            <small>{back.IATADen || "--"}</small>
            <small>{formatDate(back.GioDen)}</small>
          </div>
        </div>
      </div>
    );
  };

  return (
    <main className="results-page">
      <button
        type="button"
        className="back-btn"
        onClick={() => navigate(isUserRoute ? "/user/flights" : "/")}
      >
        {isUserRoute ? "← Quay lại tìm kiếm" : "← Quay lại trang chủ"}
      </button>

      <div className="results-heading">
        <span className="eyebrow">DVMB AIR - KẾT QUẢ TÌM KIẾM</span>
        <h1>Chuyến bay phù hợp với bạn</h1>
        <p>{search.fromLabel || from || "—"} → {search.toLabel || to || "—"}</p>
        <p>
          Ngày đi: {departure || "—"}
          {returnDate ? ` · Ngày về: ${returnDate}` : ""}
          {" · "}Hành khách: {passengerCount}
        </p>
        <p>Hạng vé: {CABIN_LABELS[cabinClass] || cabinClass}</p>
        <p>Khung giờ: {TIME_LABELS[departureTime] || "Tất cả"}</p>
        {!loading && !error && (
          <p>Tìm thấy {sortedFlights.length} chuyến bay phù hợp từ Duffel.</p>
        )}
      </div>

      {!loading && !error && sortedFlights.length > 0 && (
        <div className="flight-sort">
          <label htmlFor="flight-sort">Sắp xếp theo:</label>
          <select
            id="flight-sort"
            value={sortBy}
            onChange={(event) => setSortBy(event.target.value)}
          >
            <option value="departure">Giờ khởi hành</option>
            <option value="arrival">Giờ đến</option>
            <option value="price">Giá thấp nhất</option>
          </select>
        </div>
      )}

      {loading && (
        <div className="flight-message">
          Đang tìm chuyến bay từ hệ thống Duffel...
        </div>
      )}

      {!loading && error && (
        <div className="flight-message flight-error" role="alert">
          <p>{error}</p>
          <button
            type="button"
            onClick={() => setRetryKey((value) => value + 1)}
          >
            Tìm lại chuyến bay
          </button>
        </div>
      )}

      {!loading && !error && sortedFlights.length === 0 && (
        <div className="flight-message">
          <h3>Không tìm thấy chuyến bay phù hợp</h3>
          <p>
            Duffel hiện chưa trả về chuyến phù hợp với hành trình và điều kiện tìm kiếm.
          </p>
          <button
            type="button"
            onClick={() => navigate(isUserRoute ? "/user/flights" : "/")}
          >
            Thay đổi tìm kiếm
          </button>
        </div>
      )}

      {!loading && !error && sortedFlights.length > 0 && (
        <>
          <div className="flight-list">
            {sortedFlights.slice(0, displayCount).map((flight, index) => {
              const fares = Array.isArray(flight.GiaVe)
                ? [...flight.GiaVe].sort(
                    (a, b) => Number(a.GiaVe) - Number(b.GiaVe)
                  )
                : [];
              const fare = fares[0];
              const available = fare?.SoGheConTrong;
              const soldOut =
                available !== null &&
                available !== undefined &&
                Number.isFinite(Number(available)) &&
                Number(available) < passengerCount;

              return (
                <article
                  className="flight-card"
                  key={flight.offer_id || `${flight.SoHieuChuyenBay}-${index}`}
                >
                  <div className="airline-info">
                    <div className="airline-logo">✈</div>
                    <div>
                      <strong>{flight.TenHang || "Chưa cập nhật hãng"}</strong>
                      <small>{flight.SoHieuChuyenBay || "Chưa có số hiệu"}</small>
                    </div>
                  </div>

                  <div className="flight-time">
                    <strong>{formatTime(flight.GioKhoiHanh)}</strong>
                    <small>{flight.IATADi || "--"}</small>
                    <small>{formatDate(flight.GioKhoiHanh)}</small>
                  </div>

                  <div className="flight-duration">
                    <small>{getDuration(flight.GioKhoiHanh, flight.GioDen)}</small>
                    <div className="flight-line"></div>
                    <small>{getStopLabel(flight.SoChang)}</small>
                  </div>

                  <div className="flight-time">
                    <strong>{formatTime(flight.GioDen)}</strong>
                    <small>{flight.IATADen || "--"}</small>
                    <small>{formatDate(flight.GioDen)}</small>
                  </div>

                  {renderReturnFlight(flight.ChieuVe)}

                  <div className="flight-fares">
                    <div className="flight-fares-heading">
                      <div>
                        <small>Giá vé từ</small>
                        <strong>
                          {fare
                            ? formatPrice(fare.GiaVe, fare.TienTe)
                            : "Chưa có giá"}
                        </strong>
                      </div>
                      <small>Thông tin từ Duffel</small>
                    </div>

                    <div className="fare-options">
                      {fare ? (
                        <div className="fare-option">
                          <div className="fare-option-info">
                            <strong>
                              {fare.TenHangVe || CABIN_LABELS[cabinClass]}
                            </strong>
                            <span>
                              Hành lý: {fare.HanhLyKg != null ? `${fare.HanhLyKg} kg` : "Theo điều kiện vé"}
                            </span>
                            <span>
                              Số ghế: {available != null ? `Còn ${available}` : "Kiểm tra lại khi đặt"}
                            </span>
                          </div>

                          <div className="fare-option-action">
                            <strong>{formatPrice(fare.GiaVe, fare.TienTe)}</strong>
                            <button
                              type="button"
                              disabled={soldOut || !flight.offer_id || !flight.snapshot_token}
                              onClick={() => handleSelectFlight(flight, fare)}
                            >
                              {!flight.offer_id
                                ? "Thiếu mã Offer"
                                : !flight.snapshot_token
                                  ? "Thiếu dữ liệu giá"
                                  : soldOut
                                    ? "Không đủ ghế theo dữ liệu"
                                    : "Chọn chuyến bay"}
                            </button>
                          </div>
                        </div>
                      ) : (
                        <p>Offer chưa có thông tin giá hợp lệ.</p>
                      )}
                    </div>
                  </div>

                  <p className="booking-description">
                    Chọn chuyến sẽ chuyển sang trang đặt vé để nhập thông tin hành khách.
                    Chuyến bay chưa được hãng xác nhận hoặc giữ chỗ.
                  </p>
                </article>
              );
            })}
          </div>

          {displayCount < sortedFlights.length && (
            <div className="flight-message">
              <p>Đang hiển thị {Math.min(displayCount, sortedFlights.length)} / {sortedFlights.length} chuyến bay</p>
              <button
                type="button"
                onClick={() => setDisplayCount((value) => value + PAGE_SIZE)}
              >
                Xem thêm chuyến bay
              </button>
            </div>
          )}
        </>
      )}
    </main>
  );
}

export default FlightResults;
