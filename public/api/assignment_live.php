<?php
/**
 * UniPortal – live-change fingerprint for the assignment / submission pages.
 *
 * Returns a short hash of everything the assignment pages display (assignment
 * fields, submission/grade state and time-derived flags such as "overdue").
 * The page polls this endpoint and reloads itself when the hash changes.
 * Read-only: no side effects, scoped to the signed-in student or lecturer.
 */
$root = dirname(__DIR__, 2);
require_once $root . '/src/src/helpers/auth.php';

require_login();

header('Content-Type: application/json; charset=UTF-8');
header('Cache-Control: no-store, max-age=0');
header('X-Content-Type-Options: nosniff');

// Release the session lock so polling never blocks the user's own requests.
session_write_close();

$pdo  = get_db();
$role = (string)($_SESSION['role'] ?? '');
$rows = [];

try {
    if (!empty($_SESSION['student_id'])) {
        $role = 'student';
        $stmt = $pdo->prepare(
            'SELECT a.assignment_id, a.title, a.due_date, a.max_score, a.status, a.is_deleted,
                    a.publication_date,
                    (a.due_date < NOW()) AS is_overdue,
                    (a.publication_date IS NULL OR a.publication_date <= NOW()) AS is_visible,
                    e.enrollment_id,
                    sub.submission_id, sub.submitted_at,
                    CASE WHEN sub.grade_status = \'Published\' THEN sub.score END AS score,
                    sub.grade_status,
                    sub.version, sub.revision,
                    (SELECT COUNT(*) FROM AssignmentAttachment aa WHERE aa.assignment_id = a.assignment_id) AS att_cnt
             FROM Enrollment e
             JOIN ClassSection cs ON cs.section_id = e.section_id
             JOIN Assignment a    ON a.section_id = cs.section_id
             LEFT JOIN Submission sub ON sub.assignment_id = a.assignment_id
                                     AND sub.enrollment_id = e.enrollment_id
             WHERE e.student_id = :sid
               AND e.status IN (\'Enrolled\',\'Completed\')
               AND cs.semester_id = (SELECT semester_id FROM Semester WHERE status = \'Active\'
                                     ORDER BY start_date DESC LIMIT 1)
             ORDER BY a.assignment_id'
        );
        $stmt->execute([':sid' => (string)$_SESSION['student_id']]);
        $rows = $stmt->fetchAll();
    } elseif (!empty($_SESSION['lecturer_id'])) {
        $role = 'lecturer';
        $stmt = $pdo->prepare(
            'SELECT a.assignment_id, a.title, a.due_date, a.max_score, a.status, a.is_deleted,
                    a.publication_date,
                    (a.due_date < NOW()) AS is_overdue,
                    (SELECT COUNT(*) FROM AssignmentAttachment aa WHERE aa.assignment_id = a.assignment_id) AS att_cnt,
                    COUNT(sub.submission_id)                                  AS sub_cnt,
                    SUM(sub.submitted_at IS NOT NULL)                         AS submitted_cnt,
                    SUM(sub.score IS NOT NULL)                                AS scored_cnt,
                    SUM(sub.grade_status = \'Published\')                     AS published_cnt,
                    MAX(sub.submitted_at)                                     AS last_submitted,
                    COALESCE(SUM(sub.version), 0)                             AS ver_sum,
                    COALESCE(SUM(sub.revision), 0)                            AS rev_sum,
                    COALESCE(SUM(sub.score), 0)                               AS score_sum
             FROM Assignment a
             JOIN ClassSection cs ON cs.section_id = a.section_id
             LEFT JOIN Submission sub ON sub.assignment_id = a.assignment_id
             WHERE cs.lecturer_id = :lid
             GROUP BY a.assignment_id, a.title, a.due_date, a.max_score, a.status,
                      a.is_deleted, a.publication_date
             ORDER BY a.assignment_id'
        );
        $stmt->execute([':lid' => (int)$_SESSION['lecturer_id']]);
        $rows = $stmt->fetchAll();
    } else {
        http_response_code(403);
        echo json_encode(['ok' => false, 'error' => 'forbidden']);
        exit;
    }

    echo json_encode([
        'ok'   => true,
        'role' => $role,
        'hash' => md5(json_encode($rows, JSON_UNESCAPED_UNICODE)),
        'time' => date('c'),
    ]);
} catch (Throwable $e) {
    http_response_code(500);
    echo json_encode(['ok' => false, 'error' => 'live-check-failed']);
}
