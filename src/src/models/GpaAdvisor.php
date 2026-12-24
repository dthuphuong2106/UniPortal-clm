<?php
/**
 * UniPortal – GPA Advisor
 *
 * Hybrid GPA planning engine:
 *   1. Reproduces the university GPA rules exactly (Grade.score 0–100,
 *      GradeScale 0–10 → 4-point, weighted by credits, Completed only).
 *   2. Applies the configurable retake policy for simulations.
 *   3. Calculates feasibility, roadmap, retake priorities and what-if
 *      scenarios. Never writes official Grade/Enrollment records.
 *
 * Official cumulative GPA continues to come from GpaModel. All projection
 * numbers here are explicitly estimates.
 */

require_once __DIR__ . '/../config/database.php';
require_once __DIR__ . '/Gpa.php';
require_once __DIR__ . '/GpaPlanner.php';
require_once __DIR__ . '/GpaForecast.php';
require_once __DIR__ . '/../services/SystemConfig.php';

class GpaAdvisor {

    public const POLICY_COUNT_ALL = 'count_all';
    public const POLICY_REPLACE   = 'replace';
    public const POLICY_BEST      = 'best';

    // Lowest passing grade point on the 4-point scale (D); F is 0.
    private const PASS_GRADE_POINT = 1.0;

    // ─────────────────────────────────────────────────────────
    // Configuration
    // ─────────────────────────────────────────────────────────

    public static function policy(): string {
        $p = SystemConfig::get('retake_policy', self::POLICY_COUNT_ALL);
        return in_array($p, [self::POLICY_COUNT_ALL, self::POLICY_REPLACE, self::POLICY_BEST], true)
            ? $p : self::POLICY_COUNT_ALL;
    }

    public static function policyLabel(?string $policy = null): string {
        return match ($policy ?? self::policy()) {
            self::POLICY_REPLACE => 'Điểm lần thi lại thay thế điểm cũ',
            self::POLICY_BEST    => 'Chỉ tính điểm cao nhất của môn',
            default              => 'Tính tất cả các lần học (hiện hành)',
        };
    }

    public static function requiredCredits(): int {
        return max(1, SystemConfig::getInt('required_credits', 130));
    }

    public static function passGpa(): float {
        return SystemConfig::getFloat('grad_pass_gpa', 2.00);
    }

    public static function retakeAllowedMaxGpa(): float {
        return max(0.0, min(4.0, SystemConfig::getFloat('retake_allowed_max_gpa', 2.0)));
    }

    public static function planSemesterCredits(): int {
        return max(3, min(30, SystemConfig::getInt('plan_credits_per_semester', 15)));
    }

    /** Lowest grade point a course may be planned at (D = 1.0 unless configured). */
    public static function coursePassGpa(): float {
        return max(0.0, min(4.0, SystemConfig::getFloat('course_pass_gpa', 1.0)));
    }

    /**
     * Courses for the GPA forecast table, in GpaForecast format
     * (code, name, credits, is_enrolled, prior_credits, prior_points).
     * $scope: current | two_semesters | graduation. $skipCodes are removed afterwards.
     *
     * Under the replace/best retake policies a course that is being studied again
     * carries the earlier counted attempt as prior_*, so it is not counted twice.
     */
    public static function planningForScope(array $profile, string $scope, array $skipCodes = []): array {
        return self::forecastCourses($profile, self::getPlanningCourses($profile['student_id']), $scope, $skipCodes);
    }

    /** Convert getPlanningCourses() rows to engine courses and apply scope / skips. */
    private static function forecastCourses(array $profile, array $rows, string $scope, array $skipCodes): array {
        $enrolled = [];
        $future   = [];
        foreach ($rows as $row) {
            $course = [
                'code'        => $row['course_code'],
                'name'        => $row['course_name'],
                'credits'     => (int)$row['credits'],
                'is_enrolled' => (bool)$row['is_enrolled'],
                'semester'    => trim(($row['semester_name'] ?? '') . ' ' . ($row['academic_year'] ?? '')),
            ];
            if ($row['is_enrolled']) {
                $g = $profile['groups'][strtoupper($row['course_code'])] ?? null;
                if ($g !== null && $g['counts_gpa'] && $profile['policy'] !== self::POLICY_COUNT_ALL) {
                    $chosen = $profile['policy'] === self::POLICY_BEST ? $g['best'] : $g['last'];
                    $course['prior_credits'] = (int)$chosen['credits'];
                    $course['prior_points']  = (float)$chosen['grade_point'] * (int)$chosen['credits'];
                }
                $enrolled[] = $course;
            } else {
                $course['semester_recommended'] = (int)($row['semester_recommended'] ?? 0);
                $future[] = $course;
            }
        }

        $rows = GpaForecast::selectScope($enrolled, $future, $scope, self::planSemesterCredits(), (int)$profile['remaining_credits']);

        $skip = array_flip(array_map('strtoupper', $skipCodes));
        return array_values(array_filter($rows, static fn($c) => !isset($skip[strtoupper($c['code'])])));
    }

    public static function excludedCodes(): array {
        $raw   = SystemConfig::get('gpa_excluded_codes', '');
        $parts = array_filter(array_map(static fn($c) => strtoupper(trim($c)), explode(',', $raw)));
        return array_values(array_unique($parts));
    }

    // ─────────────────────────────────────────────────────────
    // Grade scale helpers (exact same boundary rule as GpaModel)
    // ─────────────────────────────────────────────────────────

    public static function scoreToGradeExact(float $score10, array $scale): array {
        foreach ($scale as $row) {
            $min = (float)$row['min_score'];
            $max = (float)$row['max_score'];
            if ($score10 >= $min && ($score10 < $max || $max >= 10.0)) {
                return $row;
            }
        }
        return ['letter_grade' => 'F', 'grade_point' => 0.0, 'min_score' => 0.0, 'max_score' => 4.0];
    }

    public static function gradePointForLetter(string $letter, array $scale): ?float {
        foreach ($scale as $row) {
            if ($row['letter_grade'] === $letter) {
                return (float)$row['grade_point'];
            }
        }
        return null;
    }

    // ─────────────────────────────────────────────────────────
    // Academic record
    // ─────────────────────────────────────────────────────────

    /**
     * Completed attempts with the exact GPA-relevant final score.
     * Courses configured as excluded stay in the list but carry
     * counts_gpa = false so they still count toward graduation credits.
     */
    public static function getCompletedAttempts(string $studentId): array {
        $pdo  = get_db();
        $stmt = $pdo->prepare(
            'SELECT e.enrollment_id, e.section_id,
                    c.course_id, c.course_code, c.course_name, c.credits, c.is_active,
                    cs.section_code,
                    sem.semester_id, sem.semester_name, sem.academic_year, sem.start_date,
                    ROUND(SUM(g.score * a.weight_percent / 100) / 10, 1) AS final_score_10
             FROM Enrollment e
             JOIN ClassSection cs ON cs.section_id = e.section_id
             JOIN Course c        ON c.course_id   = cs.course_id
             JOIN Semester sem    ON sem.semester_id = cs.semester_id
             JOIN Assessment a    ON a.section_id  = e.section_id
             JOIN Grade g         ON g.enrollment_id = e.enrollment_id
                                  AND g.assessment_id = a.assessment_id
             WHERE e.student_id = :sid
               AND e.status     = \'Completed\'
               AND g.score IS NOT NULL
             GROUP BY e.enrollment_id, e.section_id,
                      c.course_id, c.course_code, c.course_name, c.credits, c.is_active,
                      cs.section_code, sem.semester_id, sem.semester_name,
                      sem.academic_year, sem.start_date
             ORDER BY sem.start_date ASC, e.enrollment_id ASC'
        );
        $stmt->execute([':sid' => $studentId]);

        $scale    = GpaPlanner::getGradeScale();
        $excluded = self::excludedCodes();
        $attempts = [];

        foreach ($stmt->fetchAll() as $row) {
            $score = (float)$row['final_score_10'];
            $grade = self::scoreToGradeExact($score, $scale);
            $code  = strtoupper($row['course_code']);

            $attempts[] = [
                'enrollment_id' => (int)$row['enrollment_id'],
                'section_id'    => (int)$row['section_id'],
                'course_id'     => (int)$row['course_id'],
                'course_code'   => $row['course_code'],
                'course_name'   => $row['course_name'],
                'credits'       => (int)$row['credits'],
                'course_active' => (bool)$row['is_active'],
                'section_code'  => $row['section_code'],
                'semester_id'   => (int)$row['semester_id'],
                'semester_name' => $row['semester_name'],
                'academic_year' => $row['academic_year'],
                'start_date'    => $row['start_date'],
                'final_score_10'=> $score,
                'letter_grade'  => $grade['letter_grade'],
                'grade_point'   => (float)$grade['grade_point'],
                'counts_gpa'    => !in_array($code, $excluded, true),
            ];
        }

        return $attempts;
    }

    /** Best attempt per course (used for graduation credits / eligibility). */
    public static function groupByCourse(array $attempts): array {
        $groups = [];
        foreach ($attempts as $a) {
            $code = strtoupper($a['course_code']);
            if (!isset($groups[$code])) {
                $groups[$code] = ['course_code' => $a['course_code'], 'attempts' => []];
            }
            $groups[$code]['attempts'][] = $a;
        }
        foreach ($groups as &$g) {
            usort($g['attempts'], static fn($x, $y) => strcmp($x['start_date'], $y['start_date'])
                ?: ($x['enrollment_id'] <=> $y['enrollment_id']));
            $best = $g['attempts'][0];
            foreach ($g['attempts'] as $a) {
                if ($a['grade_point'] > $best['grade_point']) $best = $a;
            }
            $g['best']          = $best;
            $g['last']          = end($g['attempts']);
            $g['course_name']   = $best['course_name'];
            $g['credits']       = (int)$best['credits'];
            $g['course_active'] = (bool)$best['course_active'];
            $g['counts_gpa']    = (bool)$best['counts_gpa'];
            $g['best_gpa']      = (float)$best['grade_point'];
            $g['best_letter']   = $best['letter_grade'];
        }
        return $groups;
    }

    /**
     * Apply a retake policy to the completed attempts.
     * Returns raw points/credits so projections stay exact.
     */
    public static function policyBase(array $attempts, string $policy): array {
        $credits = 0;
        $points  = 0.0;

        if ($policy === self::POLICY_COUNT_ALL) {
            foreach ($attempts as $a) {
                if (!$a['counts_gpa']) continue;
                $credits += (int)$a['credits'];
                $points  += (float)$a['grade_point'] * (int)$a['credits'];
            }
        } else {
            foreach (self::groupByCourse($attempts) as $g) {
                if (!$g['counts_gpa']) continue;
                $chosen = $policy === self::POLICY_BEST ? $g['best'] : $g['last'];
                $credits += (int)$chosen['credits'];
                $points  += (float)$chosen['grade_point'] * (int)$chosen['credits'];
            }
        }

        return [
            'credits' => (int)$credits,
            'points'  => round($points, 4),
            'gpa'     => $credits > 0 ? round($points / $credits, 2) : null,
        ];
    }

    // ─────────────────────────────────────────────────────────
    // Profile
    // ─────────────────────────────────────────────────────────

    public static function getProfile(string $studentId): array {
        $attempts = self::getCompletedAttempts($studentId);
        $groups   = self::groupByCourse($attempts);
        $policy   = self::policy();
        $base     = self::policyBase($attempts, $policy);

        $official   = GpaModel::getCumulative($studentId);
        $required   = self::requiredCredits();
        $passGpa    = self::passGpa();

        // Graduation credits come straight from the transcript: every completed,
        // passed enrollment counts once. Grouping by course code here collapsed
        // retaken courses and under-reported credits already earned.
        $graduationEarned = 0;
        foreach ($attempts as $a) {
            if ((float)$a['grade_point'] >= self::PASS_GRADE_POINT) {
                $graduationEarned += (int)$a['credits'];
            }
        }
        $remaining = max(0, $required - $graduationEarned);

        $maxPossible = null;
        if ($base['credits'] + $remaining > 0) {
            $maxPossible = round(($base['points'] + 4.0 * $remaining)
                                 / ($base['credits'] + $remaining), 2);
        }

        $repeated = array_values(array_filter($groups, static fn($g) => count($g['attempts']) > 1));

        return [
            'student_id'        => $studentId,
            'attempts'          => $attempts,
            'groups'            => $groups,
            'policy'            => $policy,
            'policy_label'      => self::policyLabel($policy),
            'base_credits'      => $base['credits'],
            'base_points'       => $base['points'],
            'current_gpa'       => $base['gpa'],
            'official_gpa'      => $official['cumulative_gpa'] !== null ? (float)$official['cumulative_gpa'] : null,
            'official_credits'  => (int)$official['earned_credits'],
            'required_credits'  => $required,
            'graduation_earned' => $graduationEarned,
            'remaining_credits' => $remaining,
            'max_possible_gpa'  => $maxPossible,
            'pass_gpa'          => $passGpa,
            'retake_max_gpa'    => self::retakeAllowedMaxGpa(),
            'excluded_codes'    => self::excludedCodes(),
            'has_attempts'      => !empty($attempts),
            'repeated_courses'  => $repeated,
            'current_enrolled'  => self::getCurrentEnrollments($studentId),
        ];
    }

    public static function getCurrentEnrollments(string $studentId): array {
        $pdo  = get_db();
        $stmt = $pdo->prepare(
            'SELECT e.enrollment_id, e.section_id,
                    c.course_id, c.course_code, c.course_name, c.credits,
                    cs.section_code,
                    sem.semester_id, sem.semester_name, sem.academic_year, sem.status AS semester_status
             FROM Enrollment e
             JOIN ClassSection cs ON cs.section_id = e.section_id
             JOIN Course c        ON c.course_id   = cs.course_id
             JOIN Semester sem    ON sem.semester_id = cs.semester_id
             WHERE e.student_id = :sid AND e.status = \'Enrolled\'
             ORDER BY sem.start_date DESC, c.course_code ASC'
        );
        $stmt->execute([':sid' => $studentId]);
        return $stmt->fetchAll();
    }

    // ─────────────────────────────────────────────────────────
    // Feasibility / required GPA
    // ─────────────────────────────────────────────────────────

    public static function analyze(array $profile, float $target): array {
        $target   = max(0.0, min(4.0, $target));
        $credits  = (int)$profile['base_credits'];
        $points   = (float)$profile['base_points'];
        $remaining= (int)$profile['remaining_credits'];
        $current  = $profile['current_gpa'];

        if ($credits === 0 && $remaining === 0) {
            return [
                'target' => $target, 'current_gpa' => null, 'required_future_gpa' => null,
                'raw_required_future_gpa' => null, 'max_possible_gpa' => null,
                'feasibility' => 'no_data', 'is_achieved' => false,
                'is_achievable' => false, 'gap' => null,
                'projected_cum_gpa' => null,
                'formula_numerator' => 0, 'formula_denominator' => 0,
            ];
        }

        if ($remaining <= 0) {
            $achieved = $current !== null && $current >= $target - 0.0001;
            return [
                'target' => $target, 'current_gpa' => $current, 'required_future_gpa' => null,
                'raw_required_future_gpa' => null, 'max_possible_gpa' => $current,
                'feasibility' => $achieved ? 'achieved' : 'no_future',
                'is_achieved' => $achieved, 'is_achievable' => $achieved,
                'gap' => $current !== null ? round($target - $current, 2) : null,
                'projected_cum_gpa' => $current,
                'formula_numerator' => 0, 'formula_denominator' => 0,
            ];
        }

        $denominator = $credits + $remaining;
        $numerator   = $target * $denominator - $points;
        $rawRequired = $denominator > 0 ? $numerator / $remaining : null;
        $required    = $rawRequired !== null ? min(4.0, max(0.0, $rawRequired)) : null;

        // The goal is a cumulative GPA over every credit, so it is judged by what the remaining
        // credits must average, never by the current GPA alone. "achieved" means even the lowest
        // passing grade everywhere would still reach it.
        $max = $profile['max_possible_gpa'];
        if ($current === null) {
            $feasibility = $target <= 4.0 ? 'achievable' : 'unachievable';
        } elseif ($rawRequired !== null && $rawRequired <= self::PASS_GRADE_POINT) {
            $feasibility = 'achieved';
        } elseif ($rawRequired !== null && $rawRequired > 4.0) {
            $feasibility = 'unachievable';
        } elseif ($rawRequired !== null && $rawRequired >= 3.70) {
            $feasibility = 'very_difficult';
        } elseif ($rawRequired !== null && $rawRequired >= 3.20) {
            $feasibility = 'difficult';
        } else {
            $feasibility = 'achievable';
        }

        $assumed   = $feasibility === 'achieved' ? max((float)$required, self::PASS_GRADE_POINT) : (float)($required ?? 0);
        $projected = ($points + $assumed * $remaining) / max(1, $denominator);

        return [
            'target'                 => $target,
            'current_gpa'            => $current,
            'required_future_gpa'    => $required,
            'raw_required_future_gpa'=> $rawRequired !== null ? round($rawRequired, 4) : null,
            'max_possible_gpa'       => $max,
            'feasibility'            => $feasibility,
            'is_achieved'            => $feasibility === 'achieved',
            'is_achievable'          => $feasibility !== 'unachievable',
            'gap'                    => $current !== null ? round($target - $current, 2) : null,
            'projected_cum_gpa'      => round($projected, 2),
            'formula_numerator'      => round($numerator, 4),
            'formula_denominator'    => $remaining,
        ];
    }

    // ─────────────────────────────────────────────────────────
    // Roadmap
    // ─────────────────────────────────────────────────────────

    public static function buildRoadmap(array $profile, array $analysis, ?int $semCredits = null, int $currentSemId = 0, int $currentSemCredits = 0, string $currentSemLabel = ''): array {
        $remaining = (int)$profile['remaining_credits'];
        if ($remaining <= 0) return [];

        $semCredits = $semCredits ?: self::planSemesterCredits();
        $semCredits = max(3, min(30, $semCredits));

        $count = max(1, (int)ceil($remaining / $semCredits));
        $count = min(10, $count);
        $base  = intdiv($remaining, $count);
        $extra = $remaining % $count;
        $chunks = [];
        for ($i = 0; $i < $count; $i++) {
            $chunks[] = $base + ($i < $extra ? 1 : 0);
        }
        // Avoid a last 1-credit semester when possible.
        if (count($chunks) > 1 && $chunks[count($chunks) - 1] < 3) {
            $need = 3 - $chunks[count($chunks) - 1];
            for ($i = count($chunks) - 2; $i >= 0 && $need > 0; $i--) {
                $take = min($need, $chunks[$i] - 3);
                $chunks[$i] -= $take;
                $chunks[count($chunks) - 1] += $take;
                $need -= $take;
            }
        }

        $required = (float)($analysis['required_future_gpa'] ?? 0);
        if (($analysis['feasibility'] ?? '') === 'achieved') {
            $required = (float)($profile['current_gpa'] ?? $analysis['target']);
        }
        $required = max(0.0, min(4.0, $required));

        $targets = self::allocateTargets($required, $chunks);

        $rows       = [];
        $runPoints  = (float)$profile['base_points'];
        $runCredits = (int)$profile['base_credits'];

        foreach ($chunks as $i => $credits) {
            $cum = ($runPoints + $targets[$i] * $credits) / max(1, $runCredits + $credits);
            $label = $i === 0 && $currentSemCredits > 0
                ? 'Học kỳ hiện tại' . ($currentSemLabel !== '' ? ' · ' . $currentSemLabel : '')
                : 'Kế hoạch kỳ ' . ($i + 1);
            $rows[] = [
                'index'         => $i + 1,
                'label'         => $label,
                'credits'       => $credits,
                'target_gpa'    => round($targets[$i], 2),
                'projected_cum' => round($cum, 2),
                'reaches_target'=> $cum >= $analysis['target'] - 0.005,
            ];
            $runPoints  += $targets[$i] * $credits;
            $runCredits += $credits;
        }

        return $rows;
    }

    /**
     * Distribute the required weighted points across semesters with a slight
     * ramp (lighter earlier, stronger later), then correct the total exactly.
     */
    public static function allocateTargets(float $required, array $creditsBySemester): array {
        $n = count($creditsBySemester);
        if ($n === 0) return [];
        $required = max(0.0, min(4.0, $required));

        $factors = [];
        for ($i = 0; $i < $n; $i++) {
            $t = $n > 1 ? $i / ($n - 1) : 0.0;
            $factors[$i] = 0.97 + 0.06 * $t;
        }

        $targets = [];
        foreach ($creditsBySemester as $i => $crd) {
            $targets[$i] = max(0.0, min(4.0, $required * $factors[$i]));
        }

        $totalCredits = array_sum($creditsBySemester);
        $neededPoints = $required * $totalCredits;

        for ($iter = 0; $iter < 12; $iter++) {
            $points = 0.0;
            foreach ($targets as $i => $t) {
                $points += $t * $creditsBySemester[$i];
            }
            $diff = $neededPoints - $points;
            if (abs($diff) < 0.001) break;

            $adjustable = [];
            foreach ($targets as $i => $t) {
                if ($t > 0.005 && $t < 3.995) $adjustable[] = $i;
            }
            if (empty($adjustable)) break;

            $adjustableCredits = 0;
            foreach ($adjustable as $i) $adjustableCredits += $creditsBySemester[$i];
            if ($adjustableCredits <= 0) break;

            $deltaPerCredit = $diff / $adjustableCredits;
            foreach ($adjustable as $i) {
                $targets[$i] = max(0.0, min(4.0, $targets[$i] + $deltaPerCredit));
            }
        }

        return $targets;
    }

    // ─────────────────────────────────────────────────────────
    // Upcoming courses and recommended grades
    // ─────────────────────────────────────────────────────────

    public static function getPlanningCourses(string $studentId): array {
        $pdo   = get_db();
        $scale = GpaPlanner::getGradeScale();
        $excl  = self::excludedCodes();

        $current = [];
        $stmt = $pdo->prepare(
            'SELECT e.enrollment_id, c.course_id, c.course_code, c.course_name, c.credits,
                    cs.section_code, sem.semester_name, sem.academic_year, sem.status AS semester_status,
                    sem.semester_id
             FROM Enrollment e
             JOIN ClassSection cs ON cs.section_id = e.section_id
             JOIN Course c        ON c.course_id   = cs.course_id
             JOIN Semester sem    ON sem.semester_id = cs.semester_id
             WHERE e.student_id = :sid AND e.status = \'Enrolled\'
             ORDER BY sem.start_date DESC, c.course_code ASC'
        );
        $stmt->execute([':sid' => $studentId]);
        foreach ($stmt->fetchAll() as $row) {
            if (in_array(strtoupper($row['course_code']), $excl, true)) continue;
            $row['is_enrolled'] = true;
            $current[strtoupper($row['course_code'])] = $row;
        }

        $future = [];
        $stmt = $pdo->prepare(
            'SELECT c.course_id, c.course_code, c.course_name, c.credits,
                    cc.semester_recommended, cc.course_type
             FROM Student s
             JOIN Department d ON d.department_id = s.department_id
             JOIN Curriculum cur ON cur.major_code = d.department_code
                 AND cur.admission_year = s.admission_year
             JOIN CurriculumCourse cc ON cc.curriculum_id = cur.curriculum_id
             JOIN Course c ON c.course_id = cc.course_id
             WHERE s.student_id = :sid
               AND c.is_active = TRUE
               AND c.course_id NOT IN (
                   SELECT cs2.course_id
                   FROM Enrollment e2
                   JOIN ClassSection cs2 ON cs2.section_id = e2.section_id
                   WHERE e2.student_id = :sid2
                     AND e2.status IN (\'Completed\', \'Enrolled\')
               )
             ORDER BY cc.semester_recommended ASC, c.course_code ASC'
        );
        $stmt->execute([':sid' => $studentId, ':sid2' => $studentId]);
        foreach ($stmt->fetchAll() as $row) {
            if (in_array(strtoupper($row['course_code']), $excl, true)) continue;
            $row['is_enrolled'] = false;
            $future[strtoupper($row['course_code'])] = $row;
        }

        return array_merge(array_values($current), array_values($future));
    }

    /**
     * One suggested letter per course (GpaForecast::suggest over the whole
     * graduation scope) so the cumulative target is met with the least effort.
     * Row shape is unchanged for the page, the narrative and the chat assistant.
     */
    public static function recommendCourseGrades(array $profile, array $analysis, array $courses): array {
        $scale   = GpaPlanner::getGradeScale();
        $target  = (float)($analysis['target'] ?? 0);
        $base    = ['credits' => (int)$profile['base_credits'], 'points' => (float)$profile['base_points']];
        $engine  = self::forecastCourses($profile, $courses, 'graduation', []);
        $sugg    = GpaForecast::suggest($base, $engine, $target, $scale, self::coursePassGpa());

        $byLetter = [];
        foreach ($scale as $row) $byLetter[$row['letter_grade']] = $row;

        $rows = [];
        foreach ($engine as $c) {
            $letter = $sugg['picks'][$c['code']] ?? null;
            if ($letter === null || !isset($byLetter[$letter])) continue;
            $tier    = $byLetter[$letter];
            $gp      = (float)$tier['grade_point'];
            $enrolled = !empty($c['is_enrolled']);
            $points  = $gp * (int)$c['credits'];

            $reason = match ($sugg['status']) {
                'achieved'     => 'Mục tiêu đã đạt: chỉ cần giữ điểm sàn ' . $letter . ' (' . number_format($gp, 1) . ').',
                'unachievable' => 'Mục tiêu vượt mức tối đa có thể; cần cố gắng tối đa ' . $letter . ' (' . number_format($gp, 1) . ') ở mọi môn.',
                default        => ($enrolled ? 'Môn đang theo học' : 'Môn chưa hoàn thành')
                    . ': trong tổ hợp điểm gợi ý ít tốn sức nhất, môn này nên đạt ' . $letter
                    . ' (' . number_format($gp, 1) . '), góp ' . number_format($points, 1) . ' điểm tín chỉ.',
            };

            $rows[] = [
                'course_code'   => $c['code'],
                'course_name'   => $c['name'],
                'credits'       => (int)$c['credits'],
                'is_enrolled'   => $enrolled,
                'semester'      => (string)($c['semester'] ?? ''),
                'target_letter' => $letter,
                'target_gpa'    => $gp,
                'min_score_100' => (float)$tier['min_score'] * 10,
                'priority'      => ($enrolled || $gp >= 3.5) ? 'Cao' : 'Trung bình',
                'reason'        => $reason,
            ];
        }

        usort($rows, static fn($a, $b) => ($b['is_enrolled'] <=> $a['is_enrolled'])
            ?: strcmp($a['course_code'], $b['course_code']));
        return $rows;
    }

    // ─────────────────────────────────────────────────────────
    // Retake simulation
    // ─────────────────────────────────────────────────────────

    /**
     * Apply one improvement to a base state.
     */
    public static function applyImprovement(array $profile, array &$state, string $courseCode, float $newGp, string $policy): array {
        $code   = strtoupper($courseCode);
        $groups = $profile['groups'];
        if (!isset($groups[$code])) {
            return ['ok' => false, 'message' => 'Môn học không có trong hồ sơ.'];
        }
        $g       = $groups[$code];
        $credits = (int)$g['credits'];

        if ($policy === self::POLICY_COUNT_ALL) {
            $state['points']  += $newGp * $credits;
            $state['credits'] += $credits;
            $state['extra_credits'] += $credits;
            return ['ok' => true, 'message' => 'Thêm một lần học mới (' . $credits . ' TC).'];
        }

        if ($policy === self::POLICY_REPLACE) {
            $old = (float)$g['last']['grade_point'];
            $state['points'] += ($newGp - $old) * $credits;
            return ['ok' => true, 'message' => 'Thay điểm lần học gần nhất (' . number_format($old, 1) . ' → ' . number_format($newGp, 1) . ').'];
        }

        // best
        $old = (float)$g['best_gpa'];
        if ($newGp > $old) {
            $state['points'] += ($newGp - $old) * $credits;
            return ['ok' => true, 'message' => 'Cải thiện điểm cao nhất (' . number_format($old, 1) . ' → ' . number_format($newGp, 1) . ').'];
        }
        return ['ok' => true, 'message' => 'Điểm mới không cao hơn điểm tốt nhất hiện tại; GPA không đổi.'];
    }

    public static function simulateImprovement(array $profile, string $courseCode, float $newGp, ?float $futureGpa = null, ?float $target = null): array {
        $policy = $profile['policy'];
        $state  = [
            'credits' => (int)$profile['base_credits'],
            'points'  => (float)$profile['base_points'],
            'extra_credits' => 0,
        ];
        $applied = self::applyImprovement($profile, $state, $courseCode, $newGp, $policy);
        if (!$applied['ok']) return $applied + ['new_gpa' => $profile['current_gpa'], 'delta' => 0.0];

        $remaining = (int)$profile['remaining_credits'];
        $newGpa    = $state['credits'] > 0 ? round($state['points'] / $state['credits'], 2) : null;
        $delta     = ($newGpa !== null && $profile['current_gpa'] !== null)
            ? round($newGpa - $profile['current_gpa'], 2) : 0.0;

        $maxAfter = ($state['credits'] + $remaining) > 0
            ? round(($state['points'] + 4.0 * $remaining) / ($state['credits'] + $remaining), 2) : null;

        $future = $futureGpa ?? ($profile['current_gpa'] ?? 0.0);
        $expected = ($state['credits'] + $remaining) > 0
            ? round(($state['points'] + $future * $remaining) / ($state['credits'] + $remaining), 2) : null;

        $requiredAfter = null;
        if ($target !== null && $remaining > 0) {
            $requiredAfter = round(($target * ($state['credits'] + $remaining) - $state['points']) / $remaining, 3);
        }

        return [
            'ok'            => true,
            'message'       => $applied['message'],
            'new_gpa'       => $newGpa,
            'delta'         => $delta,
            'new_credits'   => $state['credits'],
            'extra_credits' => $state['extra_credits'],
            'max_after'     => $maxAfter,
            'expected_gpa'  => $expected,
            'required_after'=> $requiredAfter,
        ];
    }

    /**
     * Apply a set of improvements and evaluate the expected graduation GPA.
     */
    public static function simulateScenario(array $profile, array $improvements, float $futureGpa, float $target): array {
        $policy = $profile['policy'];
        $state  = [
            'credits' => (int)$profile['base_credits'],
            'points'  => (float)$profile['base_points'],
            'extra_credits' => 0,
        ];
        $remaining = (int)$profile['remaining_credits'];
        $seen = [];
        $applied = [];

        foreach ($improvements as $imp) {
            $code = strtoupper((string)($imp['course_code'] ?? ''));
            $gp   = (float)($imp['new_gpa'] ?? 0);
            if ($code === '' || isset($seen[$code])) continue;
            if ($gp < 0 || $gp > 4) continue;
            if (!isset($profile['groups'][$code])) continue;
            $seen[$code] = true;
            $res = self::applyImprovement($profile, $state, $code, $gp, $policy);
            if ($res['ok']) {
                $applied[] = [
                    'course_code' => $profile['groups'][$code]['course_code'],
                    'course_name' => $profile['groups'][$code]['course_name'],
                    'old_letter'  => $profile['groups'][$code]['best_letter'],
                    'new_gpa'     => round($gp, 1),
                ];
            }
        }

        $totalCredits = $state['credits'] + $remaining;
        $expected     = $totalCredits > 0
            ? round(($state['points'] + $futureGpa * $remaining) / $totalCredits, 2)
            : null;
        $requiredFuture = $remaining > 0
            ? round(($target * $totalCredits - $state['points']) / $remaining, 3)
            : null;
        $maxAfter = $totalCredits > 0
            ? round(($state['points'] + 4.0 * $remaining) / $totalCredits, 2)
            : null;

        $feasibility = 'achievable';
        if ($requiredFuture === null) {
            $feasibility = ($expected !== null && $expected >= $target - 0.0001) ? 'achieved' : 'no_future';
        } elseif ($requiredFuture <= self::PASS_GRADE_POINT) {
            $feasibility = 'achieved';
        } elseif ($requiredFuture > 4.0) {
            $feasibility = 'unachievable';
        } elseif ($requiredFuture >= 3.70) {
            $feasibility = 'very_difficult';
        } elseif ($requiredFuture >= 3.20) {
            $feasibility = 'difficult';
        }

        return [
            'target'              => $target,
            'future_gpa'          => round($futureGpa, 2),
            'improvements'        => $applied,
            'improvement_count'   => count($applied),
            'improvement_credits' => array_sum(array_map(
                static fn($i) => (int)($profile['groups'][strtoupper($i['course_code'])]['credits'] ?? 0),
                $applied
            )),
            'extra_credits'       => $state['extra_credits'],
            'total_future_credits'=> $remaining,
            'current_gpa'         => $profile['current_gpa'],
            'post_retake_gpa'     => $state['credits'] > 0 ? round($state['points'] / $state['credits'], 2) : null,
            'expected_gpa'        => $expected,
            'required_future_gpa' => $requiredFuture,
            'max_possible_gpa'    => $maxAfter,
            'feasibility'         => $feasibility,
            'is_achievable'       => $feasibility !== 'unachievable',
        ];
    }

    // ─────────────────────────────────────────────────────────
    // Retake candidates / priority
    // ─────────────────────────────────────────────────────────

    public static function getRetakeCandidates(array $profile, array $analysis): array {
        $scale   = GpaPlanner::getGradeScale();
        $passGpa = (float)$profile['pass_gpa'];
        $allowed = (float)$profile['retake_max_gpa'];
        $policy  = $profile['policy'];

        $optionLetters = ['C', 'B', 'B+', 'A', 'A+'];
        $optionTiers   = [];
        foreach ($optionLetters as $letter) {
            $gp = self::gradePointForLetter($letter, $scale);
            if ($gp !== null && $gp >= $passGpa) {
                $row = null;
                foreach ($scale as $s) if ($s['letter_grade'] === $letter) { $row = $s; break; }
                $optionTiers[] = [
                    'letter'    => $letter,
                    'gpa_point' => $gp,
                    'min_score' => (float)($row['min_score'] ?? 0) * 10,
                ];
            }
        }

        $futureAssumption = ($analysis['feasibility'] ?? '') === 'achieved'
            ? (float)($profile['current_gpa'] ?? 0)
            : min(4.0, max(0.0, (float)($analysis['required_future_gpa'] ?? 4.0)));

        $candidates = [];
        foreach ($profile['groups'] as $code => $g) {
            if (!$g['counts_gpa']) continue;
            if ($g['best_gpa'] >= $passGpa) continue;

            $eligible = $g['course_active'] && $g['best_gpa'] < $allowed;
            $options  = [];
            $deltaA   = 0.0;
            $deltaMax = 0.0;
            foreach ($optionTiers as $tier) {
                if ($tier['gpa_point'] <= $g['best_gpa'] + 0.001) continue;
                $sim = self::simulateImprovement($profile, $code, $tier['gpa_point'], $futureAssumption, $analysis['target']);
                $options[] = [
                    'letter'       => $tier['letter'],
                    'gpa_point'    => $tier['gpa_point'],
                    'min_score'    => $tier['min_score'],
                    'delta'        => $sim['delta'],
                    'new_gpa'      => $sim['new_gpa'],
                    'expected_gpa' => $sim['expected_gpa'],
                    'required_after' => $sim['required_after'],
                    'max_after'    => $sim['max_after'],
                ];
                if ($tier['letter'] === 'A')   $deltaA   = (float)$sim['delta'];
                if ($tier['letter'] === 'A+')  $deltaMax = (float)$sim['delta'];
            }

            $candidates[] = [
                'course_code'   => $g['course_code'],
                'course_name'   => $g['course_name'],
                'credits'       => (int)$g['credits'],
                'best_letter'   => $g['best_letter'],
                'best_gpa'      => (float)$g['best_gpa'],
                'attempts'      => $g['attempts'],
                'attempt_count' => count($g['attempts']),
                'eligible'      => $eligible,
                'options'       => $options,
                'delta_a'       => $deltaA,
                'delta_max'     => $deltaMax,
                'required_for_target' => false,
                'priority'      => 'Không đủ điều kiện',
                'reason'        => $eligible
                    ? 'Điểm hiện tại thấp hơn ngưỡng cải thiện.'
                    : 'Điểm hiện tại không thuộc diện được cải thiện theo cấu hình hiện hành.',
            ];
        }

        // Greedy: which retakes are actually needed to make the target possible?
        $maxNoRetake = $profile['max_possible_gpa'];
        $target      = (float)$analysis['target'];
        $feasibleByFuture = $maxNoRetake !== null && $maxNoRetake >= $target - 0.001;
        $already     = ($analysis['feasibility'] ?? '') === 'achieved';

        $reachableWithAll = $already || $feasibleByFuture;

        if (!$already && !$feasibleByFuture) {
            $eligible = array_values(array_filter($candidates, static fn($c) => $c['eligible']));
            usort($eligible, static fn($a, $b) => $b['delta_max'] <=> $a['delta_max']);

            $state = [
                'credits' => (int)$profile['base_credits'],
                'points'  => (float)$profile['base_points'],
                'extra_credits' => 0,
            ];
            $neededCodes = [];
            foreach ($eligible as $c) {
                self::applyImprovement($profile, $state, $c['course_code'], 4.0, $policy);
                $neededCodes[strtoupper($c['course_code'])] = true;
                $maxAfter = ($state['credits'] + $profile['remaining_credits']) > 0
                    ? ($state['points'] + 4.0 * $profile['remaining_credits']) / ($state['credits'] + $profile['remaining_credits'])
                    : 0;
                if ($maxAfter >= $target - 0.001) { $reachableWithAll = true; break; }
            }
            foreach ($candidates as &$c) {
                if (isset($neededCodes[strtoupper($c['course_code'])])) {
                    $c['required_for_target'] = true;
                }
            }
            unset($c);
        }

        // Priority labels and reasons.
        foreach ($candidates as &$c) {
            if (!$c['eligible']) {
                $c['priority'] = 'Không đủ điều kiện';
                $c['reason']   = 'Điểm hiện tại không thuộc diện được cải thiện theo cấu hình hiện hành.';
            } elseif ($c['required_for_target'] && $reachableWithAll) {
                $c['priority'] = 'Rất nên cải thiện';
                $c['reason']   = 'Cần cải thiện môn này để mục tiêu GPA trở nên khả thi về mặt toán học.';
            } elseif ($c['required_for_target']) {
                $c['priority'] = 'Cần cải thiện (chưa đủ)';
                $c['reason']   = 'Môn này nằm trong nhóm cải thiện cần thiết, nhưng ngay cả khi cải thiện tất cả '
                    . 'môn đủ điều kiện lên A+, GPA tối đa vẫn có thể chưa đạt mục tiêu. Cần điều chỉnh mục tiêu hoặc tăng tín chỉ.';
            } elseif ($already) {
                $c['priority'] = 'Không cần ưu tiên';
                $c['reason']   = 'Mục tiêu đã đạt; cải thiện môn này chỉ giúp tăng GPA đệm thêm '
                    . number_format($c['delta_a'], 2) . '.';
            } elseif ($feasibleByFuture) {
                $c['priority'] = $c['delta_a'] >= 0.05 ? 'Nên cải thiện' : 'Không cần ưu tiên';
                $c['reason']   = 'Mục tiêu đã khả thi nếu các tín chỉ còn lại đạt GPA yêu cầu. '
                    . 'Cải thiện môn này làm GPA tăng thêm ' . number_format($c['delta_a'], 2) . '.';
            } else {
                $c['priority'] = 'Không cần ưu tiên';
                $c['reason']   = 'Không nằm trong nhóm cải thiện tối thiểu cần thiết; lợi ích GPA dự kiến '
                    . number_format($c['delta_a'], 2) . '.';
            }
        }
        unset($c);

        // Sort: required first, then eligible with highest benefit, then ineligible.
        usort($candidates, static function ($a, $b) {
            if ($a['required_for_target'] !== $b['required_for_target']) {
                return $b['required_for_target'] <=> $a['required_for_target'];
            }
            if ($a['eligible'] !== $b['eligible']) return $b['eligible'] <=> $a['eligible'];
            return $b['delta_max'] <=> $a['delta_max'];
        });

        return $candidates;
    }

    // ─────────────────────────────────────────────────────────
    // Rule-based question answering
    // ─────────────────────────────────────────────────────────

    public static function normalizeQuestion(string $q): string {
        $q = mb_strtolower(trim($q), 'UTF-8');
        $map = [
            'à'=>'a','á'=>'a','ạ'=>'a','ả'=>'a','ã'=>'a','â'=>'a','ầ'=>'a','ấ'=>'a','ậ'=>'a','ẩ'=>'a','ẫ'=>'a','ă'=>'a','ằ'=>'a','ắ'=>'a','ặ'=>'a','ẳ'=>'a','ẵ'=>'a',
            'è'=>'e','é'=>'e','ẹ'=>'e','ẻ'=>'e','ẽ'=>'e','ê'=>'e','ề'=>'e','ế'=>'e','ệ'=>'e','ể'=>'e','ễ'=>'e',
            'ì'=>'i','í'=>'i','ị'=>'i','ỉ'=>'i','ĩ'=>'i',
            'ò'=>'o','ó'=>'o','ọ'=>'o','ỏ'=>'o','õ'=>'o','ô'=>'o','ồ'=>'o','ố'=>'o','ộ'=>'o','ổ'=>'o','ỗ'=>'o','ơ'=>'o','ờ'=>'o','ớ'=>'o','ợ'=>'o','ở'=>'o','ỡ'=>'o',
            'ù'=>'u','ú'=>'u','ụ'=>'u','ủ'=>'u','ũ'=>'u','ư'=>'u','ừ'=>'u','ứ'=>'u','ự'=>'u','ử'=>'u','ữ'=>'u',
            'ỳ'=>'y','ý'=>'y','ỵ'=>'y','ỷ'=>'y','ỹ'=>'y',
            'đ'=>'d',
        ];
        return strtr($q, $map);
    }

    public static function extractTarget(string $question, float $fallback): float {
        $norm = self::normalizeQuestion($question);
        if (preg_match('/(?:gpa|muc tieu|dat|duoc|khoang)\s*(?:la|khoang|tam)?\s*([0-4](?:[.,]\d{1,2})?)/u', $norm, $m)) {
            $val = (float)str_replace(',', '.', $m[1]);
            if ($val >= 0 && $val <= 4) return $val;
        }
        if (preg_match_all('/\b([0-3][.,]\d{1,2}|4[.,]0{1,2})\b/u', $norm, $m)) {
            foreach ($m[1] as $raw) {
                $val = (float)str_replace(',', '.', $raw);
                if ($val >= 0 && $val <= 4) return $val;
            }
        }
        return $fallback;
    }

    /** "đạt A", "được B+" … → letter grade, or null. $norm is the accent-free lower-case question. */
    public static function extractLetter(string $norm): ?string {
        if (preg_match('/(?:dat|duoc|lay|nhan|bang|get|score|with)\s+(a\+|a|b\+|b|c\+|c|d\+|d)(?![a-z0-9+])/u', $norm, $m)) {
            return strtoupper($m[1]);
        }
        return null;
    }

    /** Placeholder 3-credit slots when the caller gives no course list. */
    private static function remainingSlots(int $credits): array {
        $rows = [];
        for ($i = 1; $credits > 0; $i++) {
            $cr = min(3, $credits);
            $rows[] = ['code' => 'REMAINING-' . $i, 'name' => 'Tín chỉ còn lại', 'credits' => $cr, 'is_enrolled' => false];
            $credits -= $cr;
        }
        return $rows;
    }

    /** "6 TC A · 30 TC B+ · …" from suggested picks, highest grade first. */
    private static function describePicks(array $picks, array $courses, array $scale): string {
        $credits = [];
        foreach ($courses as $c) {
            $letter = $picks[$c['code']] ?? null;
            if ($letter !== null) $credits[$letter] = ($credits[$letter] ?? 0) + (int)$c['credits'];
        }
        uksort($credits, static fn($x, $y) => (self::gradePointForLetter($y, $scale) ?? 0) <=> (self::gradePointForLetter($x, $scale) ?? 0));
        $parts = [];
        foreach ($credits as $letter => $cr) $parts[] = $cr . ' TC đạt ' . $letter;
        return implode(' · ', $parts);
    }

    /** "giữa B (3.0) và B+ (3.5)" for a required average. */
    private static function describeAverage(float $avg, array $scale): string {
        $rows = $scale;
        usort($rows, static fn($x, $y) => (float)$x['grade_point'] <=> (float)$y['grade_point']);
        $below = null; $above = null;
        foreach ($rows as $r) {
            $gp = (float)$r['grade_point'];
            if ($gp <= $avg + 1e-9) $below = $r;
            if ($gp >= $avg - 1e-9) { $above = $r; break; }
        }
        $fmt = static fn($r) => $r['letter_grade'] . ' (' . number_format((float)$r['grade_point'], 1) . ')';
        if ($below === null || $above === null) return '';
        if ($below['letter_grade'] === $above['letter_grade']) return 'tương đương ' . $fmt($above);
        return 'khoảng giữa ' . $fmt($below) . ' và ' . $fmt($above);
    }

    /**
     * Rule-based assistant. Every number comes from the same engine as the forecast table
     * (GpaForecast), so an answer never contradicts the page.
     *
     * $ctx (optional): 'courses' => graduation-scope course rows, 'scale' => GradeScale rows,
     *                  'floor_gp' => lowest passing grade point.
     *
     * @return array ['answer' => string, 'intent' => string, 'target' => float]
     */
    public static function answerQuestion(string $question, array $profile, array $analysis, array $roadmap, array $candidates, array $courseRecs, float $currentTarget, array $ctx = []): array {
        $norm      = self::normalizeQuestion($question);
        $target    = self::extractTarget($question, $currentTarget);
        $hasTarget = self::extractTarget($question, -1.0) >= 0.0;

        $scale   = $ctx['scale'] ?? GpaPlanner::getGradeScale();
        $floor   = (float)($ctx['floor_gp'] ?? self::coursePassGpa());
        $courses = $ctx['courses'] ?? self::remainingSlots((int)$profile['remaining_credits']);
        $base    = ['credits' => (int)$profile['base_credits'], 'points' => (float)$profile['base_points']];
        $remaining = (int)$profile['remaining_credits'];

        $letter   = self::extractLetter($norm);
        $wholeSet = (bool)preg_match('/tat ca|toan bo|\bhet\b|moi mon|con lai|\ball\b|every|remaining/u', $norm);

        if ($letter !== null && $wholeSet) {
            $intent = 'what_if_letter';
        } elseif (preg_match('/hay tap trung|tap trung hay|diem d hay|hay cai thien|so sanh|compare|or focus|focus on|which is better/u', $norm)) {
            $intent = 'compare';
        } elseif (preg_match('/ky toi|hoc ky toi|ky sau|ky nay|next semester|this semester|muc tieu ky/u', $norm)) {
            $intent = 'next';
        } elseif (preg_match('/hoc lai|thi lai|cai thien|mon nao|diem d|diem f|retake|improve/u', $norm)) {
            $intent = 'retake';
        } elseif ($hasTarget || preg_match('/tot nghiep|lam sao|can lam gi|kha thi|co the|duoc khong|dat duoc|muc tieu|gpa|graduate|possible|how can|can i/u', $norm)) {
            $intent = 'feasibility';
        } else {
            $intent = 'summary';
        }

        $fmt = static fn($v) => $v === null ? '—' : number_format((float)$v, 2);
        $feasLabel = static fn(?string $f) => [
            'achieved' => 'đã chắc chắn đạt', 'achievable' => 'khả thi',
            'difficult' => 'khó – cần nỗ lực cao', 'very_difficult' => 'rất khó',
            'unachievable' => 'không thể đạt nếu không cải thiện điểm cũ hoặc hạ mục tiêu',
            'no_future' => 'không còn tín chỉ kế hoạch', 'no_data' => 'chưa có dữ liệu',
        ][$f] ?? (string)$f;
        $requiredText = static function (array $an) use ($fmt): string {
            if ($an['raw_required_future_gpa'] !== null && $an['raw_required_future_gpa'] > 4.0) return '> 4.00';
            return $fmt($an['required_future_gpa']);
        };

        $lines = [];
        $lines[] = '📊 Dữ liệu thực tế: GPA hiện tại ' . $fmt($profile['current_gpa']) . '/4.00'
            . ' · ' . $profile['graduation_earned'] . '/' . $profile['required_credits'] . ' TC đã hoàn thành'
            . ' · còn ' . $remaining . ' TC.';

        if ($intent === 'what_if_letter') {
            $gp   = self::gradePointForLetter($letter, $scale);
            $all  = static fn(string $l) => array_fill_keys(array_column($courses, 'code'), $l);
            $ev   = GpaForecast::evaluate($base, $courses, $all($letter), $target, $scale);
            $topL = null;
            foreach ($scale as $row) {
                if ($topL === null || (float)$row['grade_point'] > (float)self::gradePointForLetter($topL, $scale)) $topL = $row['letter_grade'];
            }
            $evTop = GpaForecast::evaluate($base, $courses, $all($topL), $target, $scale);
            $an    = self::analyze($profile, $target);

            $line = '🧮 Tính toán: nếu toàn bộ ' . $remaining . ' TC còn lại đạt ' . $letter . ' (' . number_format((float)$gp, 1)
                . '), GPA tốt nghiệp dự kiến là ' . $fmt($ev['gpa']) . ' → '
                . ($ev['meets'] ? 'đạt' : 'chưa đạt') . ' mục tiêu ' . $fmt($target) . '.';
            if ($letter !== $topL) {
                $line .= ' Nếu đạt ' . $topL . ' (' . number_format((float)self::gradePointForLetter($topL, $scale), 1)
                    . ') ở mọi môn: ' . $fmt($evTop['gpa']) . ' (mức tối đa).';
            }
            $lines[] = $line;
            $enrolledCr = array_sum(array_map(static fn($c) => !empty($c['is_enrolled']) ? (int)$c['credits'] : 0, $courses));
            if ($enrolledCr > 0) {
                $lines[] = '🧮 Riêng học kỳ này (' . $enrolledCr . ' TC đang học) đạt ' . $letter . ' thì GPA học kỳ là ' . number_format((float)$gp, 2) . '.';
            }
            if ($ev['meets']) {
                $lines[] = '💡 Khuyến nghị: mức ' . $letter . ' vượt yêu cầu; để đạt ' . $fmt($target) . ' bạn chỉ cần trung bình '
                    . $requiredText($an) . ' trên các tín chỉ còn lại ' . ($requiredText($an) !== '—' ? '(' . self::describeAverage((float)$an['required_future_gpa'], $scale) . ')' : '') . '.';
            } elseif ($evTop['meets']) {
                $lines[] = '💡 Khuyến nghị: ' . $letter . ' ở mọi môn chưa đủ cho mục tiêu ' . $fmt($target)
                    . '; cần trung bình ' . $requiredText($an) . ' (' . self::describeAverage((float)$an['required_future_gpa'], $scale) . ') trên phần còn lại.';
            } else {
                $lines[] = '💡 Khuyến nghị: mục tiêu ' . $fmt($target) . ' không thể đạt chỉ với các tín chỉ còn lại (tối đa '
                    . $fmt($evTop['gpa']) . '); hãy cải thiện điểm môn cũ hoặc chọn mục tiêu thấp hơn.';
            }
        } elseif ($intent === 'compare') {
            $eligible = array_values(array_filter($candidates, static fn($c) => $c['eligible']));
            $bestDelta = 0.0;
            $bestCode  = null;
            foreach ($eligible as $c) {
                $aOpt = null;
                foreach ($c['options'] as $opt) if ($opt['letter'] === 'A') $aOpt = $opt;
                if ($aOpt && $aOpt['delta'] > $bestDelta) { $bestDelta = $aOpt['delta']; $bestCode = $c['course_code']; }
            }
            $rem = max(1, $remaining);
            $futureGain = round(0.10 * $rem / max(1, $profile['base_credits'] + $rem), 2);
            if ($bestCode) {
                $lines[] = '🧮 Tính toán: cải thiện ' . $bestCode . ' lên A giúp GPA tăng ~' . $fmt($bestDelta)
                    . '; nâng GPA trung bình các tín chỉ còn lại thêm 0.10 giúp GPA cuối tăng ~' . $fmt($futureGain) . '.';
                $lines[] = '💡 Khuyến nghị: ưu tiên cải thiện ' . $bestCode . ' nếu mục tiêu cần độ dự phòng; sau đó tập trung các môn còn lại.';
            } else {
                $lines[] = '🧮 Tính toán: hiện không có môn cũ nào đủ điều kiện cải thiện theo chính sách "' . $profile['policy_label']
                    . '"; mỗi 0.10 nâng được ở GPA trung bình các tín chỉ còn lại giúp GPA cuối tăng ~' . $fmt($futureGain) . '.';
                $lines[] = '💡 Khuyến nghị: tập trung vào các môn còn lại.';
            }
        } elseif ($intent === 'next') {
            $an  = self::analyze($profile, $target);
            $sug = GpaForecast::suggest($base, $courses, $target, $scale, $floor);
            $semRows = array_values(array_filter($courses, static fn($c) => !empty($c['is_enrolled'])));
            $label = 'học kỳ này';
            if (empty($semRows)) {
                $label = 'học kỳ tới';
                $cr = 0;
                foreach ($courses as $c) {
                    if ($cr >= self::planSemesterCredits()) break;
                    $semRows[] = $c;
                    $cr += (int)$c['credits'];
                }
            }
            $semCr = array_sum(array_map(static fn($c) => (int)$c['credits'], $semRows));
            if ($semCr === 0) {
                $lines[] = '🧮 Tính toán: không còn tín chỉ kế hoạch.';
            } elseif ($sug['status'] === 'unachievable') {
                $lines[] = '🧮 Tính toán: mục tiêu ' . $fmt($target) . ' không thể đạt (GPA tối đa ' . $fmt($sug['max_possible'])
                    . '), nên ' . $label . ' (' . $semCr . ' TC) nên cố gắng đạt cao nhất có thể.';
            } else {
                $pts = 0.0;
                $perCourse = [];
                foreach ($semRows as $c) {
                    $l = $sug['picks'][$c['code']] ?? null;
                    $g = $l !== null ? (float)self::gradePointForLetter($l, $scale) : 0.0;
                    $pts += $g * (int)$c['credits'];
                    if ($l !== null && strpos($c['code'], 'ELECTIVE') !== 0 && strpos($c['code'], 'REMAINING') !== 0) $perCourse[] = $c['code'] . ' ' . $l;
                }
                $lines[] = '🧮 Tính toán: để đạt mục tiêu ' . $fmt($target) . ', ' . $label . ' (' . $semCr . ' TC) nên đạt GPA trung bình tối thiểu '
                    . $fmt($pts / $semCr) . ($perCourse ? ' – gợi ý: ' . implode(', ', $perCourse) : '') . '.';
                $lines[] = '💡 Khuyến nghị: ' . ($sug['status'] === 'achieved'
                    ? 'mục tiêu đã chắc chắn đạt nếu các môn đều qua; hãy giữ phong độ.'
                    : 'đây là mức tối thiểu; đạt cao hơn sẽ làm các kỳ sau nhẹ hơn.');
            }
        } elseif ($intent === 'retake') {
            $low = array_values(array_filter($candidates, static fn($c) => $c['eligible']));
            if (empty($low)) {
                $lines[] = '🧮 Tính toán: không có môn nào dưới ngưỡng ' . number_format($profile['pass_gpa'], 2) . ' cần cải thiện.';
                $lines[] = '💡 Khuyến nghị: tập trung vào các môn sắp học; GPA hiện tại ' . $fmt($profile['current_gpa']) . '.';
            } else {
                $lines[] = '🧮 Tính toán: có ' . count($low) . ' môn đủ điều kiện cải thiện theo chính sách "' . $profile['policy_label'] . '".';
                foreach (array_slice($low, 0, 4) as $c) {
                    $bestOpt = null;
                    foreach ($c['options'] as $opt) {
                        if ($opt['letter'] === 'A' || $opt['letter'] === 'A+') $bestOpt = $opt;
                    }
                    $lines[] = '• ' . $c['course_code'] . ' (' . $c['credits'] . ' TC, hiện ' . $c['best_letter']
                        . '): ' . $c['priority']
                        . ($bestOpt ? ' – cải thiện lên ' . $bestOpt['letter'] . ' làm GPA tăng ~' . $fmt($bestOpt['delta']) : '') . '.';
                }
                $required = array_values(array_filter($candidates, static fn($c) => $c['required_for_target']));
                $lines[] = !empty($required)
                    ? '💡 Khuyến nghị: cải thiện trước ' . implode(', ', array_map(static fn($c) => $c['course_code'], $required))
                        . ' – đây là các môn cần thiết để mục tiêu ' . $fmt($target) . ' trở nên khả thi.'
                    : '💡 Khuyến nghị: mục tiêu ' . $fmt($target) . ' vẫn khả thi nhờ các tín chỉ còn lại; '
                        . 'chỉ cải thiện thêm nếu bạn muốn tăng GPA đệm.';
            }
        } elseif ($intent === 'feasibility') {
            $an  = self::analyze($profile, $target);
            $sug = GpaForecast::suggest($base, $courses, $target, $scale, $floor);
            $head = '🧮 Tính toán với mục tiêu ' . $fmt($target) . ': ';
            if ($an['feasibility'] === 'achieved') {
                $lines[] = $head . 'đã chắc chắn đạt – kể cả khi các tín chỉ còn lại chỉ đạt mức qua môn tối thiểu.';
                $lines[] = '💡 Khuyến nghị: duy trì phong độ; không cần cải thiện điểm cũ để giữ mục tiêu này.';
            } elseif ($an['feasibility'] === 'unachievable') {
                $lines[] = $head . 'cần GPA trung bình ' . $requiredText($an) . ' trên ' . $remaining
                    . ' TC còn lại, trong khi GPA tốt nghiệp tối đa (mọi môn còn lại đạt A+) chỉ là ' . $fmt($an['max_possible_gpa']) . ' → không thể đạt.';
                $lines[] = '💡 Khuyến nghị: hạ mục tiêu xuống tối đa ' . $fmt($an['max_possible_gpa'])
                    . ' hoặc cải thiện điểm các môn cũ để nâng mức tối đa.';
            } elseif ($an['feasibility'] === 'no_future') {
                $lines[] = $head . 'không còn tín chỉ kế hoạch; GPA cuối cùng sẽ là ' . $fmt($profile['current_gpa']) . '.';
            } else {
                $lines[] = $head . 'cần GPA trung bình ' . $requiredText($an) . ' trên ' . $remaining . ' TC còn lại ('
                    . self::describeAverage((float)$an['required_future_gpa'], $scale) . '). Nếu mọi môn còn lại đạt A+, GPA tốt nghiệp tối đa là '
                    . $fmt($an['max_possible_gpa']) . ' → mục tiêu ' . $feasLabel($an['feasibility']) . '.';
                if ($sug['status'] === 'achievable') {
                    $lines[] = '🧮 Phương án đều điểm ít tốn sức nhất: ' . self::describePicks($sug['picks'], $courses, $scale) . '.';
                }
                $lines[] = '💡 Khuyến nghị: giữ trung bình tối thiểu ' . $fmt($an['required_future_gpa']) . ' ở mỗi kỳ còn lại;'
                    . ' xem bảng “Dự đoán GPA kỳ vọng” để biết điểm tối thiểu từng môn.';
            }
        } else {
            $an = self::analyze($profile, $target);
            if ($an['feasibility'] === 'achieved') {
                $lines[] = '🧮 Tính toán: mục tiêu ' . $fmt($target) . ' đã chắc chắn đạt nếu các tín chỉ còn lại đều qua môn.';
            } elseif ($an['feasibility'] === 'no_future') {
                $lines[] = '🧮 Tính toán: không còn tín chỉ kế hoạch; GPA cuối cùng là ' . $fmt($profile['current_gpa']) . '.';
            } else {
                $lines[] = '🧮 Tính toán: mục tiêu ' . $fmt($target) . ' → cần GPA trung bình ' . $requiredText($an)
                    . ' trên ' . $remaining . ' TC còn lại; GPA tốt nghiệp tối đa là ' . $fmt($an['max_possible_gpa'])
                    . ' (' . $feasLabel($an['feasibility']) . ').';
            }
            $lines[] = '💡 Khuyến nghị: bạn có thể hỏi “Nếu tất cả môn còn lại đạt A thì sao?”, “Học kỳ này tôi nên đạt GPA bao nhiêu?” '
                . 'hoặc “Nên cải thiện môn nào trước?”.';
        }

        $lines[] = '⚠️ Lưu ý: các con số dự báo được tính từ dữ liệu thực tế trong CSDL và chính sách '
            . $profile['policy_label'] . '; đây là ước tính, không phải kết quả chính thức.';

        return [
            'answer' => implode("\n", $lines),
            'intent' => $intent,
            'target' => $target,
        ];
    }

    // ─────────────────────────────────────────────────────────
    // Facts for narrative / AI
    // ─────────────────────────────────────────────────────────

    public static function buildFacts(array $profile, array $analysis, array $roadmap, array $candidates, array $courseRecs): array {
        $sorted = $profile['attempts'];
        usort($sorted, static fn($a, $b) => $b['grade_point'] <=> $a['grade_point']);
        $strengths = [];
        $seen = [];
        foreach ($sorted as $a) {
            $code = strtoupper($a['course_code']);
            if (isset($seen[$code])) continue;
            $seen[$code] = true;
            $strengths[] = ['code' => $a['course_code'], 'letter' => $a['letter_grade'], 'point' => (float)$a['grade_point']];
            if (count($strengths) >= 3) break;
        }

        $weaknesses = [];
        foreach ($profile['groups'] as $g) {
            if ($g['best_gpa'] < $profile['pass_gpa']) {
                $weaknesses[] = ['code' => $g['course_code'], 'letter' => $g['best_letter'], 'point' => (float)$g['best_gpa']];
            }
        }
        usort($weaknesses, static fn($a, $b) => $a['point'] <=> $b['point']);
        $weaknesses = array_slice($weaknesses, 0, 5);

        return [
            'student_scope'        => 'authenticated student only',
            'current_gpa'          => $profile['current_gpa'],
            'official_gpa'         => $profile['official_gpa'],
            'classification'       => SystemConfig::getClassification($profile['current_gpa']),
            'gpa_credits'          => $profile['base_credits'],
            'graduation_credits'   => $profile['graduation_earned'],
            'required_credits'     => $profile['required_credits'],
            'remaining_credits'    => $profile['remaining_credits'],
            'target_gpa'           => $analysis['target'],
            'required_future_gpa'  => $analysis['required_future_gpa'],
            'required_future_raw'  => $analysis['raw_required_future_gpa'],
            'max_possible_gpa'     => $analysis['max_possible_gpa'],
            'feasibility'          => $analysis['feasibility'],
            'retake_policy'        => $profile['policy_label'],
            'retake_allowed_max'   => $profile['retake_max_gpa'],
            'excluded_codes'       => $profile['excluded_codes'],
            'strengths'            => $strengths,
            'weaknesses'           => $weaknesses,
            'retakes'              => array_map(static fn($c) => [
                'code' => $c['course_code'], 'credits' => $c['credits'],
                'current' => $c['best_letter'], 'priority' => $c['priority'],
                'required' => $c['required_for_target'], 'reason' => $c['reason'],
            ], array_slice($candidates, 0, 8)),
            'roadmap'              => array_map(static fn($r) => [
                'label' => $r['label'], 'credits' => $r['credits'], 'target_gpa' => $r['target_gpa'],
            ], $roadmap),
            'upcoming_courses'     => array_map(static fn($r) => [
                'code' => $r['course_code'], 'credits' => $r['credits'],
                'target_letter' => $r['target_letter'], 'priority' => $r['priority'],
            ], array_slice($courseRecs, 0, 6)),
        ];
    }

}
