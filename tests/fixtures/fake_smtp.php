<?php
// Tiny one-connection SMTP server for tests. Usage: php fake_smtp.php PORT OUTFILE [require_auth]
[$self, $port, $out] = $argv; $needAuth = ($argv[3] ?? '') === 'auth';
$srv = stream_socket_server("tcp://127.0.0.1:$port", $en, $es); if (!$srv) { fwrite(STDERR, "bind failed\n"); exit(2); }
fwrite(STDOUT, "READY\n"); fflush(STDOUT);
$c = stream_socket_accept($srv, 15); if (!$c) exit(3);
$w = fn(string $s) => fwrite($c, $s . "\r\n");
$log = ['messages' => [], 'auth' => null, 'commands' => []];
$w('220 fake ESMTP'); $from = null; $rcpt = [];
while (($line = fgets($c)) !== false) {
    $line = rtrim($line, "\r\n"); $log['commands'][] = strtok($line . ' ', ' ');
    $cmd = strtoupper(substr($line, 0, 4));
    if ($cmd === 'EHLO') { fwrite($c, "250-fake\r\n250 AUTH LOGIN PLAIN\r\n"); }
    elseif ($cmd === 'AUTH') {
        $w('334 VXNlcm5hbWU6'); $u = base64_decode(rtrim(fgets($c))); $w('334 UGFzc3dvcmQ6'); $p = base64_decode(rtrim(fgets($c)));
        $log['auth'] = [$u, $p]; $w('235 ok');
    }
    elseif ($cmd === 'MAIL') { if ($needAuth && !$log['auth']) { $w('530 auth required'); continue; } $from = $line; $rcpt = []; $w('250 ok'); }
    elseif ($cmd === 'RCPT') { $rcpt[] = $line; $w('250 ok'); }
    elseif ($cmd === 'RSET') { $w('250 ok'); }
    elseif ($cmd === 'DATA') {
        $w('354 go'); $data = '';
        while (($l = fgets($c)) !== false) { if (rtrim($l, "\r\n") === '.') break; $data .= (str_starts_with($l, '..') ? substr($l, 1) : $l); }
        $log['messages'][] = ['from' => $from, 'rcpt' => $rcpt, 'data' => $data]; $w('250 queued');
    }
    elseif ($cmd === 'QUIT') { $w('221 bye'); break; }
    else { $w('502 unknown'); }
}
file_put_contents($out, json_encode($log));
