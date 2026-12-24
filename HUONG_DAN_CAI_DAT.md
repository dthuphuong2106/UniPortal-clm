# UniPortal – Hướng dẫn cài cho thành viên nhóm (macOS + XAMPP)

## 1. Cần có
- XAMPP (PHP 8.x + MariaDB/MySQL). Bật **Apache** và **MySQL** trong XAMPP.

## 2. Đặt mã nguồn
Giải nén để thư mục tên đúng là **UniPortal** nằm trong `htdocs`:
```
/Applications/XAMPP/xamppfiles/htdocs/UniPortal
```
(Tên thư mục phải đúng như vậy vì web dùng đường dẫn `/UniPortal/public/`.)

Cho phép web ghi file tải lên (bài nộp, tài liệu):
```
chmod -R 777 /Applications/XAMPP/xamppfiles/htdocs/UniPortal/storage
```

## 3. Nạp database (làm bằng Terminal, KHÔNG kéo thả vào Finder)
File `UniPortal-database-team.sql` gửi kèm. Lệnh này tự tạo database `uniportal`
(nếu đã có thì dữ liệu cũ bị xóa và thay bằng dữ liệu của nhóm):
```
cd ~/Downloads
/Applications/XAMPP/xamppfiles/bin/mysql -u root < UniPortal-database-team.sql
```
Cấu hình kết nối mặc định (`src/src/config/database.php`) là `root`, không mật khẩu – đúng với XAMPP mới cài.
Nếu MySQL của bạn có mật khẩu thì sửa trong file đó.

## 4. Mở web
http://localhost/UniPortal/public/

| Vai trò | Tên đăng nhập | Mật khẩu |
|---|---|---|
| Sinh viên (Nguyễn Hoài An) | `23070591` | `password` |
| Sinh viên khác | mã sinh viên bất kỳ trong bảng Student | `password` |
| Giảng viên (dạy lớp của An) | `lecturer_mis` | `password` |
| Giảng viên khác | `gv.mis03`, `gv.mis05`, `gv.mis06`, `gv.mis10`, `gv.mba01`… | `password` |
| Phòng Đào tạo (admin) | `academic_admin` | `password` |

Đây là dữ liệu mẫu, chỉ Nguyễn Hoài An là sinh viên có thật; các sinh viên khác là dữ liệu tự tạo.

## 5. Email thông báo giao bài (không bắt buộc)
Mặc định **không gửi thư thật**: thư được lưu vào `storage/mail_outbox/*.eml` (bấm đúp để mở bằng Mail).
Muốn gửi thật: sao chép `.env.example` thành `.env`, rồi điền các dòng `MAIL_...` bằng tài khoản
SMTP **của riêng bạn**. File `.env` chứa mật khẩu nên **không được gửi/commit cho người khác**.
Kiểm tra cấu hình: `/Applications/XAMPP/xamppfiles/bin/php tools/send_test_mail.php email_cua_ban@gmail.com`

## 6. Chạy bộ kiểm thử (tùy chọn)
```
cd /Applications/XAMPP/xamppfiles/htdocs/UniPortal
/Applications/XAMPP/xamppfiles/bin/php tests/run.php
```
Kết quả đúng: `54 tests, 0 failed`.

## 7. Lỗi thường gặp
- **Trang trắng / "Database connection failed"**: MySQL chưa bật, hoặc chưa nạp database ở bước 3.
- **404 khi mở trang**: thư mục không tên `UniPortal` hoặc không nằm trong `htdocs`.
- **"Không thể lưu tệp tải lên"**: chưa chạy `chmod -R 777 storage` ở bước 2.
- **Nạp database báo lỗi**: gửi nguyên dòng lỗi cho người phụ trách.
