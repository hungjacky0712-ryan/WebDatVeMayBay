import { useLocation, useNavigate } from "react-router-dom";
import { useEffect, useMemo, useState } from "react";
import "./FlightResults.css";
import "./user/Booking.css";

const API_BASE_URL = (
  import.meta.env.VITE_API_BASE_URL || "http://127.0.0.1:8000"
).replace(/\/+$/, "");

const INITIAL_DISPLAY = 20;
const createPassenger = () => ({
  FamilyName: "",
  GivenName: "",
  CCCD: "",
  NgaySinh: "",
  GioiTinh: "Nam",
  QuocTich: "Việt Nam",
});

const normalizePassengerName = (value) =>
  String(value || "").trim().replace(/\s+/g, " ");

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

// Tính tuổi tại ngày khởi hành (không dùng tuổi tại ngày tìm kiếm).
const getAgeAtDeparture = (birthDate, departureDate) => {
  if (!birthDate || !departureDate) return null;

  const birthParts = String(birthDate).split("-").map(Number);
  const departureParts = String(departureDate).split("-").map(Number);

  if (
    birthParts.length !== 3 ||
    departureParts.length !== 3 ||
    [...birthParts, ...departureParts].some((part) => !Number.isInteger(part))
  ) {
    return null;
  }

  const [birthYear, birthMonth, birthDay] = birthParts;
  const [departureYear, departureMonth, departureDay] = departureParts;

  const birthCheck = new Date(
    Date.UTC(birthYear, birthMonth - 1, birthDay)
  );
  const departureCheck = new Date(
    Date.UTC(departureYear, departureMonth - 1, departureDay)
  );

  if (
    birthCheck.getUTCFullYear() !== birthYear ||
    birthCheck.getUTCMonth() !== birthMonth - 1 ||
    birthCheck.getUTCDate() !== birthDay ||
    departureCheck.getUTCFullYear() !== departureYear ||
    departureCheck.getUTCMonth() !== departureMonth - 1 ||
    departureCheck.getUTCDate() !== departureDay
  ) {
    return null;
  }

  let age = departureYear - birthYear;

  if (
    departureMonth < birthMonth ||
    (departureMonth === birthMonth && departureDay < birthDay)
  ) {
    age -= 1;
  }

  return age >= 0 ? age : null;
};

// Lấy giá thấp nhất trong các Fare của một Offer
const getPrice = (flight) => {
  const fares = Array.isArray(flight.GiaVe) ? flight.GiaVe : [];

  if (fares.length === 0) return Number.MAX_SAFE_INTEGER;

  return Math.min(
    ...fares.map((fare) => {
      const price = Number(fare.GiaVe);

      return Number.isFinite(price)
        ? price
        : Number.MAX_SAFE_INTEGER;
    })
  );
};

// Tạo khóa hành trình chiều về để tránh gộp nhầm Offer
const getReturnKey = (flight) => {
  const back = flight.ChieuVe;

  if (!back) return "";

  return [
    back.GioKhoiHanh || "",
    back.GioDen || "",
    back.IATADi || "",
    back.IATADen || "",
    ...(Array.isArray(back.HanhTrinh)
      ? back.HanhTrinh.map(
          (segment) =>
            segment?.flight_number ||
            segment?.operating_carrier?.flight_number ||
            ""
        )
      : []),
  ].join("|");
};

// Gộp các Offer cùng hành trình, giữ Offer rẻ nhất
const removeDuplicateFlights = (list) => {
  const groups = new Map();

  list.forEach((flight) => {
    const key = [
      flight.SoHieuChuyenBay || "",
      flight.GioKhoiHanh || "",
      flight.GioDen || "",
      flight.IATADi || "",
      flight.IATADen || "",
      getReturnKey(flight),
    ].join("|");

    const current = groups.get(key);

    if (!current || getPrice(flight) < getPrice(current)) {
      groups.set(key, flight);
    }
  });

  return Array.from(groups.values());
};

// Lấy giờ từ thời gian ISO của Duffel.
// Ưu tiên giờ địa phương ghi trong chuỗi thời gian.
const getHour = (value) => {
  if (!value) return null;

  const match = String(value).match(/T(\d{2}):(\d{2})/);

  if (match) {
    return Number(match[1]);
  }

  const date = new Date(value);

  if (Number.isNaN(date.getTime())) return null;

  return date.getHours();
};

// Lọc theo khung giờ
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

    if (!saved?.search || Date.now() - Number(saved.savedAt) > 7200000) {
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

  // Chỉ lưu tiêu chí hành trình. Không lưu CCCD, ngày sinh, email hoặc số điện thoại
  // trong sessionStorage; bookingDraft chỉ đi theo state của luồng hiện tại.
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
    // Không làm gián đoạn tìm kiếm nếu trình duyệt không cho lưu session.
  }
};

function FlightResults() {
  const location = useLocation();
  const navigate = useNavigate();
  const isUserRoute = location.pathname.startsWith("/user/");

  const locationState = location.state || {};
  const nestedSearch =
    locationState.search && typeof locationState.search === "object"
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
      ([, value]) => value !== undefined && value !== null && value !== ""
    )
  );

  const search = {
    ...storedSearch,
    ...validRouteEntries,
  };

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

  const cabinClass = search.cabinClass || "economy";
  const departureTime = search.departureTime || "any";
  const passengerCount = Math.min(
    9,
    Math.max(1, Number(search.passengers) || 1)
  );

  const [flights, setFlights] = useState([]);
  const [loading, setLoading] = useState(true);
  const [error, setError] = useState("");
  const [sortBy, setSortBy] = useState("departure");
  const [displayCount, setDisplayCount] = useState(INITIAL_DISPLAY);
  const [bookingFormError, setBookingFormError] = useState("");

  const [passengers, setPassengers] = useState(() => {
    const draft = Array.isArray(search.bookingDraft?.passengers)
      ? search.bookingDraft.passengers
      : [];

    return Array.from({ length: passengerCount }, (_, index) => ({
      ...createPassenger(),
      ...(draft[index] || {}),
    }));
  });

  const [contact, setContact] = useState(() => ({
    EmailLienHe: search.bookingDraft?.contact?.EmailLienHe || "",
    SDTLienHe: search.bookingDraft?.contact?.SDTLienHe || "",
  }));

  // Khi tất cả ngày sinh đã có, tạo khóa tuổi tại ngày khởi hành.
  // Khóa này làm effect tìm kiếm chạy lại bằng passenger_ages thay vì type=adult.
  const passengerAges = useMemo(
    () =>
      passengers.map((passenger) =>
        getAgeAtDeparture(passenger.NgaySinh, search.departure)
      ),
    [passengers, search.departure]
  );

  const passengerAgesReady =
    passengerAges.length === passengerCount &&
    passengerAges.every((age) => Number.isInteger(age));

  const passengerAgesKey = passengerAgesReady
    ? passengerAges.join(",")
    : null;

  function updatePassenger(index, e) {
    const { name, value } = e.target;

    setPassengers((previous) =>
      previous.map((passenger, currentIndex) =>
        currentIndex === index
          ? { ...passenger, [name]: value }
          : passenger
      )
    );

    setBookingFormError("");
  }

  function updateContact(e) {
    const { name, value } = e.target;

    setContact((previous) => ({
      ...previous,
      [name]: value,
    }));

    setBookingFormError("");
  }

  // Gọi Duffel API. Khi người dùng nhập đủ ngày sinh, tìm lại bằng tuổi thực tế
  // tại ngày khởi hành để Offer được tạo đúng nhóm hành khách.
  useEffect(() => {
    let cancelled = false;

    const fetchFlights = async () => {
      if (!search.from || !search.to || !search.departure) {
        setError(
          "Thiếu thông tin tìm kiếm. Vui lòng quay lại trang chủ."
        );
        setLoading(false);
        return;
      }

      // Khi chưa nhập đủ ngày sinh, tìm trước bằng nhóm adult mặc định.
      // Khi đã nhập đủ, gửi passenger_ages để Duffel làm mới Offer theo tuổi.
      const requestPassengerAges =
        passengerAgesKey === null
          ? null
          : passengerAgesKey.split(",").map(Number);

      if (
        requestPassengerAges &&
        requestPassengerAges.some((age) => age < 18 || age > 120)
      ) {
        setFlights([]);
        setError(
          "DVMB Air hiện chỉ hỗ trợ hành khách từ đủ 18 tuổi tại ngày khởi hành. Vui lòng kiểm tra ngày sinh."
        );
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
          passengers: Number(search.passengers || 1),
          cabin_class: cabinClass,
        };

        if (requestPassengerAges) {
          searchPayload.passenger_ages = requestPassengerAges;
        }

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

        const result = await response.json();

        console.log("DUFFEL API RESPONSE:", result);
        console.log("CHUYẾN BAY ĐẦU TIÊN:", result.data?.[0]);
        console.log("THÔNG TIN CHIỀU VỀ:", result.data?.[0]?.ChieuVe);

        if (!response.ok || !result.success) {
          const validationErrors = result.errors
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
              : result.message || "Không thể tìm chuyến bay từ Duffel."
          );
        }

        if (!cancelled) {
          const data = Array.isArray(result.data)
            ? result.data
            : [];

          setFlights(data);
        }
      } catch (err) {
        console.error("DUFFEL API ERROR:", err);

        if (!cancelled) {
          setError(
            err.message === "Failed to fetch"
              ? "Không thể kết nối máy chủ Laravel."
              : err.message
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
    search.passengers,
    cabinClass,
    passengerAgesKey,
  ]);

  // Định dạng giờ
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

  // Định dạng ngày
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

  // Tính thời gian bay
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

  // Số điểm dừng = số chặng bay - 1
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

  // Định dạng giá
  const formatPrice = (amount, currency) => {
    const number = Number(amount);

    if (!Number.isFinite(number)) return "Chưa có giá";

    return `${number.toLocaleString("vi-VN", {
      minimumFractionDigits: 2,
      maximumFractionDigits: 2,
    })} ${currency || ""}`.trim();
  };

  // Gộp Offer, lọc giờ khởi hành và sắp xếp
  const sortedFlights = useMemo(() => {
    const uniqueFlights = removeDuplicateFlights(flights);

    const filteredFlights = uniqueFlights.filter((flight) =>
      matchesDepartureTime(flight, departureTime)
    );

    return filteredFlights.sort((a, b) => {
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

  // Hiển thị chiều về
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

  // Chọn chuyến bay và chuyển sang trang đặt vé
  const handleSelectFlight = (flight, fare) => {
    if (!flight?.offer_id) {
      setError("Chuyến bay không có mã Offer hợp lệ từ Duffel.");
      return;
    }

    const normalizedPassengers = passengers.map((passenger) => ({
      ...passenger,
      FamilyName: normalizePassengerName(passenger.FamilyName),
      GivenName: normalizePassengerName(passenger.GivenName),
      CCCD: String(passenger.CCCD || "").trim(),
      QuocTich: String(passenger.QuocTich || "").trim(),
    }));

    const incompleteIndex = normalizedPassengers.findIndex(
      (passenger) =>
        !passenger.FamilyName ||
        !passenger.GivenName ||
        !passenger.CCCD ||
        !passenger.NgaySinh ||
        !passenger.GioiTinh ||
        !passenger.QuocTich ||
        Array.from(passenger.FamilyName).length > 20 ||
        Array.from(passenger.GivenName).length > 20 ||
        passenger.CCCD.length > 20
    );

    if (incompleteIndex !== -1) {
      setBookingFormError(
        `Vui lòng kiểm tra và nhập đầy đủ thông tin hành khách thứ ${incompleteIndex + 1}.`
      );
      return;
    }

    const identities = normalizedPassengers.map(
      (passenger) => passenger.CCCD
    );

    if (new Set(identities).size !== identities.length) {
      setBookingFormError(
        "Số CCCD / hộ chiếu của các hành khách không được trùng nhau."
      );
      return;
    }

    const email = String(contact.EmailLienHe || "").trim();
    const phone = String(contact.SDTLienHe || "").trim();

    if (!/^[^\s@]+@[^\s@]+\.[^\s@]+$/.test(email) || !phone) {
      setBookingFormError(
        "Vui lòng nhập email và số điện thoại liên hệ hợp lệ."
      );
      return;
    }

    setBookingFormError("");
    const passengerCount = Math.max(
      1,
      Number(search.passengers || 1)
    );

    const selectedFlight = {
      ...flight,
      SelectedFare: fare,
      passengerCount,
      passenger_ages: [...passengerAges],
      trip_type:
        search.trip_type ||
        (search.returnDate ? "round" : "one_way"),
    };

    navigate("/user/booking", {
      state: {
        flight: selectedFlight,
        search,
        selectedFare: fare,
        offerId: flight.offer_id,
        bookingDraft: {
          passengers: normalizedPassengers,
          contact: {
            EmailLienHe: email,
            SDTLienHe: phone,
          },
        },
      },
    });
  };

  return (
    <main className="results-page">
      {search.retryNotice && (
        <p role="alert" className="search-retry-notice">
          {search.retryNotice}
        </p>
      )}
      <button
        className="back-btn"
        onClick={() => navigate(isUserRoute ? "/user/flights" : "/")}
      >
        {isUserRoute ? "← Quay lại tìm kiếm" : "← Quay lại trang chủ"}
      </button>

      <div className="results-heading">
        <span className="eyebrow">
          DVMB AIR - KẾT QUẢ TÌM KIẾM
        </span>

        <h1>Chuyến bay phù hợp với bạn</h1>

        <p>
          {search.fromLabel || search.from || "Tất cả sân bay"}
          {" → "}
          {search.toLabel || search.to || "Tất cả điểm đến"}
        </p>

        <p>
          Ngày đi: {search.departure || "Chưa chọn"}
          {" · "}

          {search.returnDate
            ? `Ngày về: ${search.returnDate} · `
            : ""}

          Hành khách: {search.passengers || 1}
        </p>

        <p>
          Hạng vé: {CABIN_LABELS[cabinClass] || cabinClass}
        </p>

        <p>
          Khung giờ: {TIME_LABELS[departureTime] || "Tất cả"}
        </p>

        {!loading && !error && (
          <p>
            Tìm thấy {sortedFlights.length} chuyến bay phù hợp
            {" "}từ Duffel.

            {flights.length > sortedFlights.length &&
              ` Đã loại hoặc gộp ${
                flights.length - sortedFlights.length
              } Offer không hiển thị.`}
          </p>
        )}
      </div>

      <div className="results-passenger-form">
        <section className="booking-section">
          <div className="booking-section-heading">
            <div>
              <span className="booking-step">01</span>
              <h2>Thông tin hành khách</h2>
            </div>

            <span className="booking-section-count">
              {passengerCount} người
            </span>
          </div>

          <p className="booking-description">
            Nhập thông tin theo đúng giấy tờ đi lại.
            Tên tiếng Việt có dấu được chấp nhận.
          </p>

          {passengers.map((passenger, index) => (
            <fieldset className="booking-passenger" key={index}>
              <legend>
                <span className="booking-passenger-number">
                  {index + 1}
                </span>
                Hành khách {index + 1}
              </legend>

              <div className="booking-name-fields">
                <label className="booking-field">
                  <span>
                    Họ <span className="booking-required">*</span>
                  </span>

                  <input
                    type="text"
                    name="FamilyName"
                    value={passenger.FamilyName}
                    onChange={(e) => updatePassenger(index, e)}
                    placeholder="Ví dụ: Nguyễn"
                    autoComplete="family-name"
                    maxLength={20}
                    required
                  />
                  <small>Family name</small>
                </label>

                <label className="booking-field">
                  <span>
                    Tên đệm và tên{" "}
                    <span className="booking-required">*</span>
                  </span>

                  <input
                    type="text"
                    name="GivenName"
                    value={passenger.GivenName}
                    onChange={(e) => updatePassenger(index, e)}
                    placeholder="Ví dụ: Văn Anh"
                    autoComplete="given-name"
                    maxLength={20}
                    required
                  />
                  <small>Given name(s)</small>
                </label>
              </div>

              <div className="booking-name-notice">
                Nhập tên tiếng Việt đầy đủ theo giấy tờ.
                Hệ thống sẽ hiển thị bản chuyển đổi để bạn xác nhận
                trước khi gửi thông tin cho hãng hàng không.
              </div>

              <div className="booking-fields-grid">
                <label className="booking-field">
                  <span>
                    Số CCCD / Hộ chiếu{" "}
                    <span className="booking-required">*</span>
                  </span>

                  <input
                    type="text"
                    name="CCCD"
                    value={passenger.CCCD}
                    onChange={(e) => updatePassenger(index, e)}
                    placeholder="Nhập số giấy tờ"
                    maxLength={20}
                    autoComplete="off"
                    required
                  />
                </label>

                <label className="booking-field">
                  <span>
                    Ngày sinh <span className="booking-required">*</span>
                  </span>

                  <input
                    type="date"
                    name="NgaySinh"
                    value={passenger.NgaySinh}
                    onChange={(e) => updatePassenger(index, e)}
                    max={new Date().toISOString().slice(0, 10)}
                    required
                  />
                </label>

                <label className="booking-field">
                  <span>
                    Giới tính <span className="booking-required">*</span>
                  </span>

                  <select
                    name="GioiTinh"
                    value={passenger.GioiTinh}
                    onChange={(e) => updatePassenger(index, e)}
                    required
                  >
                    <option value="Nam">Nam</option>
                    <option value="Nữ">Nữ</option>
                  </select>
                </label>

                <label className="booking-field">
                  <span>
                    Quốc tịch <span className="booking-required">*</span>
                  </span>

                  <input
                    type="text"
                    name="QuocTich"
                    value={passenger.QuocTich}
                    onChange={(e) => updatePassenger(index, e)}
                    placeholder="Ví dụ: Việt Nam"
                    maxLength={50}
                    required
                  />
                </label>
              </div>
            </fieldset>
          ))}
        </section>

        <section className="booking-section booking-contact">
          <div className="booking-section-heading">
            <div>
              <span className="booking-step">02</span>
              <h2>Thông tin liên hệ</h2>
            </div>
          </div>

          <p className="booking-description">
            Thông tin dùng để nhận thông báo về đơn đặt vé.
          </p>

          <div className="booking-fields-grid">
            <label className="booking-field">
              <span>
                Email <span className="booking-required">*</span>
              </span>

              <input
                type="email"
                name="EmailLienHe"
                value={contact.EmailLienHe}
                onChange={updateContact}
                placeholder="example@email.com"
                autoComplete="email"
                maxLength={100}
                required
              />
            </label>

            <label className="booking-field">
              <span>
                Số điện thoại{" "}
                <span className="booking-required">*</span>
              </span>

              <input
                type="tel"
                name="SDTLienHe"
                value={contact.SDTLienHe}
                onChange={updateContact}
                placeholder="Ví dụ: 09xxxxxxxx"
                autoComplete="tel"
                maxLength={30}
                required
              />
            </label>
          </div>
        </section>

        {bookingFormError && (
          <div
            className="booking-alert booking-alert-error"
            role="alert"
          >
            <div className="booking-alert-content">
              <strong>Thông tin chưa đầy đủ</strong>
              <p>{bookingFormError}</p>
            </div>
          </div>
        )}

        <p className="results-passenger-help">
          Hoàn thành thông tin hành khách và liên hệ trước khi chọn chuyến bay.
        </p>
      </div>
      {!loading && !error && sortedFlights.length > 0 && (
        <div className="flight-sort">
          <label htmlFor="flight-sort">
            Sắp xếp theo:
          </label>

          <select
            id="flight-sort"
            value={sortBy}
            onChange={(e) => setSortBy(e.target.value)}
          >
            <option value="departure">
              Giờ khởi hành
            </option>

            <option value="arrival">
              Giờ đến
            </option>

            <option value="price">
              Giá vé thấp nhất
            </option>
          </select>
        </div>
      )}

      {loading && (
        <div className="flight-message">
          Đang tìm chuyến bay từ hệ thống Duffel...
        </div>
      )}

      {!loading && error && (
        <div className="flight-message flight-error">
          {error}
        </div>
      )}

      {!loading && !error && sortedFlights.length === 0 && !passengerAgesReady && (
        <div className="flight-message">
          <h3>Nhập ngày sinh để tìm chuyến bay</h3>
          <p>
            Offer cần được tìm theo độ tuổi của từng hành khách tại ngày khởi hành.
            Hãy nhập ngày sinh của tất cả hành khách để hệ thống lấy giá và tình trạng chỗ tương ứng.
          </p>
        </div>
      )}

      {!loading && !error && sortedFlights.length === 0 && passengerAgesReady && (
        <div className="flight-message">
          <h3>Không tìm thấy chuyến bay phù hợp</h3>
          <p>
            {flights.length > 0
              ? "Có chuyến bay từ Duffel nhưng không chuyến nào thuộc khung giờ bạn đã chọn. Hãy thử khung giờ khác."
              : "Duffel hiện chưa trả về lựa chọn chuyến bay cho hành trình và hạng vé này. Bạn hãy thử ngày, hạng vé hoặc hành trình khác."}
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
                Number(available) <
                  Number(search.passengers || 1);

              const holdUnsupported =
                flight.can_hold !== true ||
                flight.requires_instant_payment === true;

              return (
                <article
                  className="flight-card"
                  key={
                    flight.offer_id ||
                    `${flight.SoHieuChuyenBay}-${flight.GioKhoiHanh}-${index}`
                  }
                >
                  {/* THÔNG TIN HÃNG BAY */}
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

                  {/* CHIỀU ĐI */}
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

                  {/* CHIỀU VỀ */}
                  {renderReturnFlight(flight.ChieuVe)}

                  {/* GIÁ VÉ */}
                  <div className="flight-fares">
                    <div className="flight-fares-heading">
                      <div>
                        <small>Giá vé từ</small>

                        <strong>
                          {fare
                            ? formatPrice(
                                fare.GiaVe,
                                fare.TienTe
                              )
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
                                : "Kiểm tra theo Offer"}
                            </span>
                          </div>

                          <div className="fare-option-action">
                            <strong>
                              {formatPrice(
                                fare.GiaVe,
                                fare.TienTe
                              )}
                            </strong>

                            <button
                              type="button"
                              disabled={
                                soldOut || !flight.offer_id || holdUnsupported
                              }
                              onClick={() =>
                                handleSelectFlight(flight, fare)
                              }
                            >
                              {!flight.offer_id
                                ? "Thiếu mã Offer"
                                : soldOut
                                  ? "Không đủ ghế"
                                  : holdUnsupported
                                    ? "Duffel không hỗ trợ HOLD"
                                    : "Chọn chuyến bay"}
                            </button>
                          </div>
                        </div>
                      ) : (
                        <p>
                          Offer chưa có thông tin giá vé.
                        </p>
                      )}
                    </div>
                  </div>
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
