<?php
/**
 * UniPortal – Mail Service
 *
 * Dependency-free e-mail sender (no composer): builds RFC 5322 multipart messages and
 * delivers them via Brevo HTTPS, SMTP (STARTTLS / SSL, AUTH LOGIN) or into a local outbox
 * folder (driver "log") so the feature can be tried without any mail server.
 *
 * Settings come from the project's .env (see .env.example). Sending never throws:
 * callers get ['sent'=>n,'failed'=>n,'errors'=>[...]] and an assignment is never lost
 * because a mail server was down.
 */
require_once __DIR__ . '/../config/env.php';

class MailService {

    /** Settings from .env; $o overrides (used by tests). */
    public static function config(array $o = []): array {
        uni_env();
        $e = static fn(string $k, string $d = ''): string => (getenv($k) !== false && getenv($k) !== '') ? (string)getenv($k) : $d;
        $user = $e('MAIL_USERNAME');
        $cfg = [
            'driver'         => strtolower($e('MAIL_DRIVER', 'log')),
            'host'           => $e('MAIL_HOST', 'smtp.gmail.com'),
            'port'           => (int)$e('MAIL_PORT', '587'),
            'encryption'     => strtolower($e('MAIL_ENCRYPTION', 'tls')),
            'username'       => $user,
            'password'       => $e('MAIL_PASSWORD'),
            'from_address'   => $e('MAIL_FROM_ADDRESS', filter_var($user, FILTER_VALIDATE_EMAIL) ? $user : 'no-reply@uniportal.local'),
            'from_name'      => $e('MAIL_FROM_NAME', 'UniPortal'),
            'test_recipient' => $e('MAIL_TEST_RECIPIENT'),
            'verify_tls'     => $e('MAIL_VERIFY_TLS', '1') !== '0',
            'app_url'        => rtrim($e('MAIL_APP_URL', getenv('RENDER_EXTERNAL_URL') ?:''), '/'),
            'outbox'         => dirname(__DIR__, 3) . '/storage/mail_outbox',
            'timeout'        => 10,
        ];
        return $o + $cfg;
    }

    /** Send with the .env settings. */
    public static function send(array $jobs): array {
        return self::sendMany(self::config(), $jobs);
    }

    /**
     * @param array $jobs list of ['to','name','subject','html','text']
     * @return array{sent:int,failed:int,errors:string[]}
     */
    public static function sendMany(array $cfg, array $jobs): array {
        $res = ['sent' => 0, 'failed' => 0, 'errors' => []];
        $valid = [];
        foreach ($jobs as $job) {
            $to = $cfg['test_recipient'] !== '' ? $cfg['test_recipient'] : trim((string)($job['to'] ?? ''));
            if (!filter_var($to, FILTER_VALIDATE_EMAIL)) {
                $res['failed']++; $res['errors'][] = 'Email không hợp lệ';
                continue;
            }
            $valid[] = ['job' => ['to' => $to] + $job, 'to' => $to];
        }
        if (!$valid) return $res;

        try {
            if (($cfg['driver'] ?? 'log') === 'brevo') self::deliverBrevo($cfg, $valid, $res);
            elseif (($cfg['driver'] ?? 'log') === 'smtp') self::deliverSmtp($cfg, $valid, $res);
            else self::deliverLog($cfg, $valid, $res);
        } catch (Throwable $e) {
            $res['failed'] += max(0, count($jobs) - $res['sent'] - $res['failed']); // everything not yet delivered
            $res['errors'][] = $e->getMessage();
            error_log('MailService: ' . $e->getMessage());
        }
        return $res;
    }

    // ── Message building ─────────────────────────────────────

    public static function buildMessage(array $cfg, array $job): string {
        $clean = static fn(string $s): string => trim(preg_replace('/[\r\n]+/', ' ', $s));
        $enc   = static fn(string $s): string => preg_match('/[^\x20-\x7E]/', $s)
            ? mb_encode_mimeheader($s, 'UTF-8', 'B', "\r\n", 0) : $s;
        $to    = $cfg['test_recipient'] !== '' ? $cfg['test_recipient'] : $clean((string)$job['to']);
        $name  = $clean((string)($job['name'] ?? ''));
        $from  = $clean($cfg['from_address']);
        $domain = substr(strrchr($from, '@') ?: '@uniportal.local', 1);
        $b     = '=_uni_' . bin2hex(random_bytes(8));
        $qp    = static fn(string $s): string => quoted_printable_encode(str_replace("\n", "\r\n", str_replace(["\r\n", "\r"], "\n", $s)));

        $h = [
            'Date: ' . date('r'),
            'From: ' . ($cfg['from_name'] !== '' ? $enc($clean($cfg['from_name'])) . ' ' : '') . '<' . $from . '>',
            'To: ' . ($name !== '' ? $enc($name) . ' ' : '') . '<' . $to . '>',
            'Subject: ' . $enc($clean((string)$job['subject'])),
            'Message-ID: <' . bin2hex(random_bytes(10)) . '@' . $domain . '>',
            'MIME-Version: 1.0',
            'Auto-Submitted: auto-generated',
            'Content-Type: multipart/alternative; boundary="' . $b . '"',
        ];
        $body = '--' . $b . "\r\nContent-Type: text/plain; charset=UTF-8\r\nContent-Transfer-Encoding: quoted-printable\r\n\r\n"
              . $qp((string)$job['text']) . "\r\n"
              . '--' . $b . "\r\nContent-Type: text/html; charset=UTF-8\r\nContent-Transfer-Encoding: quoted-printable\r\n\r\n"
              . $qp((string)$job['html']) . "\r\n"
              . '--' . $b . "--\r\n";
        return implode("\r\n", $h) . "\r\n\r\n" . $body;
    }

    // ── Drivers ──────────────────────────────────────────────

    private static function deliverLog(array $cfg, array $valid, array &$res): void {
        $dir = $cfg['outbox'];
        if (!is_dir($dir) && !@mkdir($dir, 0777, true) && !is_dir($dir)) throw new RuntimeException('Không tạo được thư mục ' . $dir);
        foreach ($valid as $i => $v) {
            $file = sprintf('%s/%s-%02d-%s.eml', $dir, date('Ymd-His'), $i + 1, preg_replace('/[^a-z0-9._-]+/i', '_', $v['to']));
            if (@file_put_contents($file, self::buildMessage($cfg, $v['job'])) === false) {
                $res['failed']++; $res['errors'][] = 'Không ghi được ' . $file;
            } else $res['sent']++;
        }
    }

    /** Send separate personalized messages in one HTTPS request per batch. */
    private static function deliverBrevo(array $cfg, array $valid, array &$res): void {
        $key = trim((string)getenv('BREVO_API_KEY'));
        if ($key === '' || preg_match('/[\r\n]/', $key)
            || !filter_var($cfg['from_address'], FILTER_VALIDATE_EMAIL)
            || str_ends_with($cfg['from_address'], '.local')) {
            throw new RuntimeException('Check BREVO_API_KEY and MAIL_FROM_ADDRESS');
        }
        foreach (array_chunk($valid, 100) as $batch) {
            $versions = [];
            foreach ($batch as $item) {
                $job = $item['job'];
                $versions[] = [
                    'to' => [['email' => $item['to']]],
                    'subject' => $job['subject'],
                    'htmlContent' => $job['html'],
                    'textContent' => $job['text'],
                ];
            }
            $payload = [
                'sender' => ['name' => $cfg['from_name'], 'email' => $cfg['from_address']],
                'subject' => 'UniPortal',
                'htmlContent' => '<p>UniPortal</p>',
                'textContent' => 'UniPortal',
                'messageVersions' => $versions,
            ];
            $ctx = stream_context_create(['http' => [
                'method' => 'POST', 'timeout' => $cfg['timeout'],
                'follow_location' => 0, 'ignore_errors' => true,
                'header' => ['Content-Type: application/json', 'Accept: application/json', 'api-key: ' . $key],
                'content' => json_encode($payload, JSON_THROW_ON_ERROR | JSON_INVALID_UTF8_SUBSTITUTE),
            ]]);
            $http_response_header = [];
            $body = @file_get_contents('https://api.brevo.com/v3/smtp/email', false, $ctx);
            $status = (int)(explode(' ', $http_response_header[0] ?? '')[1] ?? 0);
            $reply = json_decode((string)$body, true);
            if ($status !== 201 || empty($reply['messageIds']) && empty($reply['messageId'])) {
                throw new RuntimeException('Brevo HTTP ' . $status . ' (check sender, key and quota)');
            }
            $res['sent'] += count($batch);
        }
    }

    private static function deliverSmtp(array $cfg, array $valid, array &$res): void {
        $secure = $cfg['encryption'] === 'ssl';
        $ctx = stream_context_create(['ssl' => [
            'verify_peer' => $cfg['verify_tls'], 'verify_peer_name' => $cfg['verify_tls'], 'allow_self_signed' => !$cfg['verify_tls'],
        ]]);
        $fp = @stream_socket_client(($secure ? 'ssl://' : 'tcp://') . $cfg['host'] . ':' . $cfg['port'], $en, $es, $cfg['timeout'], STREAM_CLIENT_CONNECT, $ctx);
        if (!$fp) throw new RuntimeException("Không kết nối được máy chủ mail {$cfg['host']}:{$cfg['port']} ($es)");
        stream_set_timeout($fp, $cfg['timeout']);
        try {
            self::expect($fp, [220]);
            self::cmd($fp, 'EHLO uniportal.local', [250]);
            if ($cfg['encryption'] === 'tls') {
                self::cmd($fp, 'STARTTLS', [220]);
                if (!@stream_socket_enable_crypto($fp, true, STREAM_CRYPTO_METHOD_TLS_CLIENT)) throw new RuntimeException('Bắt tay TLS thất bại (thử MAIL_VERIFY_TLS=0 nếu là lỗi chứng chỉ trên XAMPP)');
                self::cmd($fp, 'EHLO uniportal.local', [250]);
            }
            if ($cfg['username'] !== '') {
                self::cmd($fp, 'AUTH LOGIN', [334]);
                self::cmd($fp, base64_encode($cfg['username']), [334]);
                self::cmd($fp, base64_encode($cfg['password']), [235]);
            }
            $from = trim(preg_replace('/[\r\n]+/', '', $cfg['from_address']));
            foreach ($valid as $v) {
                try {
                    self::cmd($fp, "MAIL FROM:<$from>", [250]);
                    self::cmd($fp, 'RCPT TO:<' . $v['to'] . '>', [250, 251]);
                    self::cmd($fp, 'DATA', [354]);
                    $data = preg_replace('/\r\n|\r|\n/', "\r\n", self::buildMessage($cfg, $v['job']));
                    $data = preg_replace('/^\./m', '..', $data);
                    fwrite($fp, $data . "\r\n.\r\n");
                    self::expect($fp, [250]);
                    $res['sent']++;
                } catch (RuntimeException $e) {
                    $res['failed']++; $res['errors'][] = $v['to'] . ': ' . $e->getMessage();
                    @fwrite($fp, "RSET\r\n"); @fgets($fp, 512);
                }
            }
            @fwrite($fp, "QUIT\r\n");
        } finally {
            @fclose($fp);
        }
    }

    private static function cmd($fp, string $line, array $ok): string {
        fwrite($fp, $line . "\r\n");
        return self::expect($fp, $ok);
    }

    private static function expect($fp, array $ok): string {
        $reply = '';
        while (($l = fgets($fp, 1024)) !== false) {
            $reply .= $l;
            if (strlen($l) < 4 || $l[3] !== '-') break;
        }
        if ($reply === '') throw new RuntimeException('Máy chủ mail không phản hồi');
        $code = (int)substr($reply, 0, 3);
        if (!in_array($code, $ok, true)) throw new RuntimeException(trim(preg_replace('/\s+/', ' ', $reply)));
        return $reply;
    }

    // ── Templates ────────────────────────────────────────────

    /** Email for a newly published assignment. $d: student_name,title,course_name,course_code,lecturer_name,due_date,link,description? */
    public static function assignmentEmail(array $d): array {
        $h   = static fn($s): string => htmlspecialchars((string)$s, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
        $due = date('d/m/Y H:i', strtotime((string)$d['due_date']));
        $desc = trim((string)($d['description'] ?? ''));
        $desc = $desc !== '' ? mb_strimwidth($desc, 0, 400, '…') : '';
        $subject = '[UniPortal] Bài tập mới môn ' . $d['course_name'] . ': ' . mb_strimwidth((string)$d['title'], 0, 120, '…');

        $text = 'Xin chào ' . $d['student_name'] . ",\n\nGiảng viên " . $d['lecturer_name'] . ' vừa giao bài tập mới trong học phần '
              . $d['course_name'] . ' (' . $d['course_code'] . ").\n\nBài tập: " . $d['title'] . "\nHạn nộp: " . $due . "\n"
              . ($desc !== '' ? "Mô tả: " . $desc . "\n" : '') . "\nXem và nộp bài tại: " . $d['link'] . "\n\n— UniPortal (thư tự động, vui lòng không trả lời)\n";

        $html = '<div style="font-family:Arial,Helvetica,sans-serif;max-width:560px;margin:auto;color:#1f2937">'
              . '<h2 style="color:#1d4ed8;margin:0 0 12px">Bài tập mới</h2>'
              . '<p>Xin chào <b>' . $h($d['student_name']) . '</b>,</p>'
              . '<p>Giảng viên <b>' . $h($d['lecturer_name']) . '</b> vừa giao bài tập mới trong học phần <b>' . $h($d['course_name']) . '</b> (' . $h($d['course_code']) . ').</p>'
              . '<table style="border-collapse:collapse;width:100%;margin:12px 0">'
              . '<tr><td style="padding:8px;background:#f1f5f9;width:110px">Bài tập</td><td style="padding:8px;border:1px solid #e2e8f0"><b>' . $h($d['title']) . '</b></td></tr>'
              . '<tr><td style="padding:8px;background:#f1f5f9">Hạn nộp</td><td style="padding:8px;border:1px solid #e2e8f0;color:#b91c1c"><b>' . $h($due) . '</b></td></tr>'
              . ($desc !== '' ? '<tr><td style="padding:8px;background:#f1f5f9">Mô tả</td><td style="padding:8px;border:1px solid #e2e8f0">' . nl2br($h($desc)) . '</td></tr>' : '')
              . '</table>'
              . '<p><a href="' . $h($d['link']) . '" style="display:inline-block;background:#1d4ed8;color:#fff;padding:10px 18px;border-radius:6px;text-decoration:none">Xem bài tập và nộp bài</a></p>'
              . '<p style="color:#6b7280;font-size:12px;margin-top:24px">Thư tự động từ UniPortal, vui lòng không trả lời.</p></div>';

        return ['subject' => $subject, 'html' => $html, 'text' => $text];
    }
}
