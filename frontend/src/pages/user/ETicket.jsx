import { useEffect, useState } from "react";
import { useLocation, useNavigate } from "react-router-dom";
import { QRCodeSVG } from "qrcode.react";
import "./ETicket.css";

const API = (import.meta.env.VITE_API_BASE_URL || "http://127.0.0.1:8000").replace(/\/$/, "");

const formatMoney = (value, currency = "VND") => {
  const number = Number(value);
  if (!Number.isFinite(number)) return "—";

  try {
    return new Intl.NumberFormat("vi-VN", {
      style: "currency",
      currency: currency || "VND",
      maximumFractionDigits: 0,
    }).format(number);
  } catch {
    return `${number.toLocaleString("vi-VN")} ${currency || ""}`.trim();
  }
};

const formatDate = (value) => {
  if (!value) return "—";
  const date = new Date(value);
  if (Number.isNaN(date.getTime())) return value;
  return new Intl.DateTimeFormat("vi-VN", {
    dateStyle: "medium",
    timeStyle: "short",
  }).format(date);
};

export default function ETicket() {
  const location = useLocation();
  const navigate = useNavigate();
  const [tickets, setTickets] = useState([]);
  const [loading, setLoading] = useState(true);
  const [error, setError] = useState("");

  useEffect(() => {
    const token = sessionStorage.getItem("customer_token");
    if (!token) {
      navigate("/login", {
        replace: true,
        state: { from: `${location.pathname}${location.search}` },
      });
      setLoading(false);
      return;
    }

    fetch(`${API}/api/user/tickets`, {
      headers: { Accept: "application/json", Authorization: `Bearer ${token}` },
    })
      .then(async (response) => {
        const result = await response.json().catch(() => ({}));
        if (!response.ok || !result.success) {
          const requestError = new Error(result.message || "Không tải được vé điện tử.");
          requestError.status = response.status;
          throw requestError;
        }
        setTickets(Array.isArray(result.data) ? result.data : []);
      })
      .catch((err) => {
        if (err.status === 401 || String(err.message || "").trim().toLowerCase() === "unauthenticated.") {
          sessionStorage.removeItem("customer_token");
          sessionStorage.removeItem("customer_user");
          navigate("/login", { replace: true, state: { from: `${location.pathname}${location.search}` } });
          return;
        }
        setError(err.message || "Không tải được vé điện tử.");
      })
      .finally(() => setLoading(false));
  }, [location.pathname, location.search, navigate]);

  return (
    <main className="user-eticket">
      <header className="eticket-header">
        <span>DVMB AIR / VÉ VÀ XÁC NHẬN ĐẶT CHỖ</span>
        <h1>Vé điện tử và QR xác nhận của tôi</h1>
        <p>Vé điện tử do hãng phát hành và QR xác nhận nội bộ DVMB Air được hiển thị riêng biệt.</p>
      </header>

      {loading && <p className="ticket-message">Đang tải dữ liệu...</p>}
      {error && <p className="ticket-error">{error}</p>}

      {!loading && !error && tickets.length === 0 && (
        <section className="ticket-empty">
          <h2>Chưa có vé hoặc QR xác nhận</h2>
          <p>Thông tin sẽ xuất hiện tại đây sau khi hoàn tất quy trình phát hành tương ứng.</p>
          <button onClick={() => navigate("/user/bookings")}>Xem lịch sử đặt vé</button>
        </section>
      )}

      <section className="ticket-list">
        {tickets.map((ticket, index) => {
          const isInternal = ticket.LoaiVe === "XacNhanDatChoNoiBoDVMB";
          const confirmation = ticket.DuLieuXacNhan || {};

          if (isInternal) {
            return (
              <article className="ticket-card ticket-card--internal" key={`qr-${ticket.MaQR || ticket.MaDatVe || index}`}>
                <div className="ticket-top">
                  <strong>DVMB AIR</strong>
                  <span>QR XÁC NHẬN NỘI BỘ</span>
                </div>

                <div className="internal-ticket-layout">
                  <div className="internal-ticket-qr">
                    {ticket.DuLieuQR ? (
                      <QRCodeSVG value={ticket.DuLieuQR} size={320} level="L" includeMargin />
                    ) : (
                      <p>Không có dữ liệu QR.</p>
                    )}
                    <strong>{ticket.MaXacNhan || "—"}</strong>
                    <small>Quét để đọc dữ liệu xác nhận được lưu trong mã QR.</small>
                  </div>

                  <div className="internal-ticket-details">
                    <span className="internal-ticket-label">XÁC NHẬN ĐẶT CHỖ NỘI BỘ</span>
                    <h2>{confirmation.booking_reference || ticket.MaDatCho || "Đơn đặt vé DVMB Air"}</h2>
                    <p><strong>Mã đơn:</strong> #{ticket.MaDatVe}</p>
                    <p><strong>Người đặt:</strong> {confirmation.booker_name || ticket.HoTen || "—"}</p>
                    <p><strong>Ngày đặt:</strong> {formatDate(confirmation.booking_date)}</p>
                    <p><strong>Ngày phát hành QR:</strong> {formatDate(ticket.NgayPhatHanh)}</p>
                    <p><strong>Trạng thái:</strong> {ticket.TrangThai || "DaXacNhan"}</p>
                    <p><strong>Thanh toán:</strong> {confirmation.payment_status || "DaThanhToan"}</p>
                    <p><strong>Tổng tiền:</strong> {formatMoney(confirmation.total_amount ?? ticket.TongTien, confirmation.currency || ticket.TienTe || "VND")}</p>
                  </div>
                </div>

                {Array.isArray(confirmation.passengers) && confirmation.passengers.length > 0 && (
                  <div className="internal-ticket-section">
                    <h3>Hành khách</h3>
                    <ul>
                      {confirmation.passengers.map((passenger, passengerIndex) => (
                        <li key={`${passenger.name || "passenger"}-${passengerIndex}`}>
                          <span>{passenger.name || "—"}</span>
                          {passenger.seat && <small>Ghế: {passenger.seat}</small>}
                        </li>
                      ))}
                    </ul>
                  </div>
                )}

                {Array.isArray(confirmation.itinerary) && confirmation.itinerary.length > 0 && (
                  <div className="internal-ticket-section">
                    <h3>Thông tin hành trình đã lưu</h3>
                    <div className="internal-itinerary-list">
                      {confirmation.itinerary.map((segment, segmentIndex) => (
                        <article key={`${segment.flight || "segment"}-${segmentIndex}`}>
                          <strong>{segment.flight || "Chuyến bay"}{segment.airline ? ` · ${segment.airline}` : ""}</strong>
                          <span>{segment.from || "—"} {segment.from_name ? `(${segment.from_name})` : ""} → {segment.to || "—"} {segment.to_name ? `(${segment.to_name})` : ""}</span>
                          <small>Khởi hành: {formatDate(segment.departure)} · Đến: {formatDate(segment.arrival)}</small>
                        </article>
                      ))}
                    </div>
                  </div>
                )}

                <div className="internal-ticket-warning">
                  QR này chỉ xác nhận thông tin đặt chỗ trong hệ thống DVMB Air. QR không phải vé điện tử của hãng hàng không và không xác nhận hãng đã giữ chỗ hoặc phát hành vé.
                </div>
              </article>
            );
          }

          return (
            <article className="ticket-card ticket-card--airline" key={ticket.MaVe || index}>
              <div className="ticket-top"><strong>DVMB AIR</strong><span>VÉ ĐIỆN TỬ HÃNG HÀNG KHÔNG</span></div>
              <h2>{ticket.SoVe || "Mã vé đang cập nhật"}</h2>
              <p>Mã đặt chỗ: {ticket.MaDatCho || "—"}</p>
              <p>Hành khách: {ticket.HoTen || "—"}</p>
              <p>Ngày phát hành: {formatDate(ticket.NgayPhatHanh)}</p>
              <p>Trạng thái: <strong>{ticket.TrangThai || "—"}</strong></p>
              {Array.isArray(ticket.HanhTrinh) && ticket.HanhTrinh.map((journey, journeyIndex) => (
                <div className="airline-ticket-journey" key={journeyIndex}>
                  <strong>{journey.IATADi || "—"} → {journey.IATADen || "—"}</strong>
                  <span>Khởi hành: {formatDate(journey.GioKhoiHanh)}</span>
                  <span>Đến: {formatDate(journey.GioDen)}</span>
                </div>
              ))}
            </article>
          );
        })}
      </section>
    </main>
  );
}
