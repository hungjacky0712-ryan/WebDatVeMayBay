import { useEffect, useState } from "react";
import { useLocation, useNavigate } from "react-router-dom";
import "./ETicket.css";

const API = (import.meta.env.VITE_API_BASE_URL || "http://127.0.0.1:8000").replace(/\/$/, "");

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
      headers: { Accept: "application/json", Authorization: `Bearer ${token}` }
    })
      .then(async response => {
        const result = await response.json().catch(() => ({}));
        if (!response.ok || !result.success) {
          const requestError = new Error(result.message || "Không tải được vé điện tử.");
          requestError.status = response.status;
          throw requestError;
        }
        setTickets(result.data || []);
      })
      .catch(err => {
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
      <header><span>DVMB AIR / VÉ ĐIỆN TỬ</span><h1>Vé điện tử của tôi</h1></header>
      {loading && <p>Đang tải vé...</p>}
      {error && <p className="ticket-error">{error}</p>}
      {!loading && !error && tickets.length === 0 && (
        <section className="ticket-empty">
          <h2>Chưa có vé điện tử</h2>
          <p>Vé sẽ hiển thị tại đây sau khi đặt chỗ và phát hành thành công.</p>
          <button onClick={() => navigate("/user/bookings")}>Xem lịch sử đặt vé</button>
        </section>
      )}
      <section className="ticket-list">
        {tickets.map((ticket, index) => (
          <article className="ticket-card" key={ticket.MaVe || index}>
            <div className="ticket-top"><strong>DVMB AIR</strong><span>VÉ ĐIỆN TỬ</span></div>
            <h2>{ticket.SoVe || "Mã vé đang cập nhật"}</h2>
            <p>Mã đặt chỗ: {ticket.MaDatCho || "—"}</p>
            <p>Hành khách: {ticket.HoTen || "—"}</p>
            <p>Ngày phát hành: {ticket.NgayPhatHanh || "—"}</p>
            <p>Trạng thái: <strong>{ticket.TrangThai || "—"}</strong></p>
          </article>
        ))}
      </section>
    </main>
  );
}
