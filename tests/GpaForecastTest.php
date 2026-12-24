<?php
require_once __DIR__ . '/../src/src/models/GpaForecast.php';

function fc_scale(): array {
    $rows = [['A+', 4.0], ['A', 3.7], ['B+', 3.5], ['B', 3.0], ['C+', 2.5], ['C', 2.0], ['D+', 1.5], ['D', 1.0], ['F', 0.0]];
    return array_map(fn($r) => ['letter_grade' => $r[0], 'grade_point' => $r[1]], array_reverse($rows));
}
function fc_courses(int $n = 7, int $credits = 3): array {
    $out = [];
    for ($i = 1; $i <= $n; $i++) $out[] = ['code' => "C$i", 'name' => "Course $i", 'credits' => $credits];
    return $out;
}
const FC_BASE = ['credits' => 60, 'points' => 192.0];

t('tiers_floor', function () {
    $tiers = GpaForecast::tiers(fc_scale(), 1.0);
    eq(8, count($tiers));
    eq('A+', $tiers[0]['letter']);
    eq('D', $tiers[7]['letter']);
    eq(1.0, $tiers[7]['gp']);
});

t('evaluate_all_B', function () {
    $picks = array_fill_keys(array_column(fc_courses(), 'code'), 'B');
    $r = GpaForecast::evaluate(FC_BASE, fc_courses(), $picks, 3.2, fc_scale());
    eq(3.15, round($r['gpa'], 2));
    eq(false, $r['meets']);
    eq(4.2, $r['points_short']);
    eq(null, $r['needed_avg_for_rest']);
});

t('evaluate_five_B_two_A', function () {
    $picks = ['C1' => 'A', 'C2' => 'A', 'C3' => 'B', 'C4' => 'B', 'C5' => 'B', 'C6' => 'B', 'C7' => 'B'];
    $r = GpaForecast::evaluate(FC_BASE, fc_courses(), $picks, 3.2, fc_scale());
    eq(3.2, round($r['gpa'], 2));
    eq(true, $r['meets']);
    eq(0.0, $r['points_short']);
});

t('evaluate_partial', function () {
    $r = GpaForecast::evaluate(FC_BASE, fc_courses(), ['C1' => 'A+'], 3.2, fc_scale());
    eq(3.24, round($r['gpa'], 2));
    eq(18, $r['unpicked_credits']);
    eq(3.0667, round($r['needed_avg_for_rest'], 4));
    eq(false, $r['meets']);
});

t('evaluate_retake_prior', function () {
    $courses = fc_courses();
    $courses[0]['prior_credits'] = 3;
    $courses[0]['prior_points'] = 3.0;
    $r = GpaForecast::evaluate(FC_BASE, $courses, ['C1' => 'B'], 3.2, fc_scale());
    eq(60, $r['total_credits']);
    eq(3.30, round($r['gpa'], 2));
});

t('evaluate_no_courses', function () {
    $r = GpaForecast::evaluate(FC_BASE, [], [], 3.2, fc_scale());
    eq(3.2, round($r['gpa'], 2));
    eq(true, $r['meets']);
    eq(60, $r['total_credits']);
    $r0 = GpaForecast::evaluate(['credits' => 0, 'points' => 0.0], [], [], 3.2, fc_scale());
    eq(null, $r0['gpa']);
    eq(false, $r0['meets']);
});

t('sanitize_picks', function () {
    $raw = ['c1' => 'B', 'X9' => 'A', 'C2' => 'Z', 'C3' => 'F'];
    eq(['C1' => 'B', 'C3' => 'F'], GpaForecast::sanitizePicks($raw, fc_courses(), fc_scale()));
});

function fc_letters(array $picks): array {
    $counts = array_count_values($picks);
    ksort($counts);
    return $counts;
}

t('suggest_seven_courses', function () {
    $r = GpaForecast::suggest(FC_BASE, fc_courses(), 3.2, fc_scale(), 1.0);
    eq('achievable', $r['status']);
    eq(['A' => 2, 'B' => 5], fc_letters($r['picks']));
    eq(259.2, $r['total_points']);
    eq(3.2, round($r['gpa'], 2));
    eq(3.41, $r['max_possible'], 'max_possible is the ceiling with top grades, not the suggestion itself');
});

t('suggest_evenest', function () {
    $courses = [
        ['code' => 'X', 'name' => 'X', 'credits' => 4],
        ['code' => 'Y', 'name' => 'Y', 'credits' => 2],
        ['code' => 'Z', 'name' => 'Z', 'credits' => 2],
    ];
    $r = GpaForecast::suggest(['credits' => 0, 'points' => 0.0], $courses, 3.0, fc_scale(), 1.0);
    eq(['X' => 'B', 'Y' => 'B', 'Z' => 'B'], $r['picks']);
});

t('suggest_achieved', function () {
    $r = GpaForecast::suggest(['credits' => 60, 'points' => 228.0], fc_courses(3), 3.2, fc_scale(), 1.0);
    eq('achieved', $r['status']);
    eq(['C1' => 'D', 'C2' => 'D', 'C3' => 'D'], $r['picks']);
});

t('suggest_unachievable', function () {
    $r = GpaForecast::suggest(FC_BASE, fc_courses(), 4.0, fc_scale(), 1.0);
    eq('unachievable', $r['status']);
    eq(array_fill_keys(array_column(fc_courses(), 'code'), 'A+'), $r['picks']);
    eq(3.41, $r['max_possible']);
});

t('suggest_zero_courses', function () {
    $ok = GpaForecast::suggest(FC_BASE, [], 3.0, fc_scale(), 1.0);
    eq('achieved', $ok['status']);
    eq([], $ok['picks']);
    $no = GpaForecast::suggest(FC_BASE, [], 3.5, fc_scale(), 1.0);
    eq('unachievable', $no['status']);
    eq(3.2, $no['max_possible']);
});

t('suggest_prior_replace', function () {
    $courses = [['code' => 'R1', 'name' => 'Retake', 'credits' => 3, 'prior_credits' => 3, 'prior_points' => 6.0]];
    $r = GpaForecast::suggest(FC_BASE, $courses, 3.2, fc_scale(), 1.0);
    eq('achievable', $r['status']);
    eq(['R1' => 'C'], $r['picks']);
});

t('suggest_deterministic', function () {
    $a = GpaForecast::suggest(FC_BASE, fc_courses(), 3.2, fc_scale(), 1.0);
    $b = GpaForecast::suggest(FC_BASE, fc_courses(), 3.2, fc_scale(), 1.0);
    eq($a['picks'], $b['picks']);
});

t('suggest_fast_for_40_courses', function () {
    $start = microtime(true);
    $r = GpaForecast::suggest(['credits' => 40, 'points' => 120.0], fc_courses(40, 4), 3.3, fc_scale(), 1.0);
    $elapsed = microtime(true) - $start;
    eq(true, $elapsed < 1.0, 'took ' . round($elapsed, 3) . 's');
    eq(true, in_array($r['status'], ['achievable', 'achieved'], true));
});

function fc_scope_fixture(): array {
    $enrolled = [
        ['code' => 'E1', 'name' => 'E1', 'credits' => 3],
        ['code' => 'E2', 'name' => 'E2', 'credits' => 3],
    ];
    $future = [
        ['code' => 'F4', 'name' => 'F4', 'credits' => 3, 'semester_recommended' => 4],
        ['code' => 'F2', 'name' => 'F2', 'credits' => 3, 'semester_recommended' => 3],
        ['code' => 'F1', 'name' => 'F1', 'credits' => 3, 'semester_recommended' => 3],
        ['code' => 'F5', 'name' => 'F5', 'credits' => 3, 'semester_recommended' => 4],
        ['code' => 'F3', 'name' => 'F3', 'credits' => 3, 'semester_recommended' => 3],
    ];
    return [$enrolled, $future];
}

t('scope_current', function () {
    [$e, $f] = fc_scope_fixture();
    eq(['E1', 'E2'], array_column(GpaForecast::selectScope($e, $f, 'current', 15, 21), 'code'));
});

t('scope_two_semesters', function () {
    [$e, $f] = fc_scope_fixture();
    $all = GpaForecast::selectScope($e, $f, 'two_semesters', 15, 21);
    eq(['E1', 'E2', 'F1', 'F2', 'F3', 'F4', 'F5'], array_column($all, 'code'));
    $nine = GpaForecast::selectScope($e, $f, 'two_semesters', 9, 21);
    eq(['E1', 'E2', 'F1', 'F2', 'F3'], array_column($nine, 'code'));
});

t('scope_unknown_falls_back_to_two_semesters', function () {
    [$e, $f] = fc_scope_fixture();
    eq(GpaForecast::selectScope($e, $f, 'two_semesters', 15, 21), GpaForecast::selectScope($e, $f, 'abc', 15, 21));
});

t('scope_graduation_adds_elective_placeholder', function () {
    [$e, $f] = fc_scope_fixture();
    // 30 required - 21 listed = 9 missing credits, offered as 3-credit slots so the
    // suggestion can spread grades instead of putting one grade on a huge block.
    $rows = GpaForecast::selectScope($e, $f, 'graduation', 15, 30);
    eq(10, count($rows));
    eq(['ELECTIVE-1', 'ELECTIVE-2', 'ELECTIVE-3'], array_slice(array_column($rows, 'code'), 7));
    eq([3, 3, 3], array_slice(array_column($rows, 'credits'), 7));
    $odd = GpaForecast::selectScope($e, $f, 'graduation', 15, 31);   // 10 missing → 3,3,3,1
    eq([3, 3, 3, 1], array_slice(array_column($odd, 'credits'), 7));
    $none = GpaForecast::selectScope($e, $f, 'graduation', 15, 18);
    eq(7, count($none));
});

t('parse_request_valid_and_clamped', function () {
    $r = GpaForecast::parseRequest(['mode' => 'suggest', 'scope' => 'current', 'target' => '9', 'skip' => ['a1', 5, ['x']], 'picks' => ['C1' => 'B']]);
    eq(null, $r['error']);
    eq('suggest', $r['mode']);
    eq('current', $r['scope']);
    eq(4.0, $r['target']);
    eq(['a1', '5'], $r['skip']);
    eq(['C1' => 'B'], $r['picks']);
});

t('parse_request_rejects_bad_input', function () {
    eq(true, GpaForecast::parseRequest(['mode' => 'drop table', 'scope' => 'current', 'target' => '3'])['error'] !== null);
    eq(true, GpaForecast::parseRequest(['mode' => 'evaluate', 'scope' => 'forever', 'target' => '3'])['error'] !== null);
    eq(true, GpaForecast::parseRequest(['mode' => 'evaluate', 'scope' => 'current', 'target' => 'abc'])['error'] !== null);
    $r = GpaForecast::parseRequest(['mode' => 'evaluate', 'scope' => 'current', 'target' => '3.2', 'skip' => 'oops', 'picks' => 'oops']);
    eq(null, $r['error']);
    eq([], $r['skip']);
    eq([], $r['picks']);
});

function fc_semester_courses(): array {
    $c = fc_courses();
    $c[0]['is_enrolled'] = true;
    $c[1]['is_enrolled'] = true;
    return $c;
}

t('semester_and_graduation_gpa', function () {
    $r = GpaForecast::evaluate(FC_BASE, fc_semester_courses(), ['C1' => 'A+', 'C2' => 'B'], 3.2, fc_scale(), 70);
    eq(3.5, round($r['semester_gpa'], 2));
    eq(6, $r['semester_credits']);
    eq(3.5, round($r['assumed_gp'], 2));
    // 192 + 21 picked + 3.5 pace * (15 unpicked in table + 49 not yet in table) = 437 over 130 credits
    eq(3.3615, round($r['graduation_gpa'], 4));
});

t('graduation_gpa_without_picks_keeps_current_gpa', function () {
    $r = GpaForecast::evaluate(FC_BASE, fc_semester_courses(), [], 3.2, fc_scale(), 70);
    eq(null, $r['semester_gpa']);
    eq(0, $r['semester_credits']);
    eq(3.2, round($r['graduation_gpa'], 2));
});

t('graduation_gpa_counts_only_table_without_remaining_info', function () {
    $r = GpaForecast::evaluate(FC_BASE, fc_semester_courses(), ['C1' => 'A+'], 3.2, fc_scale());
    eq(3, $r['semester_credits']);
    eq(4.0, round($r['semester_gpa'], 2));
    // 192 + 12 picked + 4.0 pace * 18 unpicked in table = 276 over 81 credits
    eq(3.4074, round($r['graduation_gpa'], 4));
});

t('suggest_prefers_balanced_grades_over_lopsided_minimum', function () {
    // 42 credits at 3.25, three current courses, target 3.2: B,B,B (even) rather than A,A,D+ (cheapest total).
    $courses = [];
    foreach (['X1', 'X2', 'X3'] as $code) $courses[] = ['code' => $code, 'name' => $code, 'credits' => 3, 'is_enrolled' => true];
    $r = GpaForecast::suggest(['credits' => 42, 'points' => 136.5], $courses, 3.2, fc_scale(), 1.0);
    eq('achievable', $r['status']);
    eq(['X1' => 'B', 'X2' => 'B', 'X3' => 'B'], $r['picks']);
});

function fc_mixed_courses(): array {
    $c = fc_courses();
    $c[0]['is_enrolled'] = true;
    $c[1]['is_enrolled'] = true;
    return array_slice($c, 0, 7);
}

t('suggest_semester_target_raises_current_courses', function () {
    $r = GpaForecast::suggest(FC_BASE, fc_mixed_courses(), 3.2, fc_scale(), 1.0, 3.7);
    eq('achievable', $r['status']);
    eq('A', $r['picks']['C1']);
    eq('A', $r['picks']['C2']);
    foreach (['C3', 'C4', 'C5', 'C6', 'C7'] as $code) eq('B', $r['picks'][$code], $code);
    eq(3.2, round($r['gpa'], 2));
});

t('suggest_semester_target_ignored_without_current_courses', function () {
    $with    = GpaForecast::suggest(FC_BASE, fc_courses(), 3.2, fc_scale(), 1.0, 3.9);
    $without = GpaForecast::suggest(FC_BASE, fc_courses(), 3.2, fc_scale(), 1.0);
    eq($without['picks'], $with['picks']);
});

t('suggest_semester_target_alone_can_make_goal_achieved_false', function () {
    // Overall target already met by floor grades, but a 3.5 semester target still needs real grades.
    $r = GpaForecast::suggest(['credits' => 60, 'points' => 228.0], fc_mixed_courses(), 3.2, fc_scale(), 1.0, 3.5);
    eq('achievable', $r['status']);
    eq('B+', $r['picks']['C1']);
    eq('B+', $r['picks']['C2']);
});

t('evaluate_semester_target', function () {
    $c = fc_mixed_courses();
    $ok = GpaForecast::evaluate(FC_BASE, $c, ['C1' => 'A', 'C2' => 'A'], 3.2, fc_scale(), null, 3.7);
    eq(true, $ok['semester_meets']);
    $no = GpaForecast::evaluate(FC_BASE, $c, ['C1' => 'A', 'C2' => 'B'], 3.2, fc_scale(), null, 3.7);
    eq(false, $no['semester_meets']);
    eq(true, $no['semester_points_short'] > 0);
    $partial = GpaForecast::evaluate(FC_BASE, $c, ['C1' => 'A'], 3.2, fc_scale(), null, 3.7);
    eq(null, $partial['semester_meets']);
    $none = GpaForecast::evaluate(FC_BASE, $c, ['C1' => 'A', 'C2' => 'A'], 3.2, fc_scale());
    eq(null, $none['semester_meets']);
});

t('parse_request_semester_target', function () {
    $base = ['mode' => 'suggest', 'scope' => 'current', 'target' => '3.2'];
    eq(null, GpaForecast::parseRequest($base)['sem_target']);
    eq(null, GpaForecast::parseRequest($base + ['sem_target' => ''])['sem_target']);
    eq(3.5, GpaForecast::parseRequest($base + ['sem_target' => '3.5'])['sem_target']);
    eq(4.0, GpaForecast::parseRequest($base + ['sem_target' => '9'])['sem_target']);
    eq(true, GpaForecast::parseRequest($base + ['sem_target' => 'abc'])['error'] !== null);
});

t('evaluate_semester_needed_avg_for_unpicked_current_courses', function () {
    // C1, C2 are the current courses (3 credits each in fc_courses). Target 3.5 over 6 credits = 21 points.
    $c = fc_mixed_courses();
    $r = GpaForecast::evaluate(FC_BASE, $c, ['C1' => 'A'], 3.2, fc_scale(), null, 3.5);
    eq(null, $r['semester_meets']);
    // C1 gives 3.7*3 = 11.1; the other 3 credits need (21 - 11.1) / 3 = 3.3
    eq(3.3, round($r['semester_needed_avg_for_rest'], 2));
    $done = GpaForecast::evaluate(FC_BASE, $c, ['C1' => 'A', 'C2' => 'A'], 3.2, fc_scale(), null, 3.5);
    eq(null, $done['semester_needed_avg_for_rest']);
    $none = GpaForecast::evaluate(FC_BASE, $c, ['C1' => 'A'], 3.2, fc_scale());
    eq(null, $none['semester_needed_avg_for_rest']);
});
