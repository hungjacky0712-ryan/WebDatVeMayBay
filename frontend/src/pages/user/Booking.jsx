import { useEffect, useRef, useState } from "react";
import { useLocation, useNavigate } from "react-router-dom";
import "./Booking.css";

const API = (
  import.meta.env.VITE_API_BASE_URL || "http://127.0.0.1:8000"
).replace(/\/$/, "");

const createPassenger = () => ({
  FamilyName: "",
  GivenName: "",
  CCCD: "",
  NgaySinh: "",
  GioiTinh: "Nam",
  QuocTich: "Việt Nam",
});

const normalizeName = (value) =>
  value.trim().replace(/\s+/g, " ");

const getAgeAtDeparture = (birthDate, departureDate) => {
  if (!birthDate || !departureDate) return null;
  const [birthYear, birthMonth, birthDay] = birthDate.split("-").map(Number);
  const [departureYear, departureMonth, departureDay] = departureDate.split("-").map(Number);
  if ([birthYear, birthMonth, birthDay, departureYear, departureMonth, departureDay].some((value) => !Number.isInteger(value))) {
    return null;
  }
  let age = departureYear - birthYear;
  if (departureMonth < birthMonth || (departureMonth === birthMonth && departureDay < birthDay)) age -= 1;
  return age >= 0 ? age : null;
};

const toDuffelName = (value) =>
  normalizeName(
    String(value || "")
      .normalize("NFD")
      .replace(/\p{M}/gu, "")
      .replace(/[Đđ]/g, (letter) =>
        letter === "Đ" ? "D" : "d"
      )
  );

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

// Chuyển các kiểu errors khác nhau từ Laravel/Duffel thành chuỗi dễ đọc.
const extractErrorMessages = (errors) => {
  if (typeof errors === "string") {
    return errors.trim();
  }

  const items = Array.isArray(errors)
    ? errors
    : errors && typeof errors === "object"
      ? Object.values(errors).flat(Infinity)
      : [];

  return items
    .map((item) => {
      if (typeof item === "string") {
        return item.trim();
      }

      if (item && typeof item === "object") {
        return [item.title, item.message, item.detail]
          .filter(
            (value) =>
              typeof value === "string" && value.trim() !== ""
          )
          .join(": ");
      }

      return "";
    })
    .filter(Boolean)
    .join(" ");
};

export default function Booking() {
  const location = useLocation();
  const navigate = useNavigate();

  const flight = location.state?.flight;
  const routeSearch = location.state?.search || {};
  const storedSearch = readSavedFlightSearch();

  const validRouteSearch = Object.fromEntries(
    Object.entries(routeSearch).filter(
      ([, value]) => value !== undefined && value !== null && value !== ""
    )
  );

  const search = {
    ...storedSearch,
    ...validRouteSearch,
  };

  // Luu lai hanh trinh de khoi phuc neu Offer het han.
  useEffect(() => {
    if (!search.from || !search.to || !search.departure) {
      return;
    }

    try {
      sessionStorage.setItem(
        "dvmb_flight_search",
        JSON.stringify({
          savedAt: Date.now(),
          search,
        })
      );
    } catch {
      // Khong lam gian doan luong dat ve neu sessionStorage loi.
    }
  }, [
    search.from,
    search.to,
    search.departure,
    search.returnDate,
    search.passengers,
    search.cabinClass,
    search.departureTime,
  ]);

  const passengerCount = Math.min(
    9,
    Math.max(1, Number(flight?.passengerCount) || 1)
  );

  const [passengers, setPassengers] = useState(() => {
    const draftPassengers = location.state?.bookingDraft?.passengers;

    if (
      Array.isArray(draftPassengers) &&
      draftPassengers.length === passengerCount
    ) {
      return draftPassengers;
    }

    return Array.from({ length: passengerCount }, createPassenger);
  });

  const [contact, setContact] = useState(() => {
    const draftContact = location.state?.bookingDraft?.contact || {};

    return {
      EmailLienHe: draftContact.EmailLienHe || "",
      SDTLienHe: draftContact.SDTLienHe || "",
    };
  });

  const [loading, setLoading] = useState(false);
  const [error, setError] = useState("");
  const [confirmedDuffelNames, setConfirmedDuffelNames] = useState(false);
  const [internalBooking, setInternalBooking] = useState(null);
  const [orderNeedsReconciliation, setOrderNeedsReconciliation] = useState(false);
  const submittingRef = useRef(false);

  function updatePassenger(index, e) {
    const { name, value } = e.target;
    setConfirmedDuffelNames(false);

    setPassengers((previous) =>
      previous.map((passenger, currentIndex) =>
        currentIndex === index
          ? { ...passenger, [name]: value }
          : passenger
      )
    );
  }

  function updateContact(e) {
    const { name, value } = e.target;

    setContact((previous) => ({
      ...previous,
      [name]: value,
    }));
  }

  async function submitBooking(e) {
    e.preventDefault();

    // useRef khoa dong bo, tranh gui hai POST truoc khi React cap nhat state.
    if (submittingRef.current || orderNeedsReconciliation || internalBooking) {
      return;
    }

    setError("");

    const offerId = String(location.state?.offerId || flight?.offer_id || "").trim();
    if (!flight?.offer_id || !offerId || offerId !== String(flight.offer_id)) {
      setError(
        "Không tìm thấy chuyến bay. Vui lòng chọn chuyến bay lại."
      );
      return;
    }

    if (typeof flight.snapshot_token !== "string" || !flight.snapshot_token.trim()) {
      setError("Offer này thiếu mã snapshot xác thực từ máy chủ. Không thể gửi yêu cầu đặt vé an toàn.");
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
        state: {
          from: location,
        },
      });
      return;
    }

    // Chuẩn hóa dữ liệu trước khi gửi.
    const normalizedPassengers = passengers.map((passenger) => ({
      FamilyName: normalizeName(passenger.FamilyName),
      GivenName: normalizeName(passenger.GivenName),
      CCCD: passenger.CCCD.trim(),
      NgaySinh: passenger.NgaySinh,
      GioiTinh: passenger.GioiTinh,
      QuocTich: passenger.QuocTich.trim(),
    }));

    const incompleteIndex = normalizedPassengers.findIndex(
      (passenger) =>
        !passenger.FamilyName ||
        !passenger.GivenName ||
        !passenger.CCCD ||
        !passenger.NgaySinh ||
        !passenger.GioiTinh ||
        !passenger.QuocTich
    );

    if (incompleteIndex !== -1) {
      setError(
        `Vui lòng nhập đầy đủ thông tin hành khách thứ ${
          incompleteIndex + 1
        }.`
      );
      return;
    }

    // Offer phải được đặt với đúng nhóm tuổi đã dùng lúc tìm kiếm.
    if (Array.isArray(flight.passenger_ages)) {
      const currentAges = normalizedPassengers.map((passenger) =>
        getAgeAtDeparture(passenger.NgaySinh, search.departure)
      );
      const samePassengerAges =
        currentAges.length === flight.passenger_ages.length &&
        currentAges.every((age, index) => age === Number(flight.passenger_ages[index]));

      if (!samePassengerAges) {
        setError("Ngày sinh đã thay đổi so với thông tin dùng để tìm Offer. Vui lòng tìm kiếm lại chuyến bay.");
        return;
      }
    }

    const invalidNameIndex = normalizedPassengers.findIndex(
      (passenger) =>
        passenger.FamilyName.length > 20 ||
        passenger.GivenName.length > 20
    );

    if (invalidNameIndex !== -1) {
      setError(
        `Họ và tên của hành khách thứ ${
          invalidNameIndex + 1
        } không được vượt quá 20 ký tự cho mỗi phần.`
      );
      return;
    }

    if (
      normalizedPassengers.some(
        (passenger) => passenger.CCCD.length > 20
      )
    ) {
      setError("Số CCCD / hộ chiếu không được vượt quá 20 ký tự.");
      return;
    }

    const identities = normalizedPassengers.map(
      (passenger) => passenger.CCCD
    );

    if (new Set(identities).size !== identities.length) {
      setError("Số CCCD / hộ chiếu của các hành khách không được trùng nhau.");
      return;
    }

    const email = contact.EmailLienHe.trim();
    const phone = contact.SDTLienHe.trim();

    if (!email || !phone) {
      setError("Vui lòng nhập đầy đủ thông tin liên hệ.");
      return;
    }

    if (!confirmedDuffelNames) {
      setError(
        "Vui lòng kiểm tra bản tên không dấu và xác nhận trước khi đặt vé."
      );
      return;
    }

    // Dat khoa ngay truoc request; lan submit tiep theo se bi chan.
    submittingRef.current = true;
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
          offer_id: offerId,
          snapshot_token: flight.snapshot_token,
          passengers: normalizedPassengers,
          passenger_count: passengerCount,
          confirm_duffel_names: true,
          contact: {
            EmailLienHe: email,
            SDTLienHe: phone,
          },
        }),
      });

      const result = await response.json().catch(() => ({}));

      // Token het han hoac khong con hop le: xoa phien cu va dang nhap lai.
      const authenticationFailed =
        response.status === 401 ||
        String(result.message || "").trim().toLowerCase() ===
          "unauthenticated.";

      if (authenticationFailed) {
        sessionStorage.removeItem("customer_token");
        sessionStorage.removeItem("customer_user");

        navigate("/login", {
          replace: true,
          state: { from: location },
        });
        return;
      }

      // Offer cũ đã hết hạn/thay đổi: quay lại kết quả để gọi Duffel
      // tạo Offer Request mới. Giữ dữ liệu hành khách/liên hệ, nhưng bắt buộc
      // người dùng chọn lại chuyến và xác nhận tên/giá trước khi gửi HOLD.
      if (
        result.retry_search === true ||
        result.error_code === "OFFER_NO_LONGER_AVAILABLE" ||
        result.error_code === "OFFER_PRICE_CHANGED"
      ) {
        navigate("/user/flight-results", {
          replace: true,
          state: {
            ...search,
            retryNotice: result.message || "Offer đã thay đổi. Danh sách chuyến bay đang được làm mới; vui lòng chọn lại chuyến.",
            bookingDraft: {
              passengers: normalizedPassengers,
              contact: {
                EmailLienHe: email,
                SDTLienHe: phone,
              },
            },
          },
        });
        return;
      }

      if (result.order_created === true) {
        setOrderNeedsReconciliation(true);
        setError(result.message || "Duffel đã nhận yêu cầu nhưng chưa xác định được kết quả. Không gửi lại yêu cầu.");
        return;
      }

      if (
        !response.ok ||
        !result.success ||
        !result.data?.MaDatVe
      ) {
        const validationMessage = extractErrorMessages(result.errors);

        throw new Error(
          validationMessage ||
            result.message ||
            "Không thể tạo đặt chỗ."
        );
      }

      if (result.internal_only === true || result.CanXacNhanThuCong === true) {
        setInternalBooking({
          booking: result.data,
          message: result.message || "Yêu cầu đã được ghi nhận, chưa được hãng xác nhận.",
        });
        return;
      }

      if (!result.data.MaOrderDuffel) {
        throw new Error("Duffel chưa xác nhận mã Order HOLD. Đơn chưa đủ điều kiện thanh toán.");
      }

      navigate(`/user/payment?bookingId=${encodeURIComponent(result.data.MaDatVe)}`, {
        replace: true,
        state: {
          booking: result.data,
        },
      });
    } catch (err) {
      setError(
        err.message || "Có lỗi xảy ra khi đặt chỗ."
      );
    } finally {
      submittingRef.current = false;
      setLoading(false);
    }
  }

  function formatMoney(value, currency = "VND") {
    try {
      return new Intl.NumberFormat("vi-VN", {
        style: "currency",
        currency,
      }).format(Number(value || 0));
    } catch {
      return `${Number(value || 0).toLocaleString("vi-VN")} ${currency}`;
    }
  }

  if (internalBooking) {
    return (
      <main className="user-booking">
        <div className="booking-container">
          <header className="booking-header">
            <span>DVMB AIR / ĐẶT CHỖ</span>
            <h1>Đã ghi nhận yêu cầu nội bộ</h1>
          </header>
          <section className="booking-alert" role="status">
            <div className="booking-alert-content">
              <strong>Mã yêu cầu: {internalBooking.booking?.MaDatCho || internalBooking.booking?.MaDatVe}</strong>
              <p>{internalBooking.message}</p>
              <p>Chuyến bay, giá và chỗ ngồi chưa được hãng xác nhận hoặc giữ chỗ. Yêu cầu này chưa phải vé máy bay và chưa được thanh toán.</p>
            </div>
            <button type="button" className="booking-submit-button" onClick={() => navigate("/user/bookings", { replace: true })}>
              Xem yêu cầu đặt chỗ
            </button>
          </section>
        </div>
      </main>
    );
  }

  return (
    <main className="user-booking">
      <div className="booking-container">
        <header className="booking-header">
          <div className="booking-breadcrumb">
            DVMB AIR <span>/</span> ĐẶT VÉ
          </div>

          <h1>Thông tin hành khách</h1>

          <p>
            Vui lòng nhập thông tin chính xác theo giấy tờ đi lại
            của từng hành khách.
          </p>
        </header>

        {!flight ? (
          <section className="booking-alert">
            <div className="booking-alert-content">
              <strong>Chưa có chuyến bay được chọn</strong>
              <p>
                Vui lòng quay lại tìm kiếm và chọn chuyến bay.
              </p>
            </div>

            <button
              type="button"
              className="booking-secondary-button"
              onClick={() => navigate("/user/flights")}
            >
              Quay lại tìm chuyến bay
            </button>
          </section>
        ) : (
          <>
            <section className="booking-flight">
              <div className="booking-section-heading">
                <div>
                  <span className="booking-step">01</span>
                  <h2>Chuyến bay đã chọn</h2>
                </div>
              </div>

              <div className="booking-flight-content">
                <div className="booking-airline">
                  <strong>
                    {flight.TenHang || "Hãng hàng không"}
                  </strong>

                  <span>
                    {flight.SoHieuChuyenBay || "Duffel"}
                  </span>
                </div>

                <div className="booking-route">
                  <div>
                    <span>Điểm khởi hành</span>
                    <strong>{flight.IATADi || "--"}</strong>
                    <small>{flight.TenSanBayDi || ""}</small>
                  </div>

                  <div className="booking-route-arrow">
                    <span></span>
                    <span>✈</span>
                    <span></span>
                  </div>

                  <div className="booking-route-destination">
                    <span>Điểm đến</span>
                    <strong>{flight.IATADen || "--"}</strong>
                    <small>{flight.TenSanBayDen || ""}</small>
                  </div>
                </div>

                <div className="booking-flight-summary">
                  <div>
                    <span>Số hành khách</span>
                    <strong>{passengerCount} người</strong>
                  </div>

                  <div>
                    <span>Tổng giá hiển thị</span>
                    <strong className="booking-total">
                      {formatMoney(
                        flight.TongGia,
                        flight.TienTe || "VND"
                      )}
                    </strong>
                  </div>
                </div>
              </div>
            </section>

            <form
              className="booking-form"
              onSubmit={submitBooking}
            >
              <section className="booking-section">
                <div className="booking-section-heading">
                  <div>
                    <span className="booking-step">02</span>
                    <h2>Thông tin hành khách</h2>
                  </div>

                  <span className="booking-section-count">
                    {passengerCount} người
                  </span>
                </div>

                <p className="booking-description">
                  Nhập họ và tên theo đúng thứ tự trên giấy tờ
                  đi lại. Hai phần họ và tên được nhập riêng.
                </p>

                {passengers.map((passenger, index) => (
                  <fieldset
                    className="booking-passenger"
                    key={index}
                  >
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
                          onChange={(e) =>
                            updatePassenger(index, e)
                          }
                          placeholder="Ví dụ: NGUYEN"
                          autoComplete="family-name"
                          maxLength={20}
                          required
                        />

                        <small>
                          Family name
                        </small>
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
                          onChange={(e) =>
                            updatePassenger(index, e)
                          }
                          placeholder="Ví dụ: VAN ANH"
                          autoComplete="given-name"
                          maxLength={20}
                          required
                        />

                        <small>
                          Given name(s)
                        </small>
                      </label>
                    </div>

                    <div className="booking-name-notice">
                      Hãy điền từng phần theo giấy tờ đi lại.
                      Không tự ý bỏ dấu, đổi thứ tự hoặc viết tắt tên.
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
                          onChange={(e) =>
                            updatePassenger(index, e)
                          }
                          placeholder="Nhập số giấy tờ"
                          maxLength={20}
                          autoComplete="off"
                          required
                        />
                      </label>

                      <label className="booking-field">
                        <span>
                          Ngày sinh{" "}
                          <span className="booking-required">*</span>
                        </span>

                        <input
                          type="date"
                          name="NgaySinh"
                          value={passenger.NgaySinh}
                          onChange={(e) =>
                            updatePassenger(index, e)
                          }
                          max={new Date().toISOString().slice(0, 10)}
                          disabled={Array.isArray(flight.passenger_ages) && flight.passenger_ages.length === passengerCount}
                          required
                        />
                        {Array.isArray(flight.passenger_ages) && flight.passenger_ages.length === passengerCount && (
                          <small>Ngày sinh đã được dùng để xác định nhóm hành khách khi tìm Offer. Muốn thay đổi, hãy quay lại tìm chuyến bay.</small>
                        )}
                      </label>

                      <label className="booking-field">
                        <span>
                          Giới tính{" "}
                          <span className="booking-required">*</span>
                        </span>

                        <select
                          name="GioiTinh"
                          value={passenger.GioiTinh}
                          onChange={(e) =>
                            updatePassenger(index, e)
                          }
                          required
                        >
                          <option value="Nam">Nam</option>
                          <option value="Nữ">Nữ</option>
                        </select>
                      </label>

                      <label className="booking-field">
                        <span>
                          Quốc tịch{" "}
                          <span className="booking-required">*</span>
                        </span>

                        <input
                          type="text"
                          name="QuocTich"
                          value={passenger.QuocTich}
                          onChange={(e) =>
                            updatePassenger(index, e)
                          }
                          placeholder="Ví dụ: Việt Nam"
                          maxLength={50}
                          required
                        />
                      </label>
                    </div>
                  </fieldset>
                ))}
              </section>

              <section className="booking-section booking-name-confirmation">
                <div className="booking-section-heading">
                  <div>
                    <h2>Xác nhận tên gửi hãng hàng không</h2>
                  </div>
                </div>

                <p className="booking-description">
                  Tên gửi hãng được chuyển sang chữ không dấu.
                  Vui lòng đối chiếu với giấy tờ đi lại trước khi xác nhận.
                </p>

                <div className="booking-name-preview-list">
                  {passengers.map((passenger, index) => {
                    const originalName = [
                      normalizeName(passenger.FamilyName || ""),
                      normalizeName(passenger.GivenName || ""),
                    ].filter(Boolean).join(" ");

                    const convertedName = [
                      toDuffelName(passenger.FamilyName),
                      toDuffelName(passenger.GivenName),
                    ].filter(Boolean).join(" ");

                    return (
                      <div className="booking-name-preview" key={index}>
                        <strong>Hành khách {index + 1}</strong>

                        <div className="booking-name-preview-row">
                          <span>Tên gốc tiếng Việt</span>
                          <b>{originalName || "Chưa nhập"}</b>
                        </div>

                        <div className="booking-name-preview-row">
                          <span>Tên dự kiến gửi Duffel</span>
                          <b>{convertedName || "Chưa nhập"}</b>
                        </div>
                      </div>
                    );
                  })}
                </div>

                <label className="booking-name-confirmation-check">
                  <input
                    type="checkbox"
                    checked={confirmedDuffelNames}
                    onChange={(e) =>
                      setConfirmedDuffelNames(e.target.checked)
                    }
                  />

                  <span>
                    Tôi đã kiểm tra tên không dấu ở trên và xác nhận
                    cách chuyển đổi phù hợp với giấy tờ đi lại của
                    từng hành khách.
                  </span>
                </label>
              </section>

              <section className="booking-section booking-contact">
                <div className="booking-section-heading">
                  <div>
                    <span className="booking-step">03</span>
                    <h2>Thông tin liên hệ</h2>
                  </div>
                </div>

                <p className="booking-description">
                  Thông tin liên hệ dùng để nhận thông báo về đơn đặt vé.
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

              {error && (
                <div
                  className="booking-alert booking-alert-error"
                  role="alert"
                >
                  <div className="booking-alert-content">
                    <strong>Không thể tiếp tục đặt vé</strong>
                    <p>{error}</p>
                  </div>

                  <button
                    type="button"
                    className="booking-secondary-button"
                    onClick={() => navigate("/user/flights")}
                  >
                    Tìm chuyến bay mới
                  </button>
                </div>
              )}

              <div className="booking-submit-area">
                <p>
                  Vui lòng kiểm tra lại thông tin trước khi tiếp tục.
                </p>

                <button
                  type="submit"
                  className="booking-submit-button"
                  disabled={loading || orderNeedsReconciliation}
                >
                  {loading
                    ? "Đang gửi yêu cầu Duffel..."
                    : orderNeedsReconciliation
                      ? "Đang chờ đối soát Order"
                      : "Tiếp tục đặt vé"}
                </button>
              </div>
            </form>
          </>
        )}
      </div>
    </main>
  );
}
