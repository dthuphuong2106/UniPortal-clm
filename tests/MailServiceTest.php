<?php
require_once __DIR__ . '/../src/src/services/MailService.php';

function mail_cfg(array $o = []): array {
    return $o + ['driver' => 'log', 'host' => '127.0.0.1', 'port' => 2525, 'encryption' => 'none', 'username' => '', 'password' => '',
        'from_address' => 'no-reply@uniportal.test', 'from_name' => 'UniPortal', 'test_recipient' => '', 'verify_tls' => true,
        'outbox' => sys_get_temp_dir() . '/uni_outbox_' . getmypid(), 'timeout' => 5];
}
function mail_job(string $to = 'an@student.test', string $subject = 'Bài tập mới: Báo cáo tuần 3'): array {
    return ['to' => $to, 'name' => 'Nguyễn Hoài An', 'subject' => $subject, 'html' => '<p>Xin chào An — hạn nộp 25/12.</p>', 'text' => "Xin chào An\n.Dòng bắt đầu bằng dấu chấm"];
}
function mail_decode_subject(string $raw): string {
    preg_match('/^Subject: (.+?)\r\n(?!\s)/ms', $raw, $m);
    return mb_decode_mimeheader(preg_replace("/\\r\\n\\s+/", " ", $m[1]));
}
function mail_run_smtp(array $cfg, array $jobs, bool $needAuth = false): array {
    $s = stream_socket_server('tcp://127.0.0.1:0', $en, $es); $port = (int)explode(':', stream_socket_get_name($s, false))[1]; fclose($s);
    $out = tempnam(sys_get_temp_dir(), 'smtp'); @unlink($out);
    $p = proc_open([PHP_BINARY, __DIR__ . '/fixtures/fake_smtp.php', (string)$port, $out] + ($needAuth ? [3 => 'auth'] : []), [1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes);
    fgets($pipes[1]);
    $res = MailService::sendMany(['port' => $port, 'driver' => 'smtp'] + $cfg, $jobs);
    for ($i = 0; $i < 50 && !is_file($out); $i++) usleep(100000);
    proc_close($p);
    return [$res, is_file($out) ? json_decode(file_get_contents($out), true) : null];
}

t('mail_build_message_headers_and_utf8_subject', function () {
    $raw = MailService::buildMessage(mail_cfg(['from_name' => 'Cổng thông tin UniPortal']), mail_job());
    eq(true, str_contains($raw, "To: =?UTF-8?B?"), 'tên người nhận được mã hóa');
    eq(true, str_contains($raw, '<an@student.test>'));
    eq(true, str_contains($raw, 'From: =?UTF-8?B?'));
    eq(true, str_contains($raw, '<no-reply@uniportal.test>'));
    eq('Bài tập mới: Báo cáo tuần 3', mail_decode_subject($raw));
    eq(true, str_contains($raw, 'multipart/alternative'));
    eq(true, str_contains($raw, 'Content-Type: text/plain; charset=UTF-8'));
    eq(true, str_contains($raw, 'Content-Type: text/html; charset=UTF-8'));
    eq(true, (bool)preg_match('/^Message-ID: <[^>]+@uniportal\.test>/m', $raw));
});

t('mail_build_message_blocks_header_injection', function () {
    $raw = MailService::buildMessage(mail_cfg(), mail_job('an@student.test', "Xin chào\r\nBcc: evil@x.test"));
    eq(false, (bool)preg_match('/^Bcc:/mi', $raw));
    eq(true, str_contains(mail_decode_subject($raw), 'Xin chào'));
});

t('mail_log_driver_writes_eml_files', function () {
    $cfg = mail_cfg();
    $r = MailService::sendMany($cfg, [mail_job('a@x.test'), mail_job('b@x.test')]);
    eq(2, $r['sent']); eq(0, $r['failed']);
    $files = glob($cfg['outbox'] . '/*.eml'); eq(2, count($files));
    eq(true, str_contains(file_get_contents($files[0]) . file_get_contents($files[1]), 'b@x.test'));
    array_map('unlink', $files); @rmdir($cfg['outbox']);
});

t('mail_invalid_recipient_is_skipped_not_fatal', function () {
    $cfg = mail_cfg(); $r = MailService::sendMany($cfg, [mail_job('khong-phai-email'), mail_job('', 'x'), mail_job('ok@x.test')]);
    eq(1, $r['sent']); eq(2, $r['failed']);
    array_map('unlink', glob($cfg['outbox'] . '/*.eml')); @rmdir($cfg['outbox']);
});

t('mail_test_recipient_redirects_everything', function () {
    $cfg = mail_cfg(['test_recipient' => 'dev@me.test']);
    MailService::sendMany($cfg, [mail_job('student1@x.test')]);
    $f = glob($cfg['outbox'] . '/*.eml'); $raw = file_get_contents($f[0]);
    eq(true, str_contains($raw, '<dev@me.test>')); eq(false, str_contains($raw, 'student1@x.test'));
    array_map('unlink', $f); @rmdir($cfg['outbox']);
});

t('mail_smtp_sends_all_messages_over_one_connection_with_auth', function () {
    [$res, $log] = mail_run_smtp(mail_cfg(['username' => 'user@x', 'password' => 's3cret']), [mail_job('a@x.test'), mail_job('b@x.test')], true);
    eq(2, $res['sent'], json_encode($res)); eq(0, $res['failed']);
    eq(['user@x', 's3cret'], $log['auth']);
    eq(2, count($log['messages']));
    eq('<b@x.test>', preg_replace('/.*(<[^>]+>).*/', '$1', $log['messages'][1]['rcpt'][0]));
    eq(1, count(array_keys($log['commands'], 'EHLO')), 'một lần EHLO = một kết nối');
});

t('mail_smtp_dot_stuffing_keeps_body_intact', function () {
    $job = mail_job('a@x.test'); $job['text'] = "dòng đầu\n.\ndòng sau dấu chấm đơn";
    [$res, $log] = mail_run_smtp(mail_cfg(), [$job]);
    eq(1, $res['sent'], json_encode($res));
    eq(true, str_contains(quoted_printable_decode($log['messages'][0]['data']), 'dòng sau dấu chấm đơn'), 'dấu chấm đơn không được cắt cụt thư');
});

t('mail_smtp_unreachable_host_fails_without_throwing', function () {
    $s = stream_socket_server('tcp://127.0.0.1:0'); $port = (int)explode(':', stream_socket_get_name($s, false))[1]; fclose($s);
    $r = MailService::sendMany(mail_cfg(['driver' => 'smtp', 'port' => $port, 'timeout' => 2]), [mail_job('a@x.test'), mail_job('b@x.test')]);
    eq(0, $r['sent']); eq(2, $r['failed']); eq(true, count($r['errors']) >= 1);
});

t('mail_assignment_email_content', function () {
    $m = MailService::assignmentEmail(['student_name' => 'Nguyễn Hoài An', 'title' => 'Báo cáo <tuần 3>', 'course_name' => 'An ninh mạng', 'course_code' => 'INS3045',
        'lecturer_name' => 'Hoàng Đức Anh', 'due_date' => '2026-12-25 23:59:00', 'link' => 'http://localhost/UniPortal/public/assets/student/assignment_detail.php?id=7', 'description' => 'Làm bài <b>1</b> & 2']);
    eq('[UniPortal] Bài tập mới môn An ninh mạng: Báo cáo <tuần 3>', $m['subject']);
    eq(true, str_contains($m['html'], 'Báo cáo &lt;tuần 3&gt;'), 'HTML phải escape tiêu đề');
    eq(true, str_contains($m['html'], 'Làm bài &lt;b&gt;1&lt;/b&gt; &amp; 2'));
    eq(true, str_contains($m['html'], '25/12/2026 23:59'));
    eq(true, str_contains($m['text'], 'assignment_detail.php?id=7'));
    eq(true, str_contains($m['text'], 'Hoàng Đức Anh'));
});
