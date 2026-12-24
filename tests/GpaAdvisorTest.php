<?php
// Pure tests for GpaAdvisor::analyze and the question-answering assistant (no database needed:
// SystemConfig falls back to defaults when the DB is unreachable).
require_once __DIR__ . '/../src/src/models/GpaAdvisor.php';

function ga_scale(): array {
    $rows = [['A+', 4.0, 9.0, 10.0], ['A', 3.7, 8.5, 9.0], ['B+', 3.5, 8.0, 8.5], ['B', 3.0, 7.0, 8.0], ['C+', 2.5, 6.5, 7.0],
             ['C', 2.0, 5.5, 6.5], ['D+', 1.5, 5.0, 5.5], ['D', 1.0, 4.0, 5.0], ['F', 0.0, 0.0, 4.0]];
    return array_map(fn($r) => ['letter_grade' => $r[0], 'grade_point' => $r[1], 'min_score' => $r[2], 'max_score' => $r[3]], array_reverse($rows));
}

/** Student with 42 graded credits at GPA 3.25, 88 credits left (3 of them being studied now). */
function ga_profile(): array {
    return [
        'current_gpa' => 3.25, 'official_gpa' => 3.25,
        'base_credits' => 42, 'base_points' => 136.5,
        'graduation_earned' => 42, 'required_credits' => 130, 'remaining_credits' => 88,
        'pass_gpa' => 2.0, 'policy' => 'count_all', 'policy_label' => 'Tính tất cả các lần học',
        'max_possible_gpa' => round((136.5 + 4.0 * 88) / 130, 2),
        'groups' => [], 'attempts' => [], 'current_enrolled' => [],
    ];
}
function ga_courses(): array {
    $c = [];
    for ($i = 1; $i <= 3; $i++) $c[] = ['code' => "NOW$i", 'name' => "Now $i", 'credits' => 3, 'is_enrolled' => true];
    for ($i = 1; $i <= 26; $i++) $c[] = ['code' => "ELECTIVE-$i", 'name' => 'Môn tự chọn', 'credits' => 3, 'is_enrolled' => false];
    $c[] = ['code' => 'ELECTIVE-27', 'name' => 'Môn tự chọn', 'credits' => 1, 'is_enrolled' => false];
    return $c;   // 9 + 78 + 1 = 88 credits
}
function ga_ask(string $q, float $target = 3.2, array $candidates = []): array {
    $p = ga_profile();
    $analysis = GpaAdvisor::analyze($p, $target);
    return GpaAdvisor::answerQuestion($q, $p, $analysis, [], $candidates, [], $target,
        ['courses' => ga_courses(), 'scale' => ga_scale(), 'floor_gp' => 1.0]);
}

// ── analyze ──────────────────────────────────────────────────

t('analyze_current_above_target_still_needs_the_rest', function () {
    // GPA 3.25 over 42 credits does not secure 3.20 over 130: the other 88 credits must average 3.18.
    $a = GpaAdvisor::analyze(ga_profile(), 3.2);
    eq('achievable', $a['feasibility']);
    eq(false, $a['is_achieved']);
    eq(3.18, round($a['required_future_gpa'], 2));
});

t('analyze_target_secured_by_minimum_passing_grades', function () {
    $a = GpaAdvisor::analyze(ga_profile(), 1.0);
    eq('achieved', $a['feasibility']);
    eq(true, $a['is_achieved']);
    eq(0.0, $a['required_future_gpa']);
});

t('analyze_hard_target', function () {
    $a = GpaAdvisor::analyze(ga_profile(), 3.6);
    eq('very_difficult', $a['feasibility']);
    eq(3.77, round($a['required_future_gpa'], 2));
});

t('analyze_unreachable_target', function () {
    $a = GpaAdvisor::analyze(ga_profile(), 3.8);
    eq('unachievable', $a['feasibility']);
});

t('analyze_no_credits_left_uses_current_gpa', function () {
    $p = ga_profile();
    $p['remaining_credits'] = 0;
    eq('achieved', GpaAdvisor::analyze($p, 3.2)['feasibility']);
    eq('no_future', GpaAdvisor::analyze($p, 3.5)['feasibility']);
});

// ── assistant ────────────────────────────────────────────────

t('assistant_all_A_answers_the_question_asked', function () {
    $r = ga_ask('Nếu tất cả môn còn lại đạt A thì sao?');
    eq('what_if_letter', $r['intent']);
    eq(true, str_contains($r['answer'], '3.55'), 'GPA with every remaining course at A');
    eq(true, str_contains($r['answer'], '3.76'), 'GPA with every remaining course at A+');
});

t('assistant_all_B_plus_in_other_wording', function () {
    $r = ga_ask('toàn bộ môn còn lại được B+ thì GPA tốt nghiệp là bao nhiêu');
    eq('what_if_letter', $r['intent']);
    eq(true, str_contains($r['answer'], '3.42'));
});

t('assistant_target_3_6_is_reachable_and_states_the_average_needed', function () {
    $r = ga_ask('Tôi còn có thể tốt nghiệp với GPA 3.6 không?');
    eq('feasibility', $r['intent']);
    eq(3.6, $r['target']);
    eq(true, str_contains($r['answer'], '3.77'), 'needed average');
    eq(false, str_contains($r['answer'], 'không thể đạt'));
});

t('assistant_unreachable_target_gives_the_maximum', function () {
    $r = ga_ask('Tôi có thể tốt nghiệp với GPA 3.8 không?');
    eq(true, str_contains($r['answer'], '3.76'), 'maximum possible');
    eq(true, str_contains($r['answer'], 'không thể đạt'));
});

t('assistant_plan_for_target_never_claims_zero_needed', function () {
    $r = ga_ask('Làm sao để tốt nghiệp với GPA 3.2?');
    eq('feasibility', $r['intent']);
    eq(true, str_contains($r['answer'], '3.18'));
    eq(false, str_contains($r['answer'], '0.00'));
});

t('assistant_next_semester_uses_courses_being_studied', function () {
    $r = ga_ask('Học kỳ tới tôi nên đạt GPA bao nhiêu?');
    eq('next', $r['intent']);
    eq(true, str_contains($r['answer'], '9 TC'));
    eq(false, str_contains($r['answer'], '0.00'));
});

t('assistant_which_course_to_improve_without_candidates', function () {
    $r = ga_ask('Nên cải thiện môn nào trước?');
    eq('retake', $r['intent']);
    eq(true, str_contains($r['answer'], 'không có môn'));
});

t('assistant_compare_question_is_not_taken_for_retake', function () {
    $r = ga_ask('Nên cải thiện điểm D hay tập trung môn còn lại?');
    eq('compare', $r['intent']);
});

t('assistant_unknown_question_gives_correct_summary', function () {
    $r = ga_ask('xin chào bạn');
    eq('summary', $r['intent']);
    eq(true, str_contains($r['answer'], '3.18'));
    eq(false, str_contains($r['answer'], 'cần GPA 0.00'));
});
