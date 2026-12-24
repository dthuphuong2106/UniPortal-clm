<?php
/**
 * UniPortal – GPA Planner Model
 *
 * Grade scale lookups and saved target scenarios.
 * Forecast math lives in GpaForecast; planning data comes from GpaAdvisor.
 *
 * Score convention:
 *   Grade.score  = 0–100 scale
 *   GradeScale   = 0–10 scale  (lookup with score/10)
 *
 * Planning data NEVER modifies official Grade or Enrollment records.
 */
require_once __DIR__ . '/../config/database.php';

class GpaPlanner {

    // ─────────────────────────────────────────────────────────
    // Grade Scale helpers
    // ─────────────────────────────────────────────────────────

    /** All GradeScale rows, ordered by grade_point ASC */
    public static function getGradeScale(): array {
        static $cache = null;
        if ($cache === null) {
            $pdo   = get_db();
            $cache = $pdo->query(
                'SELECT grade_scale_id, min_score, max_score, letter_grade, grade_point
                 FROM GradeScale ORDER BY grade_point ASC'
            )->fetchAll();
        }
        return $cache;
    }

    /**
     * Map a 10-pt score → GradeScale row.
     * Uses the existing GradeScale; never hardcodes thresholds.
     */
    public static function scoreToGrade(float $score10, array $scale): array {
        $best = null;
        foreach ($scale as $row) {
            if ($score10 >= (float)$row['min_score'] && $score10 <= (float)$row['max_score']) {
                $best = $row;
            }
        }
        // If no exact match (e.g. exactly 10.0), take the highest tier
        if ($best === null) {
            foreach (array_reverse($scale) as $row) {
                if ($score10 >= (float)$row['min_score']) { $best = $row; break; }
            }
        }
        return $best ?? ['letter_grade' => 'F', 'grade_point' => 0.0,
                         'min_score' => 0.0, 'max_score' => 3.99];
    }

    /**
     * Find the lowest GradeScale tier whose grade_point >= $targetGpa.
     * Returns [letter_grade, grade_point, min_score_10, min_score_100].
     */
    public static function gpaToMinGrade(array $scale, float $targetGpa): array {
        $result = null;
        foreach ($scale as $row) {
            if ((float)$row['grade_point'] >= $targetGpa - 0.001) {
                if ($result === null || (float)$row['grade_point'] < (float)$result['grade_point']) {
                    $result = $row;
                }
            }
        }
        $result ??= end($scale);     // fallback: highest tier
        return [
            'letter_grade'  => $result['letter_grade'],
            'grade_point'   => (float)$result['grade_point'],
            'min_score_10'  => (float)$result['min_score'],
            'min_score_100' => (float)$result['min_score'] * 10,
        ];
    }

    // ─────────────────────────────────────────────────────────
    // Scenario persistence
    // ─────────────────────────────────────────────────────────

    public static function saveScenario(
        string  $studentId,
        string  $name,
        float   $targetGpa,
        string  $targetLabel,
        int     $futureCredits,
        ?float  $requiredGpa,
        string  $feasibility
    ): int {
        $pdo  = get_db();
        $stmt = $pdo->prepare(
            'INSERT INTO GPAPlanScenario
                (student_id, scenario_name, target_gpa, target_label,
                 future_credits, required_gpa, feasibility)
             VALUES (:sid,:name,:tgpa,:tlabel,:fcr,:rgpa,:feas)'
        );
        $stmt->execute([
            ':sid'    => $studentId,
            ':name'   => $name,
            ':tgpa'   => $targetGpa,
            ':tlabel' => $targetLabel,
            ':fcr'    => $futureCredits,
            ':rgpa'   => $requiredGpa,
            ':feas'   => $feasibility,
        ]);
        return (int)$pdo->lastInsertId();
    }

    public static function getScenarios(string $studentId): array {
        $pdo  = get_db();
        $stmt = $pdo->prepare(
            'SELECT * FROM GPAPlanScenario WHERE student_id=:sid ORDER BY created_at DESC LIMIT 10'
        );
        $stmt->execute([':sid' => $studentId]);
        return $stmt->fetchAll();
    }

    public static function deleteScenario(string $studentId, int $scenarioId): bool {
        $pdo  = get_db();
        $stmt = $pdo->prepare(
            'DELETE FROM GPAPlanScenario WHERE scenario_id=:sid AND student_id=:stu'
        );
        return $stmt->execute([':sid' => $scenarioId, ':stu' => $studentId]);
    }
}
