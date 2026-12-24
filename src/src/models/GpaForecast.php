<?php
/**
 * UniPortal – GPA Forecast engine (pure PHP, no database access).
 *
 * All forecast math lives here so the page, the JSON endpoint and the advisor
 * share one formula. Callers load data (grade scale, base credits/points,
 * courses) and pass it in.
 *
 * Units: grade points are handled in tenths (3.7 → 37) and GPA targets in
 * hundredths so comparisons are exact integers, never float equality.
 *
 * Planning data NEVER touches official Grade / Enrollment records.
 */
final class GpaForecast {

    /** Grade-point tiers at or above $floorGp, highest first. */
    public static function tiers(array $scale, float $floorGp): array {
        $tiers = [];
        foreach ($scale as $row) {
            $gp = (float)$row['grade_point'];
            if (self::t10($gp) < self::t10($floorGp)) continue;
            $tiers[] = ['letter' => (string)$row['letter_grade'], 'gp' => $gp];
        }
        usort($tiers, static fn($a, $b) => $b['gp'] <=> $a['gp']);
        return $tiers;
    }

    /**
     * Keep only picks for known courses and letters that exist in the scale.
     * Returns [canonical course code => letter].
     */
    public static function sanitizePicks(array $raw, array $courses, array $scale): array {
        $codes = [];
        foreach ($courses as $c) {
            $codes[strtoupper((string)$c['code'])] = (string)$c['code'];
        }
        $letters = [];
        foreach ($scale as $row) {
            $letters[strtoupper((string)$row['letter_grade'])] = (string)$row['letter_grade'];
        }
        $clean = [];
        foreach ($raw as $code => $letter) {
            if (!is_string($letter) && !is_numeric($letter)) continue;
            $ck = strtoupper(trim((string)$code));
            $lk = strtoupper(trim((string)$letter));
            if (isset($codes[$ck], $letters[$lk])) {
                $clean[$codes[$ck]] = $letters[$lk];
            }
        }
        return $clean;
    }

    /**
     * Evaluate a (possibly partial) table of predicted letters.
     *
     * @param array $base    ['credits'=>int,'points'=>float] official base (policy-aware)
     * @param array $courses each ['code','name','credits'] + optional prior_credits/prior_points
     *                       (earlier attempt that a new result replaces under replace/best policy)
     * @param array $picks   [code => letter]
     * @param int|null $remainingCredits credits still to earn before graduating; those not
     *                       covered by $courses are assumed to be earned at the student's pace
     *
     * Besides the target check this returns semester_gpa (picked courses flagged is_enrolled,
     * i.e. the current semester), graduation_gpa (cumulative GPA once every remaining credit is
     * earned; unpicked/uncovered credits use assumed_gp = credit-weighted average of the picks,
     * or the current GPA when nothing is picked).
     */
    public static function evaluate(array $base, array $courses, array $picks, float $target, array $scale, ?int $remainingCredits = null, ?float $semTarget = null): array {
        $gpByLetter = [];
        foreach ($scale as $row) {
            $gpByLetter[(string)$row['letter_grade']] = self::t10((float)$row['grade_point']);
        }

        $baseCr  = (int)$base['credits'];
        $basePt  = self::t10((float)$base['points']);

        $pickedCr = 0;   // credits of picked courses
        $pickedPt = 0;   // points (tenths) of picked courses
        $priorCrPicked = 0;
        $priorPtPicked = 0;
        $priorCrAll = 0;
        $priorPtAll = 0;
        $allCr = 0;
        $restCr = 0;
        $semCr = 0;
        $semPt = 0;
        $semAllCr = 0;

        foreach ($courses as $c) {
            $cr   = (int)$c['credits'];
            $pCr  = (int)($c['prior_credits'] ?? 0);
            $pPt  = self::t10((float)($c['prior_points'] ?? 0));
            $allCr      += $cr;
            if (!empty($c['is_enrolled'])) $semAllCr += $cr;
            $priorCrAll += $pCr;
            $priorPtAll += $pPt;

            $letter = $picks[$c['code']] ?? null;
            if ($letter !== null && isset($gpByLetter[$letter])) {
                $pickedCr += $cr;
                $pickedPt += $gpByLetter[$letter] * $cr;
                $priorCrPicked += $pCr;
                $priorPtPicked += $pPt;
                if (!empty($c['is_enrolled'])) {
                    $semCr += $cr;
                    $semPt += $gpByLetter[$letter] * $cr;
                }
            } else {
                $restCr += $cr;
            }
        }

        // Current figures: base + picked courses (picked retakes replace their prior attempt).
        $totalCr = $baseCr + $pickedCr - $priorCrPicked;
        $totalPt = $basePt + $pickedPt - $priorPtPicked;           // tenths
        $gpa     = $totalCr > 0 ? ($totalPt / 10) / $totalCr : null;

        // Figures if every course in scope ends up with a result.
        $finalCr = $baseCr + $allCr - $priorCrAll;
        $finalPt = $basePt + $pickedPt - $priorPtAll;              // tenths, rest still at 0
        $target100 = (int)round($target * 100);
        $short100  = max(0, $target100 * $finalCr - $finalPt * 10); // hundredths of a point

        $meets = $restCr === 0 && $finalCr > 0 && $short100 === 0;

        $neededAvg = $restCr > 0
            ? ($target * $finalCr - $finalPt / 10) / $restCr
            : null;

        $maxPossible = $finalCr > 0
            ? round(($finalPt / 10 + 4.0 * $restCr) / $finalCr, 2)
            : null;

        // Pace used for credits without a prediction: the student's own picks, else current GPA.
        if ($pickedCr > 0) {
            $pace = ($pickedPt / 10) / $pickedCr;
        } else {
            $pace = $baseCr > 0 ? ($basePt / 10) / $baseCr : 0.0;
        }
        $uncovered   = $remainingCredits !== null ? max(0, $remainingCredits - $allCr) : 0;
        $gradCr      = $finalCr + $uncovered;
        $graduation  = $gradCr > 0 ? ($finalPt / 10 + $pace * ($restCr + $uncovered)) / $gradCr : null;

        // Semester target is judged only once every current-semester course has a prediction.
        $semShort = null;
        $semMeets = null;
        $semNeedAvg = null;
        if ($semTarget !== null && $semAllCr > 0) {
            if ($semCr === $semAllCr) {
                $semShort = max(0, (int)round($semTarget * 100) * $semCr - $semPt * 10);
                $semMeets = $semShort === 0;
            } else {
                // average the still-empty current courses must reach (hundredths → grade points)
                $semNeedAvg = ((int)round($semTarget * 100) * $semAllCr - $semPt * 10) / (100 * ($semAllCr - $semCr));
            }
        }

        return [
            'semester_meets'        => $semMeets,
            'semester_needed_avg_for_rest' => $semNeedAvg,
            'semester_points_short' => $semShort !== null ? $semShort / 100 : null,
            'semester_gpa'        => $semCr > 0 ? ($semPt / 10) / $semCr : null,
            'semester_credits'    => $semCr,
            'graduation_gpa'      => $graduation,
            'assumed_gp'          => $pace,
            'gpa'                 => $gpa,
            'total_credits'       => $totalCr,
            'total_points'        => $totalPt / 10,
            'meets'               => $meets,
            'points_short'        => $short100 / 100,
            'unpicked_credits'    => $restCr,
            'needed_avg_for_rest' => $neededAvg,
            'max_possible'        => $maxPossible,
        ];
    }

    /**
     * Suggest one letter per course so the cumulative target is met with the most
     * balanced grades: among all combinations reaching the target, the one with the
     * smallest Σ credits × gp² (grades as equal as the scale allows), then the one
     * with fewer total points. Courses flagged is_enrolled form the current semester;
     * when $semTarget is given their credit-weighted average must also reach it.
     * Deterministic.
     *
     * status: achieved     – the lowest allowed grade everywhere already meets every target
     *         achievable   – a combination exists
     *         unachievable – even top grades everywhere miss the cumulative target (picks = top tier)
     *
     * @return array ['status','picks','gpa','total_points','max_possible']
     */
    public static function suggest(array $base, array $courses, float $target, array $scale, float $floorGp, ?float $semTarget = null): array {
        $tiers = self::tiers($scale, $floorGp);
        if (empty($tiers)) {
            throw new InvalidArgumentException('No grade tier at or above the floor.');
        }
        $top   = $tiers[0];
        $floor = $tiers[count($tiers) - 1];

        $pack = static function (string $status, array $picks) use ($base, $courses, $target, $scale, $tiers): array {
            $ev  = self::evaluate($base, $courses, $picks, $target, $scale);
            $top = [];
            foreach ($courses as $c) $top[$c['code']] = $tiers[0]['letter'];
            $maxGpa = self::evaluate($base, $courses, $top, $target, $scale)['gpa'];
            return [
                'status'       => $status,
                'picks'        => $picks,
                'gpa'          => $ev['gpa'],
                'total_points' => $ev['total_points'],
                // ceiling: every course at the top grade (not the suggestion itself)
                'max_possible' => $maxGpa === null ? null : round((float)$maxGpa, 2),
            ];
        };

        $allWith = static function (string $letter) use ($courses): array {
            $p = [];
            foreach ($courses as $c) $p[$c['code']] = $letter;
            return $p;
        };

        // Points (tenths) the courses must add so the final GPA reaches the target.
        $finalCr = (int)$base['credits'];
        $adjBase = self::t10((float)$base['points']);
        $sumCr   = 0;
        $crE     = 0;
        foreach ($courses as $c) {
            $finalCr += (int)$c['credits'] - (int)($c['prior_credits'] ?? 0);
            $adjBase -= self::t10((float)($c['prior_points'] ?? 0));
            $sumCr   += (int)$c['credits'];
            if (!empty($c['is_enrolled'])) $crE += (int)$c['credits'];
        }
        $target100 = (int)round($target * 100);
        $need10    = intdiv($target100 * $finalCr + 9, 10) - $adjBase;
        $semNeed10 = ($semTarget !== null && $crE > 0)
            ? intdiv((int)round($semTarget * 100) * $crE + 9, 10)
            : null;

        $floor10 = self::t10($floor['gp']);
        $top10   = self::t10($top['gp']);

        if ($finalCr > 0 && $floor10 * $sumCr >= $need10
            && ($semNeed10 === null || $floor10 * $crE >= $semNeed10)) {
            return $pack('achieved', $allWith($floor['letter']));
        }
        if ($finalCr <= 0 || $top10 * $sumCr < $need10) {
            return $pack('unachievable', $allWith($top['letter']));
        }

        // Two groups (current semester / the rest), each solved by a dynamic programme over
        // "extra points above the floor"; lowest-priority courses first so the highest-priority
        // course (more credits, then earlier) decides ties.
        $groups = ['E' => [], 'F' => []];
        foreach ($courses as $i => $c) {
            $groups[!empty($c['is_enrolled']) ? 'E' : 'F'][] = ['i' => $i, 'c' => $c];
        }
        foreach ($groups as $k => $items) {
            usort($items, static fn($a, $b) => ((int)$b['c']['credits'] <=> (int)$a['c']['credits']) ?: ($a['i'] <=> $b['i']));
            $groups[$k] = array_reverse($items);
        }
        $maxE = ($top10 - $floor10) * $crE;
        $maxF = ($top10 - $floor10) * ($sumCr - $crE);
        [$costE, $choiceE] = self::dp($groups['E'], $tiers, $floor10, $maxE);
        [$costF, $choiceF] = self::dp($groups['F'], $tiers, $floor10, $maxF);

        $required  = $need10 - $floor10 * $sumCr;                       // extra needed overall (> 0 here)
        $reqSem    = $semNeed10 !== null ? max(0, $semNeed10 - $floor10 * $crE) : 0;
        $INF       = PHP_INT_MAX;

        // Cheapest F-extra at or above each threshold (ties → smaller extra).
        $sufCost = array_fill(0, $maxF + 2, $INF);
        $sufIdx  = array_fill(0, $maxF + 2, -1);
        for ($f = $maxF; $f >= 0; $f--) {
            $sufCost[$f] = $sufCost[$f + 1];
            $sufIdx[$f]  = $sufIdx[$f + 1];
            if ($costF[$f] !== $INF && $costF[$f] <= $sufCost[$f]) {
                $sufCost[$f] = $costF[$f];
                $sufIdx[$f]  = $f;
            }
        }

        $best = null;                                                   // [cost, total extra, e, f]
        for ($e = $reqSem; $e <= $maxE; $e++) {
            if ($costE[$e] === $INF) continue;
            $fMin = max(0, $required - $e);
            if ($fMin > $maxF || $sufCost[$fMin] === $INF) continue;
            $f    = $sufIdx[$fMin];
            $cand = [$costE[$e] + $sufCost[$fMin], $e + $f, $e, $f];
            if ($best === null || $cand[0] < $best[0] || ($cand[0] === $best[0] && $cand[1] < $best[1])) {
                $best = $cand;
            }
        }
        if ($best === null) {
            return $pack('unachievable', $allWith($top['letter']));
        }

        $picks = self::trace($groups['E'], $choiceE, $tiers, $floor10, $best[2])
               + self::trace($groups['F'], $choiceF, $tiers, $floor10, $best[3]);
        $ordered = [];
        foreach ($courses as $c) $ordered[$c['code']] = $picks[$c['code']];

        return $pack('achievable', $ordered);
    }

    /** Knapsack-style DP: min Σ credits×gp² for each total "extra" over the floor grade. */
    private static function dp(array $items, array $tiers, int $floor10, int $maxExtra): array {
        $INF  = PHP_INT_MAX;
        $cost = array_fill(0, $maxExtra + 1, $INF);
        $cost[0] = 0;
        $choice = [];
        foreach ($items as $step => $o) {
            $cr   = (int)$o['c']['credits'];
            $next = array_fill(0, $maxExtra + 1, $INF);
            $pick = array_fill(0, $maxExtra + 1, -1);
            foreach ($tiers as $k => $tier) {              // highest tier first; strict '<' keeps it on ties
                $gp10  = self::t10($tier['gp']);
                $extra = ($gp10 - $floor10) * $cr;
                $add   = $cr * $gp10 * $gp10;
                for ($s = 0; $s + $extra <= $maxExtra; $s++) {
                    if ($cost[$s] === $INF) continue;
                    $v = $cost[$s] + $add;
                    if ($v < $next[$s + $extra]) {
                        $next[$s + $extra] = $v;
                        $pick[$s + $extra] = $k;
                    }
                }
            }
            $cost = $next;
            $choice[$step] = $pick;
        }
        return [$cost, $choice];
    }

    /** Walk a DP back from total extra $s to [course code => letter]. */
    private static function trace(array $items, array $choice, array $tiers, int $floor10, int $s): array {
        $picks = [];
        for ($step = count($items) - 1; $step >= 0; $step--) {
            $k  = $choice[$step][$s];
            $cr = (int)$items[$step]['c']['credits'];
            $picks[$items[$step]['c']['code']] = $tiers[$k]['letter'];
            $s -= (self::t10($tiers[$k]['gp']) - $floor10) * $cr;
        }
        return $picks;
    }

    /**
     * Choose which courses the forecast covers.
     *
     * scope: current       – courses being studied now
     *        two_semesters – current + upcoming curriculum courses (by recommended
     *                        semester, then code) while their credits fit $semCredits
     *                        (the first upcoming course is always taken); also the
     *                        fallback for unknown values
     *        graduation    – current + every upcoming course + 'ELECTIVE-n' slots (3 credits
     *                        each) for the credits still missing to $remainingCredits
     */
    public static function selectScope(array $enrolled, array $future, string $scope, int $semCredits, int $remainingCredits): array {
        $enrolled = array_values($enrolled);
        if ($scope === 'current') {
            return $enrolled;
        }

        usort($future, static fn($a, $b) =>
            ((int)($a['semester_recommended'] ?? 0) <=> (int)($b['semester_recommended'] ?? 0))
            ?: strcmp((string)$a['code'], (string)$b['code']));

        if ($scope === 'graduation') {
            $rows   = array_merge($enrolled, $future);
            $listed = array_sum(array_map(static fn($c) => (int)$c['credits'], $rows));
            $gap    = $remainingCredits - $listed;
            // Missing credits become 3-credit slots (last one smaller) so one grade
            // never covers a huge block and suggestions stay evenly spread.
            for ($n = 1; $gap > 0; $n++) {
                $cr = min(3, $gap);
                $rows[] = ['code' => 'ELECTIVE-' . $n, 'name' => 'Tín chỉ tự chọn còn lại', 'credits' => $cr];
                $gap -= $cr;
            }
            return $rows;
        }

        $rows  = $enrolled;
        $added = 0;
        foreach ($future as $c) {
            $cr = (int)$c['credits'];
            if ($added > 0 && $added + $cr > $semCredits) break;
            $rows[] = $c;
            $added += $cr;
        }
        return $rows;
    }

    /**
     * Validate the forecast endpoint's POST fields (pure, so it is testable).
     * @return array ['error'=>?string,'mode','scope','target'(0–4),'sem_target'(?0–4),'skip'(string[]),'picks'(array)]
     */
    public static function parseRequest(array $post): array {
        $out = ['error' => null, 'mode' => '', 'scope' => '', 'target' => 0.0, 'sem_target' => null, 'skip' => [], 'picks' => []];

        $mode = (string)($post['mode'] ?? '');
        if (!in_array($mode, ['evaluate', 'suggest'], true)) {
            $out['error'] = 'Chế độ không hợp lệ.';
            return $out;
        }
        $scope = (string)($post['scope'] ?? '');
        if (!in_array($scope, ['current', 'two_semesters', 'graduation'], true)) {
            $out['error'] = 'Phạm vi tín chỉ không hợp lệ.';
            return $out;
        }
        $rawTarget = $post['target'] ?? null;
        if (!is_numeric($rawTarget)) {
            $out['error'] = 'GPA mục tiêu không hợp lệ.';
            return $out;
        }

        $semTarget = null;
        $rawSem = $post['sem_target'] ?? '';
        if ($rawSem !== '' && $rawSem !== null) {
            if (!is_numeric($rawSem)) {
                $out['error'] = 'GPA mục tiêu học kỳ không hợp lệ.';
                return $out;
            }
            $semTarget = max(0.0, min(4.0, (float)$rawSem));
        }

        $skip = [];
        if (is_array($post['skip'] ?? null)) {
            foreach ($post['skip'] as $code) {
                if (is_string($code) || is_int($code)) $skip[] = (string)$code;
            }
        }

        $out['mode']   = $mode;
        $out['scope']  = $scope;
        $out['target'] = max(0.0, min(4.0, (float)$rawTarget));
        $out['sem_target'] = $semTarget;
        $out['skip']   = $skip;
        $out['picks']  = is_array($post['picks'] ?? null) ? $post['picks'] : [];
        return $out;
    }

    private static function t10(float $v): int {
        return (int)round($v * 10);
    }
}
