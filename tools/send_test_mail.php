<?php
/**
 * Gửi thử một email bằng đúng cấu hình trong .env và in kết quả / lỗi.
 * Chạy:  /Applications/XAMPP/xamppfiles/bin/php tools/send_test_mail.php [email_nhan]
 */
if (PHP_SAPI !== 'cli') { http_response_code(404); exit; }
require_once __DIR__ . '/../src/src/services/MailService.php';

$cfg = MailService::config();
$to  = $argv[1] ?? ($cfg['test_recipient'] !== '' ? $cfg['test_recipient'] : $cfg['username']);
$envFile = dirname(__DIR__) . '/.env';

echo "File .env       : " . (is_file($envFile) ? 'có' : 'KHÔNG TÌM THẤY (' . $envFile . ')') . "\n";
echo "MAIL_DRIVER     : {$cfg['driver']}" . ($cfg['driver'] !== 'smtp' ? "   <-- phải là smtp thì mới gửi thật\n" : "\n");
echo "Máy chủ         : {$cfg['host']}:{$cfg['port']} ({$cfg['encryption']})\n";
echo "Tài khoản       : " . ($cfg['username'] !== '' ? $cfg['username'] : '(trống)') . "\n";
echo "Mật khẩu        : " . ($cfg['password'] !== '' ? strlen($cfg['password']) . ' ký tự' . (strlen($cfg['password']) !== 16 ? "   <-- mật khẩu ứng dụng Gmail phải đủ 16 ký tự (bỏ dấu cách)\n" : "\n") : "(trống)\n");
echo "Người gửi       : {$cfg['from_address']}\n";
echo "Gửi tới         : " . ($to !== '' ? $to : '(chưa có)') . ($cfg['test_recipient'] !== '' ? "   (MAIL_TEST_RECIPIENT đang chuyển hướng mọi thư)\n" : "\n");
echo str_repeat('-', 50) . "\n";
if ($to === '') { echo "Hãy chạy: php tools/send_test_mail.php ten@gmail.com\n"; exit(1); }

$m = MailService::assignmentEmail([
    'student_name' => 'Nguyễn Hoài An', 'title' => 'Thư thử từ UniPortal', 'course_name' => 'Thử nghiệm', 'course_code' => 'TEST0001',
    'lecturer_name' => 'Hệ thống', 'due_date' => date('Y-m-d H:i:s', strtotime('+7 days')), 'link' => $cfg['app_url'] . '/index.php',
    'description' => 'Nếu bạn đọc được thư này thì cấu hình gửi mail đã đúng.',
]);
$res = MailService::sendMany($cfg, [['to' => $to, 'name' => 'Nguyễn Hoài An'] + $m]);

if ($res['sent'] === 1) {
    echo $cfg['driver'] === 'smtp'
        ? "ĐÃ GỬI. Kiểm tra hộp thư {$to} (cả mục Spam/Thư rác).\n"
        : "Chế độ log: thư được lưu tại {$cfg['outbox']} (chưa gửi đi thật).\n";
    exit(0);
}
echo "KHÔNG GỬI ĐƯỢC:\n  " . implode("\n  ", $res['errors']) . "\n";
if (stripos(implode(' ', $res['errors']), '534') !== false || stripos(implode(' ', $res['errors']), '535') !== false) echo "Gợi ý: sai mật khẩu ứng dụng, hoặc đang dùng mật khẩu Gmail thường.\n";
if (stripos(implode(' ', $res['errors']), 'TLS') !== false) echo "Gợi ý: thêm MAIL_VERIFY_TLS=0 vào .env rồi thử lại.\n";
exit(1);
