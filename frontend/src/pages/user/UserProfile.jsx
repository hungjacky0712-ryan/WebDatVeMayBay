import { useEffect, useState } from "react";
import { useLocation, useNavigate } from "react-router-dom";
import "./UserProfile.css";

const API_BASE = (
  import.meta.env.VITE_API_BASE_URL || "http://127.0.0.1:8000"
).replace(/\/$/, "");

export default function UserProfile() {
  const navigate = useNavigate();
  const location = useLocation();
  const [profile, setProfile] = useState({
    HoTen: "",
    Email: "",
    SoDienThoai: "",
  });

  const [loading, setLoading] = useState(true);
  const [saving, setSaving] = useState(false);
  const [message, setMessage] = useState("");
  const [error, setError] = useState("");

  const token = sessionStorage.getItem("customer_token");

  useEffect(() => {
    const loadProfile = async () => {
      try {
        const response = await fetch(`${API_BASE}/api/user/profile`, {
          headers: {
            Accept: "application/json",
            Authorization: `Bearer ${token}`,
          },
        });

        const result = await response.json();

        if (!response.ok || !result.success) {
          const requestError = new Error(result.message || "Không thể tải hồ sơ.");
          requestError.status = response.status;
          throw requestError;
        }

        setProfile({
          HoTen: result.data.HoTen || "",
          Email: result.data.Email || "",
          SoDienThoai: result.data.SoDienThoai || "",
        });

        sessionStorage.setItem(
          "customer_user",
          JSON.stringify(result.data)
        );
      } catch (err) {
        if (err.status === 401 || String(err.message || "").trim().toLowerCase() === "unauthenticated.") {
          sessionStorage.removeItem("customer_token");
          sessionStorage.removeItem("customer_user");
          navigate("/login", { replace: true, state: { from: `${location.pathname}${location.search}` } });
          return;
        }
        setError(err.message);
      } finally {
        setLoading(false);
      }
    };

    if (token) {
      loadProfile();
    } else {
      navigate("/login", {
        replace: true,
        state: { from: `${location.pathname}${location.search}` },
      });
      setLoading(false);
    }
  }, [token, navigate, location.pathname, location.search]);

  const handleChange = (event) => {
    const { name, value } = event.target;

    setProfile((current) => ({
      ...current,
      [name]: value,
    }));
  };

  const handleSubmit = async (event) => {
    event.preventDefault();
    setMessage("");
    setError("");

    if (!profile.HoTen.trim() || !profile.Email.trim()) {
      setError("Vui lòng nhập họ tên và email.");
      return;
    }

    setSaving(true);

    try {
      const response = await fetch(`${API_BASE}/api/user/profile`, {
        method: "PUT",
        headers: {
          Accept: "application/json",
          "Content-Type": "application/json",
          Authorization: `Bearer ${token}`,
        },
        body: JSON.stringify({
          HoTen: profile.HoTen.trim(),
          Email: profile.Email.trim(),
          SoDienThoai: profile.SoDienThoai.trim() || null,
        }),
      });

      const result = await response.json();

      if (!response.ok || !result.success) {
        if (response.status === 401 || String(result.message || "").trim().toLowerCase() === "unauthenticated.") {
          sessionStorage.removeItem("customer_token");
          sessionStorage.removeItem("customer_user");
          navigate("/login", { replace: true, state: { from: `${location.pathname}${location.search}` } });
          return;
        }
        const validationMessage = result.errors
          ? Object.values(result.errors).flat().join(" ")
          : result.message;

        throw new Error(
          validationMessage || "Cập nhật thông tin thất bại."
        );
      }

      setProfile({
        HoTen: result.data.HoTen || "",
        Email: result.data.Email || "",
        SoDienThoai: result.data.SoDienThoai || "",
      });

      sessionStorage.setItem(
        "customer_user",
        JSON.stringify(result.data)
      );

      setMessage(result.message);
    } catch (err) {
      setError(err.message);
    } finally {
      setSaving(false);
    }
  };

  if (loading) {
    return <div className="profile-loading">Đang tải thông tin...</div>;
  }

  return (
    <div className="user-profile-page">
      <div className="profile-heading">
        <div>
          <span className="profile-eyebrow">TÀI KHOẢN DVMB AIR</span>
          <h1>Thông tin cá nhân</h1>
          <p>Quản lý thông tin liên hệ và hồ sơ tài khoản của bạn.</p>
        </div>

        <div className="profile-heading-icon">♙</div>
      </div>

      <div className="profile-card">
        <div className="profile-card-heading">
          <div className="profile-avatar">
            {profile.HoTen.charAt(0).toUpperCase() || "U"}
          </div>

          <div>
            <h2>{profile.HoTen || "Khách hàng"}</h2>
            <p>Thành viên DVMB AIR</p>
          </div>
        </div>

        {message && (
          <div className="profile-alert success">{message}</div>
        )}

        {error && (
          <div className="profile-alert error">{error}</div>
        )}

        <form onSubmit={handleSubmit}>
          <div className="profile-form-title">
            <h3>Thông tin tài khoản</h3>
            <span>Các trường có dấu * là bắt buộc</span>
          </div>

          <div className="profile-form-grid">
            <div className="profile-field">
              <label>Mã khách hàng</label>
              <input
                value={JSON.parse(
                  sessionStorage.getItem("customer_user") || "{}"
                ).MaNguoiDung || ""}
                disabled
              />
            </div>

            <div className="profile-field">
              <label>Họ và tên *</label>
              <input
                name="HoTen"
                value={profile.HoTen}
                onChange={handleChange}
                maxLength={100}
                required
                placeholder="Nhập họ và tên"
              />
            </div>

            <div className="profile-field">
              <label>Email *</label>
              <input
                type="email"
                name="Email"
                value={profile.Email}
                onChange={handleChange}
                maxLength={100}
                required
                placeholder="example@email.com"
              />
            </div>

            <div className="profile-field">
              <label>Số điện thoại</label>
              <input
                type="tel"
                name="SoDienThoai"
                value={profile.SoDienThoai}
                onChange={handleChange}
                maxLength={15}
                placeholder="Nhập số điện thoại"
              />
            </div>
          </div>

          <div className="profile-actions">
            <button type="submit" disabled={saving}>
              {saving ? "Đang lưu..." : "Lưu thay đổi"}
            </button>
          </div>
        </form>
      </div>

      <div className="profile-security-note">
        <span>ⓘ</span>
        <p>
          Mã khách hàng và vai trò tài khoản được hệ thống quản lý.
          Bạn không thể tự thay đổi các thông tin này.
        </p>
      </div>
    </div>
  );
}