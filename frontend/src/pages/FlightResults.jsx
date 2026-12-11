
import { useLocation, useNavigate } from "react-router-dom";
import { useEffect, useMemo, useState } from "react";
import "./FlightResults.css";
import "./user/Booking.css";

const API_BASE_URL = (
  import.meta.env.VITE_API_BASE_URL || "http://127.0.0.1:8000"
).replace(/\/+$/, "");

const INITIAL_DISPLAY = 20;

const CABIN_LABELS = {
  economy: "Phổ thông (Economy)",
  premium_economy: "Phổ thông đặc biệt (Premium Economy)",
  business: "Thương gia (Business)",
  first: "VIP / Hạng nhất (First)",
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

const removeDuplicateFlights = (list) => {
  const seen = new Set();

  return list.filter((flight) => {
    const offerId = String(flight?.offer_id || "").trim();

    if (!offerId || seen.has(offerId)) {
      return false;
    }

    seen.add(offerId);
    return true;
  });
};

const getPrice = (flight) => {
  const fares = Array.isArray(flight.GiaVe)
    ? flight.GiaVe
    : [];

  if (fares.length === 0) {
    return Number.MAX_SAFE_INTEGER;
  }

  return Math.min(
    ...fares.map((fare) => {
      const price = Number(fare.GiaVe);

      return Number.isFinite(price)
        ? price
        : Number.MAX_SAFE_INTEGER;
    })
  );
};

const getHour = (value) => {
  if (!value) return null;

  const match = String(value).match(/T(\d{2}):(\d{2})/);

  if (match) return Number(match[1]);

  const date = new Date(value);

  return Number.isNaN(date.getTime())
    ? null
    : date.getHours();
};

const matchesDepartureTime = (flight, departureTime) => {
  if (!departureTime || departureTime === "any") {
    return true;
  }

  const hour = getHour(flight.GioKhoiHanh);

  if (hour === null) return false;

  switch (departureTime) {
    case "early_morning":
      return hour >= 0 && hour < 6;

    case "morning":
      return hour >= 6 && hour < 12;

    case "afternoon":
      return hour >= 12 && hour < 18;

    case "evening":
      return hour >= 18 && hour < 24;

    default:
      return true;
  }
};

const readSavedFlightSearch = () => {
  try {
    const saved = JSON.parse(
      sessionStorage.getItem("dvmb_flight_search") || "null"
    );

    if (
      !saved?.search ||
      Date.now() - Number(saved.savedAt) > 7200000
    ) {
      return {};
    }

    return saved.search;
  } catch {
    return {};
  }
};

const saveSavedFlightSearch = (search) => {
  if (!search?.from || !search?.to || !search?.departure) {
    return;
  }

  const savedCriteria = {
    from: search.from,
    to: search.to,
    fromLabel: search.fromLabel || search.from,
    toLabel: search.toLabel || search.to,
    departure: search.departure,
    returnDate: search.returnDate || "",
    passengers: Number(search.passengers || 1),
    trip: search.trip || (search.returnDate ? "round" : "oneway"),
    cabinClass: search.cabinClass || "economy",
    departureTime: search.departureTime || "any",
  };

  try {
    sessionStorage.setItem(
      "dvmb_flight_search",
      JSON.stringify({
        savedAt: Date.now(),
        search: savedCriteria,
      })
    );
  } catch {
    // Không làm gián đoạn tìm kiếm nếu sessionStorage không khả dụng.
  }
};

function FlightResults() {
  const location = useLocation();
  const navigate = useNavigate();

  const isUserRoute = location.pathname.startsWith("/user/");

  const locationState = location.state || {};

  const nestedSearch =
    locationState.search &&
    typeof locationState.search === "object"
      ? locationState.search
      : {};

  const routeSearch = {
    ...nestedSearch,
    ...locationState,
  };

  delete routeSearch.search;

  const storedSearch = readSavedFlightSearch();

  const validRouteEntries = Object.fromEntries(
    Object.entries(routeSearch).filter(
      ([, value]) =>
        value !== undefined &&
        value !== null &&
        value !== ""
    )
  );

  const search = {
    ...storedSearch,
    ...validRouteEntries,
  };

  const cabinClass = search.cabinClass || "economy";
  const departureTime = search.departureTime || "any";

  const passengerCount = Math.min(
    9,
    Math.max(1, Math.trunc(Number(search.passengers) || 1))
  );

  const [flights, setFlights] = useState([]);
  const [loading, setLoading] = useState(true);
  const [error, setError] = useState("");
  const [sortBy, setSortBy] = useState("departure");
  const [displayCount, setDisplayCount] = useState(INITIAL_DISPLAY);
  const [retryCount, setRetryCount] = useState(0);

  useEffect(() => {
    saveSavedFlightSearch(search);
  }, [
    search.from,
    search.to,
    search.departure,
    search.returnDate,
    search.passengers,
    search.cabinClass,
    search.departureTime,
  ]);

  // Chỉ gọi Duffel theo tiêu chí hành trình.
  // Không gửi passenger_ages và không phụ thuộc ngày sinh.
  // Mỗi lần vào trang hoặc thay đổi tiêu chí tìm kiếm chỉ tạo một lần tìm kiếm.
  useEffect(() => {
    let cancelled = false;

    const fetchFlights = async () => {
      if (!search.from || !search.to || !search.departure) {
        setError(
          "Thiếu thông tin tìm kiếm. Vui lòng quay lại trang chủ."
        );
        setFlights([]);
        setLoading(false);
        return;
      }

      setLoading(true);
      setError("");
      setFlights([]);
      setDisplayCount(INITIAL_DISPLAY);

      try {
        const searchPayload = {
          from: getIATACode(search.from),
          to: getIATACode(search.to),
          departure: search.departure,
          return_date: search.returnDate || null,
          passengers: passengerCount,
          cabin_class: cabinClass,
        };

        // Cố ý không gửi passenger_ages.
        // Backend sẽ tạo nhóm hành khách type=adult.

        const response = await fetch(
          `${API_BASE_URL}/api/duffel/flights/search`,
          {
            method: "POST",
            headers: {
              "Content-Type": "application/json",
              Accept: "application/json",
            },
            body: JSON.stringify(searchPayload),
          }
        );

        let result;

        try {
          result = await response.json();
        } catch {
          throw new Error(
            "Máy chủ trả về dữ liệu tìm chuyến không hợp lệ."
          );
        }

        if (!response.ok || result?.success !== true) {
          const validationErrors = result?.errors
            ? Object.entries(result.errors)
                .map(([field, messages]) => {
                  const messageText = Array.isArray(messages)
                    ? messages.join(", ")
                    : String(messages);

                  return `${field}: ${messageText}`;
                })
                .join("\n")
            : "";

          throw new Error(
            validationErrors
              ? `${result.message || "Dữ liệu tìm kiếm không hợp lệ."}\n${validationErrors}`
              : result?.message || "Không thể tìm chuyến bay từ Duffel."
          );
        }

        if (!cancelled) {
          setFlights(
            Array.isArray(result.data)
              ? result.data
              : []
          );
        }
      } catch (err) {
        console.error("DUFFEL FLIGHT SEARCH ERROR:", err);

        if (!cancelled) {
          setFlights([]);
          setError(
            err.message === "Failed to fetch"
              ? "Không thể kết nối máy chủ Laravel."
              : err.message || "Đã xảy ra lỗi khi tìm chuyến bay."
          );
        }
      } finally {
        if (!cancelled) {
          setLoading(false);
        }
      }
    };

    fetchFlights();

    return () => {
      cancelled = true;
    };
  }, [
    search.from,
    search.to,
    search.departure,
    search.returnDate,
    passengerCount,
    cabinClass,
    retryCount,
  ]);

  const formatTime = (value) => {
    if (!value) return "--:--";

    const match = String(value).match(/T(\d{2}):(\d{2})/);

    if (match) {
      return `${match[1]}:${match[2]}`;
    }

    const date = new Date(value);

    if (Number.isNaN(date.getTime())) return "--:--";

    return date.toLocaleTimeString("vi-VN", {
      hour: "2-digit",
      minute: "2-digit",
      hour12: false,
    });
  };

  const formatDate = (value) => {
    if (!value) return "";

    const datePart = String(value).match(
      /^(\d{4})-(\d{2})-(\d{2})/
    );

    if (datePart) {
      return `${datePart[3]}/${datePart[2]}/${datePart[1]}`;
    }

    const date = new Date(value);

    if (Number.isNaN(date.getTime())) return "";

    return date.toLocaleDateString("vi-VN");
  };

  const getDuration = (start, end) => {
    if (!start || !end) return "Chưa cập nhật";

    const startTime = new Date(start);
    const endTime = new Date(end);

    const minutes = Math.round(
      (endTime - startTime) / 60000
    );

    if (!Number.isFinite(minutes) || minutes <= 0) {
      return "Chưa cập nhật";
    }

    const hours = Math.floor(minutes / 60);
    const remaining = minutes % 60;

    return `${hours > 0 ? `${hours} giờ ` : ""}${remaining} phút`;
  };

  const getStopLabel = (segments) => {
    const count = Number(segments);

    if (!Number.isFinite(count) || count <= 0) {
      return "Chưa cập nhật";
    }

    const stops = Math.max(0, count - 1);

    if (stops === 0) return "Bay thẳng";
    if (stops === 1) return "1 điểm dừng";

    return `${stops} điểm dừng`;
  };

  const formatPrice = (amount, currency) => {
    const number = Number(amount);

    if (!Number.isFinite(number)) return "Chưa có giá";

    return `${number.toLocaleString("vi-VN", {
      minimumFractionDigits: 2,
      maximumFractionDigits: 2,
    })} ${currency || ""}`.trim();
  };

  const sortedFlights = useMemo(() => {
    const uniqueFlights = removeDuplicateFlights(flights);

    const filteredFlights = uniqueFlights.filter((flight) =>
      matchesDepartureTime(flight, departureTime)
    );

    return [...filteredFlights].sort((a, b) => {
      if (sortBy === "departure") {
        return (
          new Date(a.GioKhoiHanh) - new Date(b.GioKhoiHanh)
        );
      }

      if (sortBy === "arrival") {
        return new Date(a.GioDen) - new Date(b.GioDen);
      }

      if (sortBy === "price") {
        return getPrice(a) - getPrice(b);
      }

      return 0;
    });
  }, [flights, sortBy, departureTime]);

  const visibleFlights = sortedFlights.slice(0, displayCount);

  const renderReturnFlight = (returnFlight) => {
    if (!returnFlight) return null;

    return (
      <div className="return-flight-info">
        <strong className="return-flight-title">
          ↩ Chiều về
        </strong>

        <div className="return-flight-times">
          <div>
            <strong>
              {formatTime(returnFlight.GioKhoiHanh)}
            </strong>

            <small>{returnFlight.IATADi || "--"}</small>

            <small>
              {formatDate(returnFlight.GioKhoiHanh)}
            </small>
          </div>

          <div className="return-flight-duration">
            <small>
              {getDuration(
                returnFlight.GioKhoiHanh,
                returnFlight.GioDen
              )}
            </small>

            <div className="flight-line"></div>

            <small>
              {getStopLabel(returnFlight.SoChang)}
            </small>
          </div>

          <div>
            <strong>
              {formatTime(returnFlight.GioDen)}
            </strong>

            <small>{returnFlight.IATADen || "--"}</small>

            <small>
              {formatDate(returnFlight.GioDen)}
            </small>
          </div>
        </div>
      </div>
    );
  };

  // Chọn Offer rồi chuyển sang Booking để nhập thông tin hành khách.
  function handleSelectFlight(flight, fare) {
    if (!flight?.offer_id) {
      setError("Chuyến bay không có mã Offer hợp lệ từ Duffel.");
      return;
    }

    if (
      !fare ||
      !Number.isFinite(Number(fare.GiaVe)) ||
      Number(fare.GiaVe) <= 0
    ) {
      setError("Offer chưa có giá hợp lệ. Vui lòng chọn chuyến khác.");
      return;
    }

    const selectedFlight = {
      ...flight,
      SelectedFare: fare,
      passengerCount,
      trip_type:
        search.trip_type ||
        (search.returnDate ? "round" : "one_way"),
    };

    navigate("/user/booking", {
      state: {
        flight: selectedFlight,
        search: {
          from: search.from,
          to: search.to,
          fromLabel: search.fromLabel || search.from,
          toLabel: search.toLabel || search.to,
          departure: search.departure,
          returnDate: search.returnDate || "",
          passengers: passengerCount,
          cabinClass,
          departureTime,
          trip: search.trip,
        },
        selectedFare: fare,
        offerId: flight.offer_id,
      },
    });
  }

  return (
    <main className="results-page">
      <button
        type="button"
        className="back-btn"
        onClick={() =>
          navigate(isUserRoute ? "/user/flights" : "/")
        }
      >
        {isUserRoute
          ? "← Quay lại tìm kiếm"
          : "← Quay lại trang chủ"}
      </button>

      <div className="results-heading">
        <span className="eyebrow">
          DVMB AIR - KẾT QUẢ TÌM KIẾM
        </span>

        <h1>Chuyến bay phù hợp với bạn</h1>

        <p>
          {search.fromLabel || search.from || "Chưa chọn sân bay"}
          {" → "}
          {search.toLabel || search.to || "Chưa chọn điểm đến"}
        </p>

        <p>
          Ngày đi: {search.departure || "Chưa chọn"}
          {" · "}
          {search.returnDate
            ? `Ngày về: ${search.returnDate} · `
            : ""}
          Hành khách: {passengerCount}
        </p>

        <p>
          Hạng vé: {CABIN_LABELS[cabinClass] || cabinClass}
        </p>

        <p>
          Khung giờ: {TIME_LABELS[departureTime] || "Tất cả"}
        </p>

        {!loading && !error && (
          <p>
            Tìm thấy {sortedFlights.length} chuyến bay phù hợp từ Duffel.
          </p>
        )}
      </div>

      {!loading && !error && sortedFlights.length > 0 && (
        <div className="flight-sort">
          <label htmlFor="flight-sort">
            Sắp xếp theo:
          </label>

          <select
            id="flight-sort"
            value={sortBy}
            onChange={(event) => setSortBy(event.target.value)}
          >
            <option value="departure">Giờ khởi hành</option>
            <option value="arrival">Giờ đến</option>
            <option value="price">Giá vé thấp nhất</option>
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
          {error}

          <p>
            <button
              type="button"
              onClick={() => setRetryCount((count) => count + 1)}
            >
              Tìm lại chuyến bay
            </button>
          </p>
        </div>
      )}

      {!loading && !error && sortedFlights.length === 0 && (
        <div className="flight-message">
          <h3>Không tìm thấy chuyến bay phù hợp</h3>

          <p>
            Duffel hiện chưa trả về Offer cho hành trình và hạng vé này.
            Bạn hãy thử ngày hoặc hành trình khác.
          </p>

          <button
            type="button"
            onClick={() =>
              navigate(isUserRoute ? "/user/flights" : "/")
            }
          >
            Thay đổi tìm kiếm
          </button>
        </div>
      )}

      {!loading && !error && sortedFlights.length > 0 && (
        <>
          <div className="flight-list">
            {visibleFlights.map((flight, index) => {
              const fares = Array.isArray(flight.GiaVe)
                ? [...flight.GiaVe].sort(
                    (a, b) =>
                      Number(a.GiaVe) - Number(b.GiaVe)
                  )
                : [];

              const fare = fares[0];
              const available = fare?.SoGheConTrong;

              const soldOut =
                available !== null &&
                available !== undefined &&
                Number(available) < passengerCount;

              return (
                <article
                  className="flight-card"
                  key={
                    flight.offer_id ||
                    `${flight.SoHieuChuyenBay}-${flight.GioKhoiHanh}-${index}`
                  }
                >
                  <div className="airline-info">
                    <div className="airline-logo">✈</div>

                    <div>
                      <strong>
                        {flight.TenHang || "Chưa cập nhật hãng"}
                      </strong>

                      <small>
                        {flight.SoHieuChuyenBay || "Chưa có số hiệu"}
                      </small>
                    </div>
                  </div>

                  <div className="flight-time">
                    <strong>
                      {formatTime(flight.GioKhoiHanh)}
                    </strong>

                    <small>{flight.IATADi || "--"}</small>

                    <small>
                      {formatDate(flight.GioKhoiHanh)}
                    </small>
                  </div>

                  <div className="flight-duration">
                    <small>
                      {getDuration(
                        flight.GioKhoiHanh,
                        flight.GioDen
                      )}
                    </small>

                    <div className="flight-line"></div>

                    <small>
                      {getStopLabel(flight.SoChang)}
                    </small>
                  </div>

                  <div className="flight-time">
                    <strong>
                      {formatTime(flight.GioDen)}
                    </strong>

                    <small>{flight.IATADen || "--"}</small>

                    <small>
                      {formatDate(flight.GioDen)}
                    </small>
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
                              {fare.TenHangVe ||
                                CABIN_LABELS[cabinClass]}
                            </strong>

                            <span>
                              Hành lý:{" "}
                              {fare.HanhLyKg != null
                                ? `${fare.HanhLyKg} kg`
                                : "Theo điều kiện vé"}
                            </span>

                            <span>
                              Số ghế:{" "}
                              {available != null
                                ? `Còn ${available} ghế`
                                : "Chưa có dữ liệu số ghế"}
                            </span>
                          </div>

                          <div className="fare-option-action">
                            <strong>
                              {formatPrice(fare.GiaVe, fare.TienTe)}
                            </strong>

                            <button
                              type="button"
                              disabled={
                                !flight.offer_id ||
                                !fare ||
                                soldOut
                              }
                              onClick={() =>
                                handleSelectFlight(flight, fare)
                              }
                            >
                              {!flight.offer_id
                                ? "Thiếu mã Offer"
                                : soldOut
                                  ? "Không đủ ghế theo dữ liệu"
                                  : "Chọn chuyến bay"}
                            </button>
                          </div>
                        </div>
                      ) : (
                        <p>
                          Offer chưa có thông tin giá vé hợp lệ.
                        </p>
                      )}
                    </div>
                  </div>

                  <p className="booking-description">
                    Chuyến bay và giá được lấy từ Duffel.
                    Việc chọn chuyến chưa đồng nghĩa với hãng đã xác nhận
                    hoặc giữ chỗ.
                  </p>
                </article>
              );
            })}
          </div>

          {displayCount < sortedFlights.length && (
            <div className="flight-message">
              <p>
                Đang hiển thị {visibleFlights.length} /{" "}
                {sortedFlights.length} chuyến bay
              </p>

              <button
                type="button"
                onClick={() =>
                  setDisplayCount(
                    (current) => current + INITIAL_DISPLAY
                  )
                }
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
