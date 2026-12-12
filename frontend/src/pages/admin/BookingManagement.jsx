import { useCallback, useEffect, useState } from "react";
import { QRCodeSVG } from "qrcode.react";
import "./BookingManagement.css";

const API_BASE = (
  import.meta.env.VITE_API_BASE_URL || "http://127.0.0.1:8000"
).replace(/\/$/, "");

const formatMoney = (value) => {
  const number = Number(value);

  if (!Number.isFinite(number)) return "—";

  return new Intl.NumberFormat("vi-VN", {
    style: "currency",
    currency: "VND",
  }).format(number);
};

const formatDate = (value) => {
  if (!value) return "—";

  const date = new Date(value);

  if (Number.isNaN(date.getTime())) return value;

  return new Intl.DateTimeFormat("vi-VN", {
    dateStyle: "short",
    timeStyle: "short",
  }).format(date);
};

function getStatusClass(status) {
  const value = String(status || "").toLowerCase();

  if (value.includes("thanhcong") || value.includes("hoanthanh")) {
    return "booking-status--success";
  }

  if (value.includes("huy") || value.includes("thatbai")) {
    return "booking-status--danger";
  }

  if (value.includes("cho") || value.includes("pending")) {
    return "booking-status--pending";
  }

  return "booking-status--default";
}

export default function BookingManagement() {
  const [bookings, setBookings] = useState([]);
  const [pagination, setPagination] = useState({
    current_page: 1,
    last_page: 1,
    total: 0,
  });

  const [searchInput, setSearchInput] = useState("");
  const [search, setSearch] = useState("");
  const [page, setPage] = useState(1);

  const [loading, setLoading] = useState(true);
  const [error, setError] = useState("");

  const [selectedBooking, setSelectedBooking] = useState(null);
  const [detailLoading, setDetailLoading] = useState(false);
  const [detailError, setDetailError] = useState("");
  const [issuingBookingId, setIssuingBookingId] = useState(null);
  const [cancellingBookingId, setCancellingBookingId] = useState(null);
  const [issueNotice, setIssueNotice] = useState("");

  const getHeaders = () => {
    const token = sessionStorage.getItem("admin_token");

    return {
      Accept: "application/json",
      ...(token ? { Authorization: `Bearer ${token}` } : {}),
    };
  };

  const loadBookings = useCallback(async () => {
    setLoading(true);
    setError("");

    try {
      const params = new URLSearchParams({
        page: String(page),
      });

      if (search.trim()) {
        params.set("search", search.trim());
      }

      const response = await fetch(
        `${API_BASE}/api/datve?${params.toString()}`,
        {
          method: "GET",
          headers: getHeaders(),
        }
      );

      const result = await response.json();

      if (!response.ok || !result.success) {
        throw new Error(
          result.message || `Không thể tải danh sách đặt vé (${response.status}).`
        );
      }

      setBookings(Array.isArray(result.data) ? result.data : []);

      setPagination(
        result.pagination || {
          current_page: 1,
          last_page: 1,
          total: 0,
        }
      );
    } catch (err) {
      setBookings([]);
      setError(err.message || "Có lỗi khi tải dữ liệu đặt vé.");
    } finally {
      setLoading(false);
    }
  }, [page, search]);

  useEffect(() => {
    loadBookings();
  }, [loadBookings]);

  const handleSearch = (event) => {
    event.preventDefault();
    setPage(1);
    setSearch(searchInput.trim());
  };

  const openBookingDetail = async (id) => {
    setSelectedBooking(null);
    setDetailError("");
    setDetailLoading(true);

    try {
      const response = await fetch(
        `${API_BASE}/api/datve/${encodeURIComponent(id)}`,
        {
          method: "GET",
          headers: getHeaders(),
        }
      );

      const result = await response.json();

      if (!response.ok || !result.success) {
        throw new Error(
          result.message || "Không thể tải chi tiết đơn đặt vé."
        );
      }

      setSelectedBooking(result.data);
    } catch (err) {
      setDetailError(err.message || "Có lỗi khi tải chi tiết.");
    } finally {
      setDetailLoading(false);
    }
  };

  const closeDetail = () => {
    setSelectedBooking(null);
    setDetailError("");
    setIssueNotice("");
  };

  const cancelUnpaidBooking = async (booking) => {
    const ok = window.confirm(
      "Xác nhận hủy đơn chưa thanh toán trên Duffel và đóng mã QR SePay?\n\nKhông thể tự khôi phục Order sau khi Duffel xác nhận hủy."
    );

    if (!ok) return;

    setCancellingBookingId(booking.MaDatVe);
    setDetailError("");
    setIssueNotice("");

    try {
      const response = await fetch(
        `${API_BASE}/api/datve/${booking.MaDatVe}/cancel-unpaid`,
        {
          method: "POST",
          headers: {
            ...getHeaders(),
            "Content-Type": "application/json",
          },
          body: JSON.stringify({}),
        }
      );

      const result = await response.json().catch(() => ({}));

      if (!response.ok || !result.success) {
        throw new Error(
          result.message || `Không thể hủy đơn (${response.status}).`
        );
      }

      setIssueNotice(
        result.warning
          ? `${result.message} ${result.warning}`
          : result.message || "Đã hủy đơn chờ thanh toán."
      );

      await openBookingDetail(booking.MaDatVe);
      await loadBookings();
    } catch (err) {
      setDetailError(err.message || "Không thể hủy đơn.");
    } finally {
      setCancellingBookingId(null);
    }
  };

  const issueBookingQr = async (booking) => {
    const confirmed = window.confirm(
      "Phát hành một QR xác nhận đặt chỗ nội bộ DVMB Air cho toàn bộ đơn này?\n\nQR chỉ xác nhận quy trình nội bộ, không phải vé điện tử của hãng hàng không và không xác nhận hãng đã giữ chỗ."
    );

    if (!confirmed) return;

    setIssuingBookingId(booking.MaDatVe);
    setDetailError("");
    setIssueNotice("");

    try {
      const response = await fetch(
        `${API_BASE}/api/datve/${booking.MaDatVe}/issue-qr`,
        {
          method: "POST",
          headers: {
            ...getHeaders(),
            "Content-Type": "application/json",
          },
          body: JSON.stringify({}),
        }
      );
      const result = await response.json().catch(() => ({}));

      if (!response.ok || !result.success) {
        throw new Error(
          result.message || `Không thể phát hành QR (${response.status}).`
        );
      }

      setIssueNotice(result.message || "Đã xử lý QR xác nhận nội bộ.");
      await openBookingDetail(booking.MaDatVe);
      await loadBookings();
    } catch (err) {
      setDetailError(err.message || "Không thể phát hành QR xác nhận nội bộ.");
    } finally {
      setIssuingBookingId(null);
    }
  };

  const issueTickets = async (booking) => {
    const confirmed = window.confirm(
      "Bạn xác nhận duyệt xuất vé cho đơn này?\n\nHệ thống sẽ tự kiểm tra Order Duffel, đối soát lịch sử thanh toán, sử dụng số dư Duffel nếu Order còn chờ thanh toán và lưu vé điện tử chính thức khi Duffel phát hành. Nếu giao dịch đang xử lý hoặc kết quả chưa rõ, hệ thống sẽ dừng để tránh thanh toán trùng."
    );

    if (!confirmed) return;

    setIssuingBookingId(booking.MaDatVe);
    setDetailError("");
    setIssueNotice("");

    try {
      const response = await fetch(
        `${API_BASE}/api/datve/${booking.MaDatVe}/issue-tickets`,
        {
          method: "POST",
          headers: {
            ...getHeaders(),
            "Content-Type": "application/json",
          },
          body: JSON.stringify({}),
        }
      );

      const result = await response.json().catch(() => ({}));

      if (!response.ok || !result.success) {
        throw new Error(
          result.message || `Không thể phát hành vé (${response.status}).`
        );
      }

      const count = result.data?.ticket_count;

      setIssueNotice(
        count
          ? `${result.message} Tổng số vé: ${count}.`
          : result.message || "Đã xử lý yêu cầu duyệt xuất vé."
      );

      await openBookingDetail(booking.MaDatVe);
      await loadBookings();
    } catch (err) {
      setDetailError(
        err.message || "Không thể xử lý duyệt xuất vé Duffel."
      );
    } finally {
      setIssuingBookingId(null);
    }
  };

  return (
    <main className="booking-page">
      <header className="booking-header">
        <div>
          <span className="booking-eyebrow">DVMB AIR / ADMIN</span>
          <h1>Quản lý đặt vé</h1>
          <p>
            Theo dõi đơn đặt vé, thông tin khách hàng và tình trạng thanh toán.
          </p>
        </div>

        <button
          type="button"
          className="booking-refresh"
          onClick={loadBookings}
          disabled={loading}
        >
          {loading ? "Đang tải..." : "↻ Làm mới"}
        </button>
      </header>

      <section className="booking-summary">
        <div className="booking-summary-card">
          <span>Tổng đơn đặt vé</span>
          <strong>{pagination.total ?? 0}</strong>
        </div>

        <div className="booking-summary-card">
          <span>Số đơn trên trang</span>
          <strong>{bookings.length}</strong>
        </div>
      </section>

      <section className="booking-panel">
        <form className="booking-search" onSubmit={handleSearch}>
          <input
            type="search"
            value={searchInput}
            onChange={(event) => setSearchInput(event.target.value)}
            placeholder="Tìm mã đặt chỗ, tên khách hàng, email, số điện thoại..."
          />

          <button type="submit">Tìm kiếm</button>

          <button
            type="button"
            className="booking-reset"
            onClick={() => {
              setSearchInput("");
              setSearch("");
              setPage(1);
            }}
          >
            Xóa lọc
          </button>
        </form>

        {error && (
          <div className="booking-alert booking-alert--error">
            <strong>Không tải được dữ liệu</strong>
            <p>{error}</p>
            <small>
              Kiểm tra API backend, token Admin và kết nối máy chủ.
            </small>
          </div>
        )}

        <div className="booking-table-wrapper">
          <table className="booking-table">
            <thead>
              <tr>
                <th>Mã đơn</th>
                <th>Mã đặt chỗ</th>
                <th>Khách hàng</th>
                <th>Ngày đặt</th>
                <th>Số chi tiết</th>
                <th>Tổng tiền</th>
                <th>Trạng thái</th>
                <th>Thao tác</th>
              </tr>
            </thead>

            <tbody>
              {loading ? (
                <tr>
                  <td colSpan="8" className="booking-empty">
                    Đang tải dữ liệu...
                  </td>
                </tr>
              ) : error ? (
                <tr>
                  <td colSpan="8" className="booking-empty">
                    Không thể hiển thị dữ liệu.
                  </td>
                </tr>
              ) : bookings.length === 0 ? (
                <tr>
                  <td colSpan="8" className="booking-empty">
                    Không tìm thấy đơn đặt vé.
                  </td>
                </tr>
              ) : (
                bookings.map((booking) => (
                  <tr key={booking.MaDatVe}>
                    <td className="booking-id">
                      #{booking.MaDatVe}
                    </td>

                    <td>{booking.MaDatCho}</td>

                    <td>
                      <strong>{booking.TenKhachHang || "—"}</strong>
                      <small>{booking.EmailLienHe || "—"}</small>
                    </td>

                    <td>{formatDate(booking.NgayDat)}</td>

                    <td>{booking.SoLuongChiTiet ?? 0}</td>

                    <td className="booking-money">
                      {formatMoney(booking.TongTien)}
                    </td>

                    <td>
                      <span
                        className={`booking-status ${getStatusClass(
                          booking.TrangThai
                        )}`}
                      >
                        {booking.TrangThai || "Chưa xác định"}
                      </span>
                    </td>

                    <td>
                      <button
                        type="button"
                        className="booking-detail-button"
                        onClick={() => openBookingDetail(booking.MaDatVe)}
                      >
                        Chi tiết
                      </button>
                    </td>
                  </tr>
                ))
              )}
            </tbody>
          </table>
        </div>

        <footer className="booking-pagination">
          <span>
            Trang {pagination.current_page || 1} / {pagination.last_page || 1}
            {" · "}
            Tổng {pagination.total || 0} đơn
          </span>

          <div>
            <button
              type="button"
              disabled={page <= 1 || loading}
              onClick={() => setPage((current) => Math.max(1, current - 1))}
            >
              Trước
            </button>

            <button
              type="button"
              disabled={page >= (pagination.last_page || 1) || loading}
              onClick={() =>
                setPage((current) =>
                  Math.min(pagination.last_page || 1, current + 1)
                )
              }
            >
              Sau
            </button>
          </div>
        </footer>
      </section>

      {(selectedBooking || detailLoading || detailError) && (
        <div className="booking-modal-backdrop" onClick={closeDetail}>
          <section
            className="booking-modal"
            role="dialog"
            aria-modal="true"
            aria-labelledby="booking-detail-title"
            onClick={(event) => event.stopPropagation()}
          >
            <header className="booking-modal-header">
              <div>
                <span className="booking-eyebrow">CHI TIẾT ĐƠN HÀNG</span>
                <h2 id="booking-detail-title">Thông tin đặt vé</h2>
              </div>

              <button
                type="button"
                className="booking-modal-close"
                onClick={closeDetail}
                aria-label="Đóng"
              >
                ×
              </button>
            </header>

            {detailLoading && (
              <p className="booking-modal-message">Đang tải chi tiết...</p>
            )}

            {detailError && (
              <div className="booking-alert booking-alert--error">
                {detailError}
              </div>
            )}

            {selectedBooking && (
              <div className="booking-detail-content">
                <div className="booking-detail-grid">
                  <div>
                    <span>Mã đặt vé</span>
                    <strong>#{selectedBooking.booking.MaDatVe}</strong>
                  </div>

                  <div>
                    <span>Mã đặt chỗ</span>
                    <strong>{selectedBooking.booking.MaDatCho}</strong>
                  </div>

                  <div>
                    <span>Khách hàng</span>
                    <strong>
                      {selectedBooking.booking.TenKhachHang}
                    </strong>
                  </div>

                  <div>
                    <span>Email liên hệ</span>
                    <strong>
                      {selectedBooking.booking.EmailLienHe}
                    </strong>
                  </div>

                  <div>
                    <span>Số điện thoại</span>
                    <strong>
                      {selectedBooking.booking.SDTLienHe || "—"}
                    </strong>
                  </div>

                  <div>
                    <span>Ngày đặt</span>
                    <strong>
                      {formatDate(selectedBooking.booking.NgayDat)}
                    </strong>
                  </div>

                  <div>
                    <span>Trạng thái</span>
                    <strong>
                      {selectedBooking.booking.TrangThai}
                    </strong>
                  </div>

                  <div>
                    <span>Tổng tiền</span>
                    <strong className="booking-money">
                      {formatMoney(selectedBooking.booking.TongTien)}
                    </strong>
                  </div>
                </div>

                <h3>Hành khách và chuyến bay</h3>

                {selectedBooking.details?.length ? (
                  <div className="booking-detail-list">
                    {selectedBooking.details.map((detail) => (
                      <article
                        className="booking-detail-item"
                        key={detail.MaChiTiet}
                      >
                        <strong>
                          {detail.TenHanhKhach || "Chưa có tên hành khách"}
                        </strong>

                        <span>
                          Chuyến bay: {detail.SoHieuChuyenBay || "—"}
                        </span>

                        <span>
                          Khởi hành: {formatDate(detail.GioKhoiHanh)}
                        </span>

                        <span>
                          Đến: {formatDate(detail.GioDen)}
                        </span>

                        <span>Ghế: {detail.SoGhe || "Chưa xếp"}</span>

                        <span>
                          Giá vé: {formatMoney(detail.GiaVe)}
                        </span>

                        <span>
                          Số vé điện tử: {detail.SoVe || "Chưa phát hành"}
                        </span>
                      </article>
                    ))}
                  </div>
                ) : (
                  <p className="booking-modal-message">
                    Đơn đặt vé chưa có chi tiết hành khách.
                  </p>
                )}

                <h3>Thông tin thanh toán</h3>

                {selectedBooking.payments?.length ? (
                  <div className="booking-detail-list">
                    {selectedBooking.payments.map((payment) => (
                      <article
                        className="booking-detail-item"
                        key={payment.MaThanhToan}
                      >
                        <strong>
                          Thanh toán #{payment.MaThanhToan}
                        </strong>

                        <span>Phương thức: {payment.PhuongThuc}</span>

                        <span>Trạng thái: {payment.TrangThai}</span>

                        <span>
                          Số tiền: {formatMoney(payment.SoTien)}
                        </span>

                        <span>
                          Mã giao dịch: {payment.MaGiaoDich || "—"}
                        </span>

                        <span>
                          Ngày thanh toán: {formatDate(payment.NgayThanhToan)}
                        </span>
                      </article>
                    ))}
                  </div>
                ) : (
                  <p className="booking-modal-message">
                    Chưa có thông tin thanh toán.
                  </p>
                )}

                {selectedBooking.booking.NguonDatVe === "Duffel" &&
                  selectedBooking.booking.MaOrderDuffel &&
                  selectedBooking.booking.TrangThai === "ChoThanhToan" &&
                  selectedBooking.booking.CancellationStatus !== "confirmed" &&
                  !selectedBooking.payments?.some(
                    (payment) => payment.TrangThai === "DaThanhToan"
                  ) && (
                    <section className="booking-cancel-section">
                      <h3>Hủy đơn đang chờ thanh toán</h3>
                      <p>
                        Hủy Order HOLD trên Duffel và đóng mã QR SePay
                        chưa nhận giao dịch.
                      </p>
                      <button
                        type="button"
                        className="booking-cancel-button"
                        disabled={
                          cancellingBookingId === selectedBooking.booking.MaDatVe
                        }
                        onClick={() =>
                          cancelUnpaidBooking(selectedBooking.booking)
                        }
                      >
                        {cancellingBookingId === selectedBooking.booking.MaDatVe
                          ? "Đang hủy đơn..."
                          : "Hủy đơn chờ thanh toán"}
                      </button>
                    </section>
                  )}

                {selectedBooking.booking.NguonDatVe === "DVMB_NOI_BO" && (
                  <section className="booking-qr-section">
                    <h3>QR xác nhận đặt chỗ nội bộ DVMB Air</h3>
                    <p>
                      QR gắn với toàn bộ đơn đặt vé. Đây là xác nhận nội bộ sau thanh toán,
                      không phải vé điện tử của hãng hàng không và không chứng minh hãng đã giữ chỗ.
                    </p>

                    {selectedBooking.qr_confirmation?.DuLieuQR ? (
                      <div className="booking-qr-issued">
                        <QRCodeSVG
                          value={selectedBooking.qr_confirmation.DuLieuQR}
                          size={320}
                          level="L"
                          includeMargin
                        />
                        <div>
                          <strong>Đã phát hành QR</strong>
                          <span>Mã xác nhận: {selectedBooking.qr_confirmation.MaXacNhan}</span>
                          <span>Ngày phát hành: {formatDate(selectedBooking.qr_confirmation.NgayPhatHanh)}</span>
                          <span>Trạng thái đơn: {selectedBooking.booking.TrangThai}</span>
                        </div>
                      </div>
                    ) : (
                      <>
                        {selectedBooking.payments?.some(
                          (payment) => payment.TrangThai === "DaThanhToan"
                        ) ? (
                          <button
                            type="button"
                            className="booking-qr-button"
                            disabled={
                              issuingBookingId === selectedBooking.booking.MaDatVe ||
                              !["ChoXacNhan", "DaXacNhan"].includes(selectedBooking.booking.TrangThai)
                            }
                            onClick={() => issueBookingQr(selectedBooking.booking)}
                          >
                            {issuingBookingId === selectedBooking.booking.MaDatVe
                              ? "Đang phát hành QR..."
                              : "Phát hành QR xác nhận"}
                          </button>
                        ) : (
                          <p className="booking-qr-pending">
                            Chưa thể phát hành: đơn cần có thanh toán ở trạng thái DaThanhToan.
                          </p>
                        )}
                      </>
                    )}
                  </section>
                )}

                {selectedBooking.booking.NguonDatVe === "Duffel" &&
                  selectedBooking.booking.MaOrderDuffel &&
                  ["ChoXacNhan", "DaXacNhan"].includes(
                    selectedBooking.booking.TrangThai
                  ) &&
                  selectedBooking.details?.length > 0 &&
                  selectedBooking.payments?.some(
                    (payment) => payment.TrangThai === "DaThanhToan"
                  ) && (
                    <section className="booking-issue-section">
                      <h3>Duyệt xuất vé điện tử</h3>

                      {selectedBooking.details.every(
                        (detail) => Boolean(detail.SoVe)
                      ) ? (
                        <p>
                          Đơn đã có đủ vé điện tử cho tất cả hành khách.
                        </p>
                      ) : (
                        <>
                          <p>
                            Khi Admin duyệt, hệ thống tự kiểm tra Order Duffel,
                            đối soát các giao dịch trước đó và thanh toán bằng
                            số dư Duffel nếu Order còn chờ thanh toán. Vé chỉ
                            được lưu sau khi Duffel trả chứng từ điện tử thật.
                          </p>

                          <button
                            type="button"
                            className="booking-issue-button"
                            disabled={
                              issuingBookingId ===
                              selectedBooking.booking.MaDatVe
                            }
                            onClick={() =>
                              issueTickets(selectedBooking.booking)
                            }
                          >
                            {issuingBookingId ===
                            selectedBooking.booking.MaDatVe
                              ? "Đang xử lý duyệt xuất vé..."
                              : "Duyệt và phát hành vé"}
                          </button>
                        </>
                      )}
                    </section>
                  )}

                {issueNotice && (
                  <div className="booking-alert booking-alert--success">
                    {issueNotice}
                  </div>
                )}
              </div>
            )}
          </section>
        </div>
      )}
    </main>
  );
}
