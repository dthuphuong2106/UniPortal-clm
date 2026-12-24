<?php
// Needs a seeded dev database (see .env / database/*.sql). Run: php tests/db/gpa_consistency.php
// Checks that the alert service's GPA equals the GPA the GPA advisor shows (count_all policy).
$root = dirname(__DIR__, 2);
require_once $root . '/src/src/services/AcademicAlertService.php';
require_once $root . '/src/src/models/GpaAdvisor.php';

$ids = get_db()->query('SELECT student_id FROM Student ORDER BY student_id')->fetchAll(PDO::FETCH_COLUMN);
$bad = 0;
foreach ($ids as $sid) {
    $alert   = AcademicAlertService::cumulativeGpa((string)$sid)['gpa'];
    $advisor = GpaAdvisor::policyBase(GpaAdvisor::getCompletedAttempts((string)$sid), GpaAdvisor::POLICY_COUNT_ALL)['gpa'];
    if (($alert === null) !== ($advisor === null) || ($alert !== null && abs($alert - $advisor) > 0.005)) {
        $bad++;
        echo "MISMATCH $sid alert=" . var_export($alert, true) . " advisor=" . var_export($advisor, true) . "\n";
    }
}
echo count($ids) . " students checked, $bad mismatches\n";
exit($bad > 0 ? 1 : 0);
