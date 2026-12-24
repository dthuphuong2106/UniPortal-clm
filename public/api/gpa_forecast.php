<?php
/**
 * UniPortal – GPA forecast API (student)
 *
 * POST: _csrf, mode (evaluate|suggest), target (0–4), sem_target (optional 0–4, goal for the
 *       courses being studied now), scope (current|two_semesters|graduation),
 *       skip[] (course codes left out), picks[code]=letter (evaluate mode)
 * Returns JSON {ok:true,result:{...}} or {ok:false,error:"..."}.
 *
 * Identity comes only from the session. Nothing is written to the database.
 */
$root = dirname(__DIR__, 2);
require_once $root . '/src/src/helpers/auth.php';
require_once $root . '/src/src/models/GpaPlanner.php';
require_once $root . '/src/src/models/GpaAdvisor.php';

require_student();

header('Content-Type: application/json; charset=UTF-8');
header('Cache-Control: no-store, max-age=0');
header('X-Content-Type-Options: nosniff');

function gf_json(int $code, array $body): void {
    http_response_code($code);
    echo json_encode($body, JSON_UNESCAPED_UNICODE);
    exit;
}

if (($_SERVER['REQUEST_METHOD'] ?? '') !== 'POST') {
    header('Allow: POST');
    gf_json(405, ['ok' => false, 'error' => 'Chỉ chấp nhận POST.']);
}

$submitted = $_POST['_csrf'] ?? ($_SERVER['HTTP_X_CSRF_TOKEN'] ?? '');
$stored    = $_SESSION['csrf_token'] ?? '';
if ($stored === '' || !is_string($submitted) || !hash_equals($stored, $submitted)) {
    gf_json(403, ['ok' => false, 'error' => 'Phiên làm việc không hợp lệ, hãy tải lại trang.']);
}

$req = GpaForecast::parseRequest($_POST);
if ($req['error'] !== null) {
    gf_json(400, ['ok' => false, 'error' => $req['error']]);
}

try {
    $sid = (string)($_SESSION['student_id'] ?? '');
    if ($sid === '') {
        gf_json(403, ['ok' => false, 'error' => 'Không xác định được sinh viên.']);
    }

    $profile = GpaAdvisor::getProfile($sid);
    $scale   = GpaPlanner::getGradeScale();
    $courses = GpaAdvisor::planningForScope($profile, $req['scope'], $req['skip']);
    $base    = ['credits' => (int)$profile['base_credits'], 'points' => (float)$profile['base_points']];
    $remaining = (int)$profile['remaining_credits'];

    if ($req['mode'] === 'suggest') {
        $s      = GpaForecast::suggest($base, $courses, $req['target'], $scale, GpaAdvisor::coursePassGpa(), $req['sem_target']);
        $result = $s + GpaForecast::evaluate($base, $courses, $s['picks'], $req['target'], $scale, $remaining, $req['sem_target']);
    } else {
        $picks  = GpaForecast::sanitizePicks($req['picks'], $courses, $scale);
        $result = GpaForecast::evaluate($base, $courses, $picks, $req['target'], $scale, $remaining, $req['sem_target']);
        $result['picks'] = $picks;
    }

    foreach (['gpa', 'needed_avg_for_rest', 'total_points', 'points_short', 'max_possible', 'semester_gpa', 'semester_points_short', 'semester_needed_avg_for_rest', 'graduation_gpa', 'assumed_gp'] as $k) {
        if (isset($result[$k]) && $result[$k] !== null) $result[$k] = round((float)$result[$k], 2);
    }
    $result['target']     = $req['target'];
    $result['sem_target'] = $req['sem_target'];

    gf_json(200, ['ok' => true, 'result' => $result]);
} catch (Throwable $e) {
    error_log('gpa_forecast api: ' . $e->getMessage());
    gf_json(500, ['ok' => false, 'error' => 'Không tính được dự đoán lúc này.']);
}
