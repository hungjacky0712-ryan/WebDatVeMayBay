import { useCallback, useEffect, useMemo, useState } from "react";
import { useNavigate } from "react-router-dom";
import "./AdminRevenueStatistics.css";

const API_BASE = (
  import.meta.env.VITE_API_BASE_URL || "http://127.0.0.1:8000"
).replace(/\/+$/, "");

const PAGE_BATCH_SIZE = 4;

const BOOKING_STATUSES = [
  { key: "ChoThanhToan", label: "Chờ thanh toán", color: "#f59e0b" },
  { key: "ChoXacNhan", label: "Chờ xác nhận", color: "#0ea5e9" },
  { key: "DaXacNhan", label: "Đã xác nhận", color: "#2563eb" },
  { key: "HoanThanh", label: "Hoàn thành", color: "#16a34a" },
  { key: "DaHuy", label: "Đã hủy", color: "#94a3b8" },
];

const numberValue = (value) => {
  const parsed = Number(value);
  return Number.isFinite(parsed) ? parsed : 0;
};

const formatMoney = (value) =>
  new Intl.NumberFormat("vi-VN", {
    style: "currency",
    currency: "VND",
    maximumFractionDigits: 0,
  }).format(numberValue(value));

const formatCompactMoney = (value) => {
  const amount = numberValue(value);
  if (amount >= 1_000_000_000) {
    return `${(amount / 1_000_000_000).toLocaleString("vi-VN", {
      maximumFractionDigits: 1,
    })} tỷ`;
  }
  if (amount >= 1_000_000) {
    return `${(amount / 1_000_000).toLocaleString("vi-VN", {
      maximumFractionDigits: 1,
    })} tr`;
  }
  if (amount >= 1_000) {
    return `${(amount / 1_000).toLocaleString("vi-VN", {
      maximumFractionDigits: 0,
    })} k`;
  }
  return amount.toLocaleString("vi-VN");
};

const parseDate = (value) => {
  if (!value) return null;
  const date = new Date(value);
  return Number.isNaN(date.getTime()) ? null : date;
};

const formatDateTime = (value) => {
  const date = parseDate(value);
  return date ? date.toLocaleString("vi-VN") : "—";
};

const isPaidPayment = (payment) =>
  String(payment?.TrangThai || "").trim().toLowerCase() === "dathanhtoan";

const isCancelledBooking = (booking) =>
  String(booking?.TrangThai || "").trim().toLowerCase() === "dahuy";

const getPeriodStart = (period, now) => {
  const date = new Date(now);
  date.setHours(0, 0, 0, 0);

  if (period === "month") {
    date.setDate(1);
    return date;
  }
  if (period === "quarter") {
    date.setMonth(Math.floor(date.getMonth() / 3) * 3, 1);
    return date;
  }
  if (period === "year") {
    date.setMonth(0, 1);
    return date;
  }
  return null;
};

const isInPeriod = (value, period, now) => {
  if (period === "all") return true;
  const date = parseDate(value);
  if (!date) return false;
  const start = getPeriodStart(period, now);
  return date >= start && date <= now;
};

async function readApiPage(path, page, token) {
  const params = new URLSearchParams({ page: String(page) });
  const response = await fetch(`${API_BASE}${path}?${params.toString()}`, {
    method: "GET",
    headers: {
      Accept: "application/json",
      Authorization: `Bearer ${token}`,
    },
  });

  const result = await response.json().catch(() => ({}));

  if (response.status === 401) {
    throw new Error("Phiên đăng nhập Admin đã hết hạn. Vui lòng đăng nhập lại.");
  }
  if (response.status === 403) {
    throw new Error("Tài khoản hiện tại không có quyền xem thống kê.");
  }
  if (!response.ok || result.success === false) {
    throw new Error(
      result.message || `Không thể tải dữ liệu từ ${path} (HTTP ${response.status}).`
    );
  }

  return result;
}

async function readAllPages(path, token) {
  const firstPage = await readApiPage(path, 1, token);
  const records = Array.isArray(firstPage.data) ? [...firstPage.data] : [];
  const lastPage = Math.max(1, Number(firstPage.pagination?.last_page) || 1);

  for (let start = 2; start <= lastPage; start += PAGE_BATCH_SIZE) {
    const pageNumbers = Array.from(
      { length: Math.min(PAGE_BATCH_SIZE, lastPage - start + 1) },
      (_, index) => start + index
    );
    const pages = await Promise.all(
      pageNumbers.map((page) => readApiPage(path, page, token))
    );
    pages.forEach((page) => {
      if (Array.isArray(page.data)) records.push(...page.data);
    });
  }

  return records;
}

function buildRevenueBuckets(period, now) {
  const monthNames = ["T1", "T2", "T3", "T4", "T5", "T6", "T7", "T8", "T9", "T10", "T11", "T12"];

  if (period === "month") {
    const year = now.getFullYear();
    const month = now.getMonth();
    const totalDays = new Date(year, month + 1, 0).getDate();
    return Array.from({ length: totalDays }, (_, index) => {
      const day = index + 1;
      return {
        key: `${year}-${month}-${day}`,
        label: String(day),
        start: new Date(year, month, day),
        end: new Date(year, month, day + 1),
      };
    });
  }

  if (period === "quarter") {
    const year = now.getFullYear();
    const firstMonth = Math.floor(now.getMonth() / 3) * 3;
    return Array.from({ length: 3 }, (_, index) => {
      const month = firstMonth + index;
      return {
        key: `${year}-${month}`,
        label: monthNames[month],
        start: new Date(year, month, 1),
        end: new Date(year, month + 1, 1),
      };
    });
  }

  if (period === "year") {
    const year = now.getFullYear();
    return Array.from({ length: 12 }, (_, month) => ({
      key: `${year}-${month}`,
      label: monthNames[month],
      start: new Date(year, month, 1),
      end: new Date(year, month + 1, 1),
    }));
  }

  return Array.from({ length: 12 }, (_, index) => {
    const start = new Date(now.getFullYear(), now.getMonth() - 11 + index, 1);
    const end = new Date(start.getFullYear(), start.getMonth() + 1, 1);
    return {
      key: `${start.getFullYear()}-${start.getMonth()}`,
      label: monthNames[start.getMonth()],
      start,
      end,
    };
  });
}

function RevenueTrendChart({ buckets, values, loading }) {
  const width = 760;
  const height = 260;
  const plot = { left: 58, top: 20, width: 680, height: 178 };
  const maximum = Math.max(1, ...values);
  const barStep = plot.width / Math.max(1, buckets.length);
  const barWidth = Math.max(5, Math.min(30, barStep * 0.58));
  const gridValues = [0, maximum / 4, maximum / 2, (maximum * 3) / 4, maximum];

  return (
    <div className="revenue-chart-wrap">
      {loading ? (
        <div className="revenue-chart-placeholder">Đang tổng hợp doanh thu...</div>
      ) : values.every((value) => value === 0) ? (
        <div className="revenue-chart-placeholder">Chưa có giao dịch thanh toán thành công trong kỳ này.</div>
      ) : (
        <svg
          className="revenue-trend-svg"
          viewBox={`0 0 ${width} ${height}`}
          role="img"
          aria-label="Biểu đồ doanh thu theo thời gian"
        >
          <defs>
            <linearGradient id="revenueBarGradient" x1="0" y1="0" x2="0" y2="1">
              <stop offset="0%" stopColor="#3987ee" />
              <stop offset="100%" stopColor="#16b7c9" />
            </linearGradient>
          </defs>

          {gridValues.map((value, index) => {
            const y = plot.top + plot.height - (value / maximum) * plot.height;
            return (
              <g key={`grid-${index}`}>
                <line
                  x1={plot.left}
                  x2={plot.left + plot.width}
                  y1={y}
                  y2={y}
                  className="revenue-chart-gridline"
                />
                <text x={plot.left - 9} y={y + 4} textAnchor="end" className="revenue-chart-axis-label">
                  {formatCompactMoney(value)}
                </text>
              </g>
            );
          })}

          {values.map((value, index) => {
            const barHeight = (value / maximum) * plot.height;
            const x = plot.left + index * barStep + (barStep - barWidth) / 2;
            const y = plot.top + plot.height - barHeight;
            const shouldShowLabel =
              buckets.length <= 12 ||
              index === 0 ||
              index === buckets.length - 1 ||
              (index + 1) % 5 === 0;

            return (
              <g key={buckets[index].key}>
                <rect
                  x={x}
                  y={y}
                  width={barWidth}
                  height={Math.max(0, barHeight)}
                  rx="5"
                  fill="url(#revenueBarGradient)"
                >
                  <title>{`${buckets[index].label}: ${formatMoney(value)}`}</title>
                </rect>
                {shouldShowLabel && (
                  <text
                    x={x + barWidth / 2}
                    y={plot.top + plot.height + 22}
                    textAnchor="middle"
                    className="revenue-chart-axis-label"
                  >
                    {buckets[index].label}
                  </text>
                )}
              </g>
            );
          })}
        </svg>
      )}
    </div>
  );
}

function RevenueDonut({ segments, total }) {
  let current = 0;
  const gradientParts = segments.map((segment) => {
    const start = current;
    current += total ? (segment.count / total) * 100 : 0;
    return `${segment.color} ${start}% ${current}%`;
  });
  const background = total ? `conic-gradient(${gradientParts.join(", ")})` : "#e8edf4";

  return (
    <div className="revenue-donut" style={{ background }}>
      <div className="revenue-donut-hole">
        <strong>{total.toLocaleString("vi-VN")}</strong>
        <span>đơn đặt vé</span>
      </div>
    </div>
  );
}

export default function AdminRevenueStatistics() {
  const navigate = useNavigate();
  const [bookings, setBookings] = useState([]);
  const [payments, setPayments] = useState([]);
  const [period, setPeriod] = useState("year");
  const [loading, setLoading] = useState(true);
  const [error, setError] = useState("");
  const [lastUpdated, setLastUpdated] = useState(null);

  const loadStatistics = useCallback(async () => {
    const token = sessionStorage.getItem("admin_token");
    if (!token) {
      navigate("/admin/login", { replace: true });
      return;
    }

    setLoading(true);
    setError("");

    try {
      const [bookingRows, paymentRows] = await Promise.all([
        readAllPages("/api/datve", token),
        readAllPages("/api/admin/payments", token),
      ]);
      setBookings(bookingRows);
      setPayments(paymentRows);
      setLastUpdated(new Date());
    } catch (err) {
      setError(err.message || "Không thể tải dữ liệu thống kê.");
    } finally {
      setLoading(false);
    }
  }, [navigate]);

  useEffect(() => {
    loadStatistics();
  }, [loadStatistics]);

  const now = useMemo(() => new Date(), [lastUpdated, period]);
  const periodBookings = useMemo(
    () => bookings.filter((booking) => isInPeriod(booking.NgayDat, period, now)),
    [bookings, period]
  );
  const activeBookings = useMemo(
    () => periodBookings.filter((booking) => !isCancelledBooking(booking)),
    [periodBookings]
  );
  const periodPaidPayments = useMemo(
    () => payments.filter((payment) => isPaidPayment(payment) && isInPeriod(payment.NgayThanhToan, period, now)),
    [payments, period]
  );

  const metrics = useMemo(() => {
    const orderValue = activeBookings.reduce(
      (total, booking) => total + numberValue(booking.TongTien),
      0
    );
    const received = periodPaidPayments.reduce(
      (total, payment) => total + numberValue(payment.SoTien),
      0
    );
    const outstanding = periodBookings
      .filter((booking) => String(booking.TrangThai || "").toLowerCase() === "chothanhtoan")
      .reduce((total, booking) => total + numberValue(booking.TongTien), 0);
    const paidBookingCount = new Set(
      periodPaidPayments.map((payment) => String(payment.MaDatVe || "")).filter(Boolean)
    ).size;

    return {
      orderCount: periodBookings.length,
      orderValue,
      received,
      outstanding,
      paidBookingCount,
    };
  }, [activeBookings, periodBookings, periodPaidPayments]);

  const trend = useMemo(() => {
    const buckets = buildRevenueBuckets(period, now);
    const values = buckets.map((bucket) =>
      periodPaidPayments.reduce((total, payment) => {
        const date = parseDate(payment.NgayThanhToan);
        return date && date >= bucket.start && date < bucket.end
          ? total + numberValue(payment.SoTien)
          : total;
      }, 0)
    );
    return { buckets, values };
  }, [period, periodPaidPayments]);

  const statusSegments = useMemo(() => {
    const counts = BOOKING_STATUSES.map((status) => ({
      ...status,
      count: periodBookings.filter((booking) => booking.TrangThai === status.key).length,
    })).filter((status) => status.count > 0);
    const knownCount = counts.reduce((total, item) => total + item.count, 0);
    const unknownCount = Math.max(0, periodBookings.length - knownCount);
    if (unknownCount > 0) {
      counts.push({ key: "Khac", label: "Khác", color: "#64748b", count: unknownCount });
    }
    return counts;
  }, [periodBookings]);

  const methodSegments = useMemo(() => {
    const grouped = new Map();
    periodPaidPayments.forEach((payment) => {
      const label = String(payment.PhuongThuc || "Chưa xác định").trim();
      grouped.set(label, (grouped.get(label) || 0) + numberValue(payment.SoTien));
    });
    return [...grouped.entries()]
      .map(([label, amount]) => ({ label, amount }))
      .sort((a, b) => b.amount - a.amount)
      .slice(0, 5);
  }, [periodPaidPayments]);

  const recentPayments = useMemo(
    () => [...periodPaidPayments]
      .sort((a, b) => (parseDate(b.NgayThanhToan)?.getTime() || 0) - (parseDate(a.NgayThanhToan)?.getTime() || 0))
      .slice(0, 8),
    [periodPaidPayments]
  );

  const methodTotal = methodSegments.reduce((total, item) => total + item.amount, 0);
  const periodLabel = {
    month: "Tháng này",
    quarter: "Quý này",
    year: "Năm nay",
    all: "Toàn thời gian",
  }[period];

  const logout = () => {
    sessionStorage.removeItem("admin_token");
    sessionStorage.removeItem("admin_user");
    navigate("/admin/login", { replace: true });
  };

  return (
    <main className="revenue-page">
      <header className="revenue-header">
        <div className="revenue-header-brand">
          <span className="revenue-brand-mark">✈</span>
          <div>
            <strong>DVMB AIR</strong>
            <small>ADMINISTRATION SYSTEM</small>
          </div>
        </div>

        <nav className="revenue-header-nav" aria-label="Điều hướng quản trị">
          <button type="button" onClick={() => navigate("/admin/dashboard")}>Tổng quan</button>
          <button type="button" onClick={() => navigate("/admin/bookings")}>Quản lý đặt vé</button>
          <button type="button" onClick={() => navigate("/admin/payments")}>Thanh toán</button>
        </nav>

        <div className="revenue-header-actions">
          <span>QUẢN TRỊ VIÊN</span>
          <button type="button" onClick={logout}>Đăng xuất</button>
        </div>
      </header>

      <div className="revenue-content">
        <section className="revenue-page-heading">
          <div>
            <div className="revenue-breadcrumb">DVMB AIR <span>/</span> BÁO CÁO</div>
            <h1>Thống kê doanh thu đặt vé</h1>
            <p>Theo dõi giá trị đơn đặt vé, số tiền đã thanh toán và các giao dịch thực tế.</p>
          </div>
          <div className="revenue-heading-controls">
            <label className="revenue-period-select">
              <span>Kỳ thống kê</span>
              <select value={period} onChange={(event) => setPeriod(event.target.value)}>
                <option value="month">Tháng này</option>
                <option value="quarter">Quý này</option>
                <option value="year">Năm nay</option>
                <option value="all">Toàn thời gian</option>
              </select>
            </label>
            <button type="button" className="revenue-refresh" onClick={loadStatistics} disabled={loading}>
              <span aria-hidden="true">↻</span> {loading ? "Đang tải" : "Làm mới"}
            </button>
          </div>
        </section>

        {error && (
          <div className="revenue-error" role="alert">
            <strong>Không tải được dữ liệu thống kê.</strong>
            <span>{error}</span>
            <button type="button" onClick={loadStatistics}>Thử tải lại</button>
          </div>
        )}

        <section className="revenue-kpi-grid" aria-label="Tổng quan doanh thu">
          <article className="revenue-kpi-card revenue-kpi-blue">
            <span>Số lượng đơn hàng</span>
            <strong>{loading ? "—" : metrics.orderCount.toLocaleString("vi-VN")}</strong>
            <small>Đơn được tạo trong {periodLabel.toLowerCase()}</small>
          </article>
          <article className="revenue-kpi-card revenue-kpi-indigo">
            <span>Giá trị đơn hàng</span>
            <strong>{loading ? "—" : formatCompactMoney(metrics.orderValue)}</strong>
            <small>Không tính các đơn đã hủy</small>
          </article>
          <article className="revenue-kpi-card revenue-kpi-cyan">
            <span>Thực thu</span>
            <strong>{loading ? "—" : formatCompactMoney(metrics.received)}</strong>
            <small>{metrics.paidBookingCount.toLocaleString("vi-VN")} đơn có thanh toán thành công</small>
          </article>
          <article className="revenue-kpi-card revenue-kpi-orange">
            <span>Số còn phải thu</span>
            <strong>{loading ? "—" : formatCompactMoney(metrics.outstanding)}</strong>
            <small>Đơn đang ở trạng thái chờ thanh toán</small>
          </article>
        </section>

        <section className="revenue-analytics-grid">
          <article className="revenue-panel revenue-trend-panel">
            <div className="revenue-panel-heading">
              <div>
                <h2>Doanh thu theo thời gian</h2>
                <p>{period === "all" ? "Doanh thu từng tháng trong 12 tháng gần nhất." : "Chỉ tính giao dịch có trạng thái thanh toán thành công."}</p>
              </div>
              <span className="revenue-panel-total">{loading ? "—" : formatMoney(metrics.received)}</span>
            </div>
            <RevenueTrendChart buckets={trend.buckets} values={trend.values} loading={loading} />
            <div className="revenue-chart-legend"><i /> Doanh thu đã thanh toán</div>
          </article>

          <article className="revenue-panel revenue-status-panel">
            <div className="revenue-panel-heading">
              <div>
                <h2>Đơn đặt vé theo trạng thái</h2>
                <p>Phân bổ số đơn trong {periodLabel.toLowerCase()}.</p>
              </div>
            </div>
            <div className="revenue-status-content">
              <RevenueDonut segments={statusSegments} total={periodBookings.length} />
              <div className="revenue-legend-list">
                {statusSegments.length === 0 ? (
                  <span className="revenue-muted">Chưa có đơn đặt vé.</span>
                ) : statusSegments.map((item) => (
                  <div className="revenue-legend-row" key={item.key}>
                    <span><i style={{ background: item.color }} />{item.label}</span>
                    <strong>{item.count.toLocaleString("vi-VN")}</strong>
                  </div>
                ))}
              </div>
            </div>
          </article>

          <article className="revenue-panel revenue-method-panel">
            <div className="revenue-panel-heading">
              <div>
                <h2>Doanh thu theo phương thức</h2>
                <p>Cơ cấu các khoản đã thanh toán.</p>
              </div>
            </div>
            {methodSegments.length === 0 ? (
              <div className="revenue-empty-small">Chưa có giao dịch thành công.</div>
            ) : (
              <div className="revenue-method-list">
                {methodSegments.map((item, index) => {
                  const percentage = methodTotal ? (item.amount / methodTotal) * 100 : 0;
                  return (
                    <div className="revenue-method-item" key={item.label}>
                      <div className="revenue-method-label">
                        <span><i className={`revenue-method-dot dot-${index}`} />{item.label}</span>
                        <strong>{percentage.toLocaleString("vi-VN", { maximumFractionDigits: 1 })}%</strong>
                      </div>
                      <div className="revenue-method-track">
                        <span className={`revenue-method-fill fill-${index}`} style={{ width: `${percentage}%` }} />
                      </div>
                      <small>{formatMoney(item.amount)}</small>
                    </div>
                  );
                })}
              </div>
            )}
          </article>
        </section>

        <section className="revenue-bottom-grid">
          <article className="revenue-panel revenue-transactions-panel">
            <div className="revenue-panel-heading">
              <div>
                <h2>Giao dịch đã thanh toán gần đây</h2>
                <p>Các giao dịch thành công thuộc {periodLabel.toLowerCase()}.</p>
              </div>
              <button type="button" className="revenue-text-button" onClick={() => navigate("/admin/payments")}>
                Xem tất cả
              </button>
            </div>
            <div className="revenue-table-scroll">
              <table className="revenue-table">
                <thead>
                  <tr>
                    <th>Mã giao dịch</th>
                    <th>Mã đặt chỗ</th>
                    <th>Khách hàng</th>
                    <th>Phương thức</th>
                    <th>Số tiền</th>
                    <th>Thời gian</th>
                  </tr>
                </thead>
                <tbody>
                  {!loading && recentPayments.length === 0 && (
                    <tr><td colSpan="6" className="revenue-table-empty">Chưa có giao dịch thanh toán thành công trong kỳ này.</td></tr>
                  )}
                  {recentPayments.map((payment) => (
                    <tr key={payment.MaThanhToan}>
                      <td>
                        <strong>#{payment.MaThanhToan}</strong>
                        <small>{payment.MaGiaoDich || "Không có mã giao dịch"}</small>
                      </td>
                      <td>{payment.MaDatCho || (payment.MaDatVe ? `#${payment.MaDatVe}` : "—")}</td>
                      <td>
                        <strong>{payment.HoTen || payment.EmailLienHe || "—"}</strong>
                        <small>{payment.Email || payment.EmailLienHe || ""}</small>
                      </td>
                      <td>{payment.PhuongThuc || "—"}</td>
                      <td className="revenue-table-money">{formatMoney(payment.SoTien)}</td>
                      <td>{formatDateTime(payment.NgayThanhToan)}</td>
                    </tr>
                  ))}
                  {loading && (
                    <tr><td colSpan="6" className="revenue-table-empty">Đang tải giao dịch...</td></tr>
                  )}
                </tbody>
              </table>
            </div>
          </article>

          <aside className="revenue-panel revenue-summary-panel">
            <div className="revenue-panel-heading">
              <div>
                <h2>Tổng hợp nhanh</h2>
                <p>Chỉ số trong kỳ đang chọn.</p>
              </div>
            </div>
            <div className="revenue-summary-row">
              <span>Đơn có thanh toán</span>
              <strong>{loading ? "—" : metrics.paidBookingCount.toLocaleString("vi-VN")}</strong>
            </div>
            <div className="revenue-summary-row">
              <span>Giao dịch thành công</span>
              <strong>{loading ? "—" : periodPaidPayments.length.toLocaleString("vi-VN")}</strong>
            </div>
            <div className="revenue-summary-row">
              <span>Giá trị trung bình / giao dịch</span>
              <strong>{loading || !periodPaidPayments.length ? "—" : formatMoney(metrics.received / periodPaidPayments.length)}</strong>
            </div>
            <div className="revenue-summary-note">
              Doanh thu lấy từ bảng giao dịch thanh toán với trạng thái <b>DaThanhToan</b>. Giao dịch chưa thanh toán hoặc đã hoàn tiền không được cộng vào thực thu.
            </div>
          </aside>
        </section>

        <footer className="revenue-page-footer">
          <span>Dữ liệu tổng hợp từ hệ thống DVMB AIR, không sử dụng số liệu mẫu.</span>
          <span>{lastUpdated ? `Cập nhật lúc ${lastUpdated.toLocaleTimeString("vi-VN")}` : "Chưa cập nhật"}</span>
        </footer>
      </div>
    </main>
  );
}
