import { useRef, useState } from "react";
import { useLocation, useNavigate } from "react-router-dom";
import "./Booking.css";

const API = (
  import.meta.env.VITE_API_BASE_URL || "http://127.0.0.1:8000"
).replace(/\/+$/, "");

const createPassenger = () => ({
  FamilyName: "",
  GivenName: "",
  CCCD: "",
  NgaySinh: "",
  GioiTinh: "Nam",
  QuocTich: "Việt Nam",
});

const normalizeName = (value) =>
  String(value || "").trim().replace(/\s+/g, " ");

const toDuffelName = (value) =>
  normalizeName(
    String(value || "")
      .replace(/[Đđ]/g, (letter) => (letter === "Đ" ? "D" : "d"))
      .normalize("NFD")
      .replace(/[\u0300-\u036f]/g, "")
  )
    .toUpperCase()
    .replace(/[^A-Z0-9 '-]/g, " ")
    .replace(/\s+/g, " ")
    .trim();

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

  const [by, bm, bd] = birthParts;
  const [dy, dm, dd] = departureParts;
  const birthCheck = new Date(Date.UTC(by, bm - 1, bd));
  const departureCheck = new Date(Date.UTC(dy, dm - 1, dd));

  if (
    birthCheck.getUTCFullYear() !== by ||
    birthCheck.getUTCMonth() !== bm - 1 ||
    birthCheck.getUTCDate() !== bd ||
    departureCheck.getUTCFullYear() !== dy ||
    departureCheck.getUTCMonth() !== dm - 1 ||
    departureCheck.getUTCDate() !== dd
  ) {
    return null;
  }

  let age = dy - by;
  if (dm < bm || (dm === bm && dd < bd)) age -= 1;
  return age >= 0 ? age : null;
};

const extractErrorMessages = (errors) => {
  if (typeof errors === "string") return errors.trim();

  const values = Array.isArray(errors)
    ? errors
    : errors && typeof errors === "object"
      ? Object.values(errors).flat(Infinity)
      : [];

  return values
    .map((item) => {
      if (typeof item === "string") return item.trim();
      if (item && typeof item === "object") {
        return [item.title, item.message, item.detail]
          .filter((value) => typeof value === "string" && value.trim())
          .join(": ");
      }
      return "";
    })
    .filter(Boolean)
    .join(" ");
};

function money(value, currency = "VND") {
  const amount = Number(value);
  if (!Number.isFinite(amount)) return "—";

  try {
    return new Intl.NumberFormat("vi-VN", {
      style: "currency",
      currency,
      maximumFractionDigits: 0,
    }).format(amount);
  } catch {
    return `${amount.toLocaleString("vi-VN")} ${currency}`;
  }
}

function formatTime(value) {
  if (!value) return "—";
  const match = String(value).match(/T(\d{2}):(\d{2})/);
  if (match) return `${match[1]}:${match[2]}`;

  const date = new Date(value);
  return Number.isNaN(date.getTime())
    ? String(value)
    : date.toLocaleTimeString("vi-VN", {
        hour: "2-digit",
        minute: "2-digit",
        hour12: false,
      });
}

function formatDate(value) {
  if (!value) return "—";
  const match = String(value).match(/^(\d{4})-(\d{2})-(\d{2})/);
  if (match) return `${match[3]}/${match[2]}/${match[1]}`;

  const date = new Date(value);
  return Number.isNaN(date.getTime())
    ? String(value)
    : date.toLocaleDateString("vi-VN");
}

export default function Booking() {
  const location = useLocation();
  const navigate = useNavigate();

  const flight = location.state?.flight || null;
  const search = location.state?.search || {};
  const offerId = String(
    location.state?.offerId || flight?.offer_id || ""
  ).trim();
  const snapshotToken = String(
    location.state?.snapshotToken || flight?.snapshot_token || ""
  ).trim();

  const passengerCount = Math.min(
    9,
    Math.max(1, Math.trunc(Number(flight?.passengerCount || search.passengers) || 1))
  );

  const [passengers, setPassengers] = useState(() =>
    Array.from({ length: passengerCount }, createPassenger)
  );
  const [contact, setContact] = useState({
    EmailLienHe: "",
    SDTLienHe: "",
  });
  const [confirmedDuffelNames, setConfirmedDuffelNames] = useState(false);
  const [loading, setLoading] = useState(false);
  const [error, setError] = useState("");
  const [errorCode, setErrorCode] = useState("");
  const [submitting, setSubmitting] = useState(false);
  const submittingRef = useRef(false);

  function updatePassenger(index, event) {
    const { name, value } = event.target;
    setPassengers((previous) =>
      previous.map((passenger, currentIndex) =>
        currentIndex === index
          ? { ...passenger, [name]: value }
          : passenger
      )
    );
    setConfirmedDuffelNames(false);
    setError("");
    setErrorCode("");
  }

  function updateContact(event) {
    const { name, value } = event.target;
    setContact((previous) => ({ ...previous, [name]: value }));
    setError("");
    setErrorCode("");
  }

  function validateForm() {
    if (!flight || !offerId || offerId !== String(flight.offer_id || "")) {
      return "Không tìm thấy Offer đã chọn. Vui lòng quay lại tìm chuyến bay.";
    }

    if (!snapshotToken) {
      return "Offer thiếu mã đối chiếu giá được ký từ hệ thống. Vui lòng tìm chuyến mới.";
    }

    if (passengers.length !== passengerCount) {
      return "Số lượng hành khách không khớp với chuyến bay đã chọn.";
    }

    for (let index = 0; index < passengers.length; index += 1) {
      const passenger = passengers[index];
      const familyName = normalizeName(passenger.FamilyName);
      const givenName = normalizeName(passenger.GivenName);
      const duffelFamilyName = toDuffelName(familyName);
      const duffelGivenName = toDuffelName(givenName);

      if (
        !familyName ||
        !givenName ||
        !passenger.CCCD.trim() ||
        !passenger.NgaySinh ||
        !passenger.GioiTinh ||
        !passenger.QuocTich.trim()
      ) {
        return `Vui lòng nhập đầy đủ thông tin hành khách thứ ${index + 1}.`;
      }

      if (
        familyName.length > 20 ||
        givenName.length > 20 ||
        duffelFamilyName.length > 20 ||
        duffelGivenName.length > 20
      ) {
        return `Họ hoặc tên Latin của hành khách thứ ${index + 1} vượt quá 20 ký tự.`;
      }

      if (
        !/^[A-Z]+(?:[ '-][A-Z]+)*$/.test(duffelFamilyName) ||
        !/^[A-Z]+(?:[ '-][A-Z]+)*$/.test(duffelGivenName)
      ) {
        return `Họ tên hành khách thứ ${index + 1} không thể chuyển đổi sang định dạng Latin được hỗ trợ.`;
      }

      if (passenger.CCCD.trim().length > 20) {
        return `Số CCCD/hộ chiếu của hành khách thứ ${index + 1} vượt quá 20 ký tự.`;
      }

      const age = getAgeAtDeparture(passenger.NgaySinh, search.departure);
      if (!Number.isInteger(age) || age < 18 || age > 120) {
        return `Hành khách thứ ${index + 1} phải từ đủ 18 tuổi tại ngày khởi hành.`;
      }
    }

    const identities = passengers.map((passenger) =>
      passenger.CCCD.trim().toUpperCase()
    );
    if (new Set(identities).size !== identities.length) {
      return "Số CCCD/hộ chiếu của các hành khách không được trùng nhau.";
    }

    if (!/^[^\s@]+@[^\s@]+\.[^\s@]+$/.test(contact.EmailLienHe.trim())) {
      return "Vui lòng nhập email liên hệ hợp lệ.";
    }

    if (!contact.SDTLienHe.trim()) {
      return "Vui lòng nhập số điện thoại liên hệ.";
    }

    if (!confirmedDuffelNames) {
      return "Vui lòng kiểm tra và xác nhận họ tên Latin trước khi tiếp tục.";
    }

    return "";
  }

  async function submitBooking(event) {
    event.preventDefault();

    if (submittingRef.current) return;

    setError("");
    setErrorCode("");

    const validationMessage = validateForm();
    if (validationMessage) {
      setError(validationMessage);
      return;
    }

    const token = sessionStorage.getItem("customer_token");
    if (!token) {
      navigate("/login", {
        replace: true,
        state: { from: location },
      });
      return;
    }

    submittingRef.current = true;
    setSubmitting(true);
    setLoading(true);

    const normalizedPassengers = passengers.map((passenger) => ({
      FamilyName: normalizeName(passenger.FamilyName),
      GivenName: normalizeName(passenger.GivenName),
      CCCD: passenger.CCCD.trim(),
      NgaySinh: passenger.NgaySinh,
      GioiTinh: passenger.GioiTinh,
      QuocTich: normalizeName(passenger.QuocTich),
    }));

    try {
      const response = await fetch(`${API}/api/user/bookings`, {
        method: "POST",
        headers: {
          Accept: "application/json",
          "Content-Type": "application/json",
          Authorization: `Bearer ${token}`,
        },
        body: JSON.stringify({
          offer_id: offerId,
          snapshot_token: snapshotToken,
          passengers: normalizedPassengers,
          passenger_count: passengerCount,
          confirm_duffel_names: true,
          contact: {
            EmailLienHe: contact.EmailLienHe.trim(),
            SDTLienHe: contact.SDTLienHe.trim(),
          },
        }),
      });

      const result = await response.json().catch(() => ({}));

      if (
        response.status === 401 ||
        String(result.message || "").trim().toLowerCase() === "unauthenticated."
      ) {
        sessionStorage.removeItem("customer_token");
        sessionStorage.removeItem("customer_user");
        navigate("/login", {
          replace: true,
          state: { from: location },
        });
        return;
      }

      if (!response.ok || result.success !== true) {
        setErrorCode(result.error_code || "");

        const detail = extractErrorMessages(result.errors);
        throw new Error(
          detail ||
            result.message ||
            `Không thể tạo yêu cầu đặt chỗ (HTTP ${response.status}).`
        );
      }

      if (
        result.internal_only !== true ||
        result.DaXacMinhGia !== true ||
        !result.data?.MaDatVe
      ) {
        throw new Error(
          "Backend chưa xác nhận yêu cầu đặt chỗ nội bộ và giá. Không thể chuyển sang thanh toán."
        );
      }

      navigate(
        `/user/payment?bookingId=${encodeURIComponent(result.data.MaDatVe)}`,
        {
          replace: true,
          state: {
            booking: result.data,
            internal_only: true,
            DaXacMinhGia: true,
          },
        }
      );
    } catch (err) {
      setError(err.message || "Có lỗi xảy ra khi tạo yêu cầu đặt chỗ.");
    } finally {
      submittingRef.current = false;
      setSubmitting(false);
      setLoading(false);
    }
  }

  if (!flight) {
    return (
      <main className="user-booking">
        <div className="booking-container">
          <section className="booking-alert">
            <div className="booking-alert-content">
              <strong>Chưa có chuyến bay được chọn</strong>
              <p>Vui lòng quay lại trang tìm kiếm và chọn một chuyến bay.</p>
            </div>
            <button
              type="button"
              className="booking-secondary-button"
              onClick={() => navigate("/user/flights")}
            >
              Quay lại tìm chuyến bay
            </button>
          </section>
        </div>
      </main>
    );
  }

  const fare = location.state?.selectedFare || flight.SelectedFare || {};
  return (
    <main className="user-booking">
      <div className="booking-container">
        <header className="booking-header">
          <div className="booking-breadcrumb">DVMB AIR <span>/</span> ĐẶT VÉ</div>
          <h1>Thông tin hành khách</h1>
          <p>Chuyến bay đã được chọn. Vui lòng nhập thông tin hành khách để tiếp tục.</p>
        </header>

        {location.state?.selectionMessage && (
          <div className="booking-alert booking-alert-success" role="status">
            <div className="booking-alert-content">
              <strong>Chọn chuyến bay thành công</strong>
              <p>{location.state.selectionMessage}</p>
            </div>
          </div>
        )}

        <section className="booking-flight">
          <div className="booking-section-heading">
            <div>
              <span className="booking-step">01</span>
              <h2>Chuyến bay đã chọn</h2>
            </div>
            <button
              type="button"
              className="booking-secondary-button"
              onClick={() => navigate("/user/flights")}
            >
              Đổi chuyến bay
            </button>
          </div>

          <div className="booking-flight-content">
            <div className="booking-airline">
              <strong>{flight.TenHang || "Hãng hàng không"}</strong>
              <span>{flight.SoHieuChuyenBay || "Thông tin từ Duffel"}</span>
            </div>

            <div className="booking-route">
              <div>
                <span>Điểm khởi hành</span>
                <strong>{flight.IATADi || "--"}</strong>
                <small>{flight.TenSanBayDi || ""}</small>
                <small>{formatTime(flight.GioKhoiHanh)} · {formatDate(flight.GioKhoiHanh)}</small>
              </div>

              <div className="booking-route-arrow">
                <span></span><span>✈</span><span></span>
              </div>

              <div className="booking-route-destination">
                <span>Điểm đến</span>
                <strong>{flight.IATADen || "--"}</strong>
                <small>{flight.TenSanBayDen || ""}</small>
                <small>{formatTime(flight.GioDen)} · {formatDate(flight.GioDen)}</small>
              </div>
            </div>

            {flight.ChieuVe && (
              <div className="booking-return-summary">
                <strong>Chiều về</strong>
                <span>
                  {flight.ChieuVe.IATADi || "--"} → {flight.ChieuVe.IATADen || "--"}
                </span>
                <span>
                  {formatTime(flight.ChieuVe.GioKhoiHanh)} · {formatDate(flight.ChieuVe.GioKhoiHanh)}
                </span>
              </div>
            )}

            <div className="booking-flight-summary">
              <div>
                <span>Số hành khách</span>
                <strong>{passengerCount} người</strong>
              </div>
              <div>
                <span>Hạng vé</span>
                <strong>{fare.TenHangVe || flight.CabinClass || "Theo Offer"}</strong>
              </div>
              <div>
                <span>Giá hiển thị từ Duffel</span>
                <strong className="booking-total">
                  {money(flight.TongGia ?? fare.GiaVe, flight.TienTe || fare.TienTe || "VND")}
                </strong>
              </div>
            </div>

            <p className="booking-description">
              Giá sẽ được xác minh lại với Duffel trước khi tạo yêu cầu thanh toán.
              Chọn chuyến chưa đồng nghĩa với hãng đã giữ chỗ hoặc xác nhận vé.
            </p>
          </div>
        </section>

        <form className="booking-form" onSubmit={submitBooking}>
          <section className="booking-section">
            <div className="booking-section-heading">
              <div>
                <span className="booking-step">02</span>
                <h2>Thông tin hành khách</h2>
              </div>
              <span className="booking-section-count">{passengerCount} người</span>
            </div>

            <p className="booking-description">
              Nhập họ và tên đúng theo giấy tờ. Hệ thống hiển thị bản Latin để bạn xác nhận.
            </p>

            {passengers.map((passenger, index) => (
              <fieldset className="booking-passenger" key={index}>
                <legend>
                  <span className="booking-passenger-number">{index + 1}</span>
                  Hành khách {index + 1}
                </legend>

                <div className="booking-name-fields">
                  <label className="booking-field">
                    <span>Họ <span className="booking-required">*</span></span>
                    <input
                      type="text"
                      name="FamilyName"
                      value={passenger.FamilyName}
                      onChange={(event) => updatePassenger(index, event)}
                      placeholder="Ví dụ: Nguyễn"
                      autoComplete="family-name"
                      maxLength={20}
                      required
                    />
                    <small>Family name</small>
                  </label>

                  <label className="booking-field">
                    <span>Tên đệm và tên <span className="booking-required">*</span></span>
                    <input
                      type="text"
                      name="GivenName"
                      value={passenger.GivenName}
                      onChange={(event) => updatePassenger(index, event)}
                      placeholder="Ví dụ: Văn Anh"
                      autoComplete="given-name"
                      maxLength={20}
                      required
                    />
                    <small>Given name(s)</small>
                  </label>
                </div>

                <div className="booking-name-notice">
                  Tên Latin dự kiến gửi cho hãng được chuyển đổi từ họ tên bạn nhập.
                  Hãy kiểm tra kỹ bản xem trước bên dưới trước khi xác nhận.
                </div>

                <div className="booking-name-preview">
                  <div>
                    <span>Tên gốc</span>
                    <strong>
                      {[normalizeName(passenger.FamilyName), normalizeName(passenger.GivenName)]
                        .filter(Boolean).join(" ") || "Chưa nhập"}
                    </strong>
                  </div>
                  <div>
                    <span>Tên Latin dự kiến</span>
                    <strong>
                      {[toDuffelName(passenger.FamilyName), toDuffelName(passenger.GivenName)]
                        .filter(Boolean).join(" ") || "Chưa nhập"}
                    </strong>
                  </div>
                </div>

                <div className="booking-fields-grid">
                  <label className="booking-field">
                    <span>Số CCCD / Hộ chiếu <span className="booking-required">*</span></span>
                    <input
                      type="text"
                      name="CCCD"
                      value={passenger.CCCD}
                      onChange={(event) => updatePassenger(index, event)}
                      placeholder="Nhập số giấy tờ"
                      maxLength={20}
                      autoComplete="off"
                      required
                    />
                  </label>

                  <label className="booking-field">
                    <span>Ngày sinh <span className="booking-required">*</span></span>
                    <input
                      type="date"
                      name="NgaySinh"
                      value={passenger.NgaySinh}
                      onChange={(event) => updatePassenger(index, event)}
                      max={new Date().toISOString().slice(0, 10)}
                      required
                    />
                    <small>
                      Tuổi tại ngày đi: {getAgeAtDeparture(passenger.NgaySinh, search.departure) ?? "Chưa xác định"}
                    </small>
                  </label>

                  <label className="booking-field">
                    <span>Giới tính <span className="booking-required">*</span></span>
                    <select
                      name="GioiTinh"
                      value={passenger.GioiTinh}
                      onChange={(event) => updatePassenger(index, event)}
                      required
                    >
                      <option value="Nam">Nam</option>
                      <option value="Nữ">Nữ</option>
                    </select>
                  </label>

                  <label className="booking-field">
                    <span>Quốc tịch <span className="booking-required">*</span></span>
                    <input
                      type="text"
                      name="QuocTich"
                      value={passenger.QuocTich}
                      onChange={(event) => updatePassenger(index, event)}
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
                <span className="booking-step">03</span>
                <h2>Xác nhận họ tên</h2>
              </div>
            </div>

            <label className="booking-name-confirmation-check">
              <input
                type="checkbox"
                checked={confirmedDuffelNames}
                onChange={(event) => setConfirmedDuffelNames(event.target.checked)}
              />
              <span>
                Tôi đã kiểm tra bản tên Latin dự kiến của tất cả hành khách
                và xác nhận tên đúng theo giấy tờ đi lại.
              </span>
            </label>
          </section>

          <section className="booking-section booking-contact">
            <div className="booking-section-heading">
              <div>
                <span className="booking-step">04</span>
                <h2>Thông tin liên hệ</h2>
              </div>
            </div>

            <div className="booking-fields-grid">
              <label className="booking-field">
                <span>Email <span className="booking-required">*</span></span>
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
                <span>Số điện thoại <span className="booking-required">*</span></span>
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
            <div className="booking-alert booking-alert-error" role="alert">
              <div className="booking-alert-content">
                <strong>
                  {errorCode === "DUFFEL_PROVIDER_ERROR"
                    ? "Nguồn cung cấp đang gặp lỗi"
                    : errorCode === "OFFER_PRICE_CHANGED"
                      ? "Giá chuyến bay đã thay đổi"
                      : "Không thể tiếp tục đặt vé"}
                </strong>
                <p>{error}</p>
              </div>
              <button
                type="button"
                className="booking-secondary-button"
                onClick={() =>
                  navigate(
                    errorCode === "BOOKING_ALREADY_EXISTS"
                      ? "/user/bookings"
                      : "/user/flights"
                  )
                }
              >
                {errorCode === "BOOKING_ALREADY_EXISTS"
                  ? "Mở lịch sử đặt vé"
                  : "Tìm chuyến mới"}
              </button>
            </div>
          )}

          <div className="booking-submit-area">
            <p>
              Bước tiếp theo sẽ xác minh Offer và giá trực tiếp với Duffel.
              Chỉ khi xác minh thành công, DVMB Air mới tạo yêu cầu thanh toán nội bộ.
            </p>
            <button
              type="submit"
              className="booking-submit-button"
              disabled={loading || submitting}
            >
              {loading ? "Đang xác minh Offer và tạo yêu cầu..." : "Xác nhận thông tin và tiếp tục thanh toán"}
            </button>
          </div>
        </form>
      </div>
    </main>
  );
}
