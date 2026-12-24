# GPA Forecast Rework Implementation Plan

> **For agentic workers:** REQUIRED SUB-SKILL: Use superpowers:subagent-driven-development or superpowers:executing-plans to implement this plan task-by-task. Steps use checkbox (`- [ ]`) syntax for tracking.

**Goal:** Sinh viên đặt GPA mục tiêu, chọn phạm vi tín chỉ, rồi nhận gợi ý điểm chữ từng môn hoặc tự chọn điểm chữ và thấy GPA dự đoán ngay; mọi nơi dùng chung một cách tính GPA.

**Architecture:** Một engine thuần PHP (`GpaForecast`, không đụng DB) làm toàn bộ toán: đánh giá bảng điểm chọn, gợi ý tối ưu bằng quy hoạch động, chọn phạm vi môn. `GpaAdvisor` chỉ nạp dữ liệu từ DB và gọi engine. Một endpoint JSON gọi lại engine cho bảng ở trang `gpa_forecast.php`, nên công thức không có bản sao thứ hai bằng JavaScript.

**Tech Stack:** PHP 8.3, PDO/MySQL (`get_db()`), JS thuần (`fetch`). Không có composer/phpunit trong dự án, nên test là script PHP thuần `tests/run.php`.

**Spec:** `docs/superpowers/specs/2026-12-20-gpa-forecast-design.md`

## Global Constraints

- Thang điểm lấy từ bảng `GradeScale` (hiện: A+ 4.0, A 3.7, B+ 3.5, B 3.0, C+ 2.5, C 2.0, D+ 1.5, D 1.0, F 0); không viết cứng điểm chữ trong engine.
- Không ghi vào `Grade` hay `Enrollment`; dự đoán chỉ tính toán, không lưu.
- Điểm sàn mỗi môn = `SystemConfig::getFloat('course_pass_gpa', 1.0)`; gợi ý không dùng F.
- Mọi so sánh GPA/điểm làm trong số nguyên theo đơn vị 0,1 (điểm × 10) để tránh sai số số thực; GPA hiển thị làm tròn 2 chữ số.
- Không đổi chính sách học lại (`GpaAdvisor::policy()`), không đổi quy chế.
- Chuỗi giao diện bằng tiếng Việt; CSRF bằng `csrf_verify()` / `csrf_input()` như các trang khác.
- Quyết định của kế hoạch này, lệch nhẹ so với spec: engine nằm trong file mới `GpaForecast.php` (không nhét vào `GpaAdvisor.php` 1200 dòng); khi có nhiều nghiệm cùng tổng điểm, chọn nghiệm đều nhất (xem Task 2) thay vì chỉ "nâng môn nhiều tín chỉ", vì nghiệm như A+, A+, D là vô nghĩa với sinh viên.
- Ngoài phạm vi: đường dẫn `/UniPortal/public/...` viết cứng, và thiết kế lại giao diện toàn trang.

## Review Focus

- Đã đạt mục tiêu sẵn (GPA hiện tại ≥ mục tiêu): gợi ý trả điểm sàn cho mọi môn, trạng thái `achieved`, không báo lỗi (Task 2).
- Không có môn nào / 0 tín chỉ trong phạm vi: không chia cho 0, GPA = GPA hiện tại (Task 1, 2).
- Mục tiêu cao hơn mức tối đa có thể (ví dụ 4.0 khi còn ít tín chỉ): trạng thái `unachievable` kèm GPA tối đa, gợi ý toàn A+ (Task 2).
- Môn đang học là học lại và chính sách `replace`/`best`: điểm cũ phải bị trừ khỏi nền, không tính hai lần (Task 1, 2).
- Dữ liệu gửi lên endpoint sai (mã môn lạ, điểm chữ không có trong thang, thiếu CSRF): bỏ qua hoặc từ chối, không lỗi 500 (Task 1, 5).

---

### Task 1: Engine, phần đánh giá bảng điểm chọn

**Files:**
- Create: `src/src/models/GpaForecast.php`
- Create: `tests/run.php`, `tests/GpaForecastTest.php`

**Interfaces:**
- Produces:
  - `GpaForecast::tiers(array $scale, float $floorGp): array` → danh sách `['letter'=>string,'gp'=>float]` sắp giảm dần theo `gp`, chỉ gồm `gp >= $floorGp`. `$scale` là các dòng `GradeScale` (`letter_grade`, `grade_point`).
  - `GpaForecast::sanitizePicks(array $raw, array $courses, array $scale): array` → `[courseCode => letter]`, bỏ mã không có trong `$courses` và điểm chữ không có trong `$scale` (F được phép); mã so khớp không phân biệt hoa thường, trả về theo mã gốc của `$courses`.
  - `GpaForecast::evaluate(array $base, array $courses, array $picks, float $target, array $scale): array`. `$base = ['credits'=>int,'points'=>float]`. Mỗi course: `['code','name','credits'(int)]` và tùy chọn `prior_credits`, `prior_points` (điểm cũ bị thay thế khi chọn môn đó). Trả về khóa: `gpa` (?float), `total_credits`, `total_points`, `meets` (bool), `points_short` (float ≥ 0, số điểm còn thiếu so với mục tiêu tính trên toàn bộ tín chỉ phạm vi, kể cả môn chưa chọn), `unpicked_credits`, `needed_avg_for_rest` (?float, null khi không còn môn trống), `max_possible` (?float, GPA nếu mọi môn chưa chọn đạt 4.0).
- `tests/run.php` nạp mọi `tests/*Test.php`; test dùng hàm `t(string $name, callable $fn)` và `eq($expected, $actual)` do `run.php` định nghĩa, in kết quả và trả exit code ≠ 0 nếu có test sai.

- [ ] **Step 1: Viết `tests/run.php`** với `t`, `eq` (so float bằng dung sai 1e-6) và vòng lặp nạp test; chạy `php tests/run.php` phải báo "0 tests".
- [ ] **Step 2: Viết test thất bại trong `tests/GpaForecastTest.php`.** Dùng thang chuẩn trên, nền `credits 60, points 192.0` (GPA 3.2), 7 môn `C1..C7` mỗi môn 3 tín, mục tiêu 3.2:
  - `evaluate_all_B`: chọn B cho cả 7 → `gpa 3.15`, `meets false`, `points_short 4.2`, `needed_avg_for_rest null`.
  - `evaluate_five_B_two_A`: 5×B + 2×A → `gpa 3.2`, `meets true`, `points_short 0`.
  - `evaluate_partial`: chỉ `C1=A+` → `gpa 3.24`, `unpicked_credits 18`, `needed_avg_for_rest 3.0667` (dung sai 1e-4), `meets false`.
  - `evaluate_retake_prior`: `C1` có `prior_credits 3, prior_points 3.0`, chọn B cho `C1` → `total_credits 60`, `gpa 3.30`.
  - `evaluate_no_courses`: `courses=[]` → `gpa 3.2`, `meets true`, `total_credits 60`; và nền `credits 0` không môn → `gpa null`, `meets false`, không lỗi chia 0.
  - `sanitize_picks`: `['c1'=>'B','X9'=>'A','C2'=>'Z','C3'=>'F']` → chỉ còn `['C1'=>'B','C3'=>'F']`.
  - `tiers_floor`: sàn 1.0 → 8 bậc từ A+ đến D, không có F.
- [ ] **Step 3: Chạy `php tests/run.php`**, xác nhận test sai vì lớp chưa tồn tại.
- [ ] **Step 4: Cài đặt `GpaForecast` (file không `require` DB/`SystemConfig`).** Quy đổi điểm sang đơn vị 0,1 (`(int)round(gp*10)`) trước khi cộng; `meets` so sánh số nguyên.
- [ ] **Step 5: Chạy lại `php tests/run.php`**, mọi test đạt.
- [ ] **Step 6: Commit** `git add src/src/models/GpaForecast.php tests && git commit -m "add GpaForecast evaluate engine with tests"`.

### Task 2: Engine, gợi ý tối ưu

**Files:**
- Modify: `src/src/models/GpaForecast.php`
- Modify: `tests/GpaForecastTest.php`

**Interfaces:**
- Consumes: `tiers`, `evaluate`.
- Produces: `GpaForecast::suggest(array $base, array $courses, float $target, array $scale, float $floorGp): array` trả `['status'=>'achieved'|'achievable'|'unachievable','picks'=>[code=>letter],'gpa'=>?float,'total_points'=>float,'max_possible'=>?float]`.
  - Quy tắc nghiệm: `achieved` khi chọn điểm sàn cho mọi môn đã đạt mục tiêu (khi đó `picks` = điểm sàn); ngược lại tìm tổng điểm nhỏ nhất ≥ điểm cần; ưu tiên tiếp theo là nhỏ nhất `Σ tín_chỉ × gp²` (nghiệm đều nhất); còn hòa thì môn nhiều tín chỉ lấy điểm cao hơn, rồi môn đứng trước. Không có nghiệm → `unachievable`, `picks` toàn bậc cao nhất, `max_possible` = GPA tối đa.
  - Điểm cần tính sau khi trừ `prior_*` của mọi môn khỏi nền. Chạy quy hoạch động theo số nguyên đơn vị 0,1; kết quả xác định (chạy hai lần cho cùng kết quả).

- [ ] **Step 1: Viết test thất bại**, nền `60/192.0`, sàn 1.0:
  - `suggest_seven_courses`: 7×3 tín, mục tiêu 3.2 → `status achievable`, đúng 5 môn `B` và 2 môn `A`, `total_points 259.2`, `gpa 3.2`.
  - `suggest_evenest`: nền `0/0`, môn 4,2,2 tín, mục tiêu 3.0 → cả ba môn `B`.
  - `suggest_achieved`: nền `60/228.0`, 3 môn × 3 tín, mục tiêu 3.2 → `achieved`, cả ba `D`.
  - `suggest_unachievable`: nền `60/192.0`, 7×3 tín, mục tiêu 4.0 → `unachievable`, mọi môn `A+`, `max_possible 3.41`.
  - `suggest_zero_courses`: không môn; nền GPA 3.2, mục tiêu 3.0 → `achieved`, `picks []`; mục tiêu 3.5 → `unachievable`, `max_possible 3.2`.
  - `suggest_prior_replace`: nền `60/192.0`, một môn 3 tín có `prior_credits 3, prior_points 6.0`, mục tiêu 3.2 → `achievable`, môn đó `C`.
  - `suggest_deterministic`: gọi hai lần cùng đầu vào, `picks` bằng nhau.
- [ ] **Step 2: Chạy `php tests/run.php`**, xác nhận các test này sai.
- [ ] **Step 3: Cài `suggest`.** Quy hoạch động: trạng thái là tổng điểm (đơn vị 0,1) tới ngưỡng tổng tối đa, lưu chi phí `Σ tín_chỉ × gp²` nhỏ nhất và bậc đã chọn để truy vết; duyệt môn theo thứ tự (tín chỉ giảm dần, rồi thứ tự gốc) để quy tắc hòa ở trên cho nghiệm xác định.
- [ ] **Step 4: Chạy lại `php tests/run.php`**, mọi test đạt; thêm một phép đo thời gian ngắn: 40 môn × 4 tín phải xong dưới 1 giây (`php -r` hoặc một test).
- [ ] **Step 5: Commit** `git commit -am "add optimal grade suggestion to GpaForecast"`.

### Task 3: Phạm vi tín chỉ và nạp dữ liệu

**Files:**
- Modify: `src/src/models/GpaForecast.php` (thêm `selectScope`)
- Modify: `src/src/models/GpaAdvisor.php` (thêm `coursePassGpa`, `planningForScope`; làm `getPlanningCourses` trả thêm `semester_recommended` đã có sẵn)
- Modify: `tests/GpaForecastTest.php`

**Interfaces:**
- Produces:
  - `GpaForecast::selectScope(array $enrolled, array $future, string $scope, int $semCredits, int $remainingCredits): array`. `$enrolled` và `$future` là danh sách course (`code,name,credits`; `$future` có thêm `semester_recommended`). `$scope` ∈ `current`, `two_semesters`, `graduation`; giá trị khác coi như `two_semesters`. `current` = môn đang học. `two_semesters` = môn đang học + môn tương lai theo `semester_recommended`, rồi mã môn, lấy cho tới khi tổng tín chỉ môn tương lai thêm vào ≤ `$semCredits` (luôn lấy ít nhất môn đầu tiên nếu có). `graduation` = môn đang học + toàn bộ môn tương lai + một dòng `['code'=>'ELECTIVE','name'=>'Tín chỉ tự chọn còn lại','credits'=>N]` với `N = remainingCredits − tổng tín chỉ đã liệt kê` khi `N > 0`.
  - `GpaAdvisor::coursePassGpa(): float` → `SystemConfig::getFloat('course_pass_gpa', 1.0)`.
  - `GpaAdvisor::planningForScope(array $profile, string $scope, array $skipCodes = []): array` → danh sách course cho engine (đã bỏ `$skipCodes`, không phân biệt hoa thường). Thêm `prior_credits`/`prior_points` cho môn đang học đã có lần học `Completed` trước đó khi `$profile['policy']` khác `count_all` (lấy lần được tính theo chính sách từ `$profile['groups']`: `best` cho `best`, `last` cho `replace`; `prior_points = grade_point × credits`).

- [ ] **Step 1: Viết test thất bại** cho `selectScope` (không cần DB): 2 môn đang học (`E1,E2`, 3 tín), tương lai `F1..F3` học kỳ 3 và `F4,F5` học kỳ 4 (3 tín):
  - `current` → 2 môn; `two_semesters` với `semCredits 15` → 7 môn; với `semCredits 9` → `E1,E2,F1,F2,F3`; `graduation` với `remainingCredits 30` → 7 môn + `ELECTIVE` 9 tín; với `remainingCredits 18` → 7 môn, không có `ELECTIVE`; `scope 'abc'` giống `two_semesters`.
- [ ] **Step 2: Chạy test**, xác nhận sai.
- [ ] **Step 3: Cài `selectScope`, `coursePassGpa`, `planningForScope`** trong các file trên; `planningForScope` tách `getPlanningCourses()` thành môn đang học (`is_enrolled`) và môn tương lai rồi gọi `selectScope` với `planSemesterCredits()` và `$profile['remaining_credits']`.
- [ ] **Step 4: Chạy `php tests/run.php`** đạt; chạy `php -l` trên hai file đã sửa.
- [ ] **Step 5: Commit** `git commit -am "add credit scopes and planning data for GPA forecast"`.

### Task 4: Thống nhất cách tính GPA cho cảnh báo

**Files:**
- Modify: `src/src/services/AcademicAlertService.php` (`recalcGpa`)
- Create: `tests/db/gpa_consistency.php`

**Interfaces:**
- Produces: `AcademicAlertService::cumulativeGpa(string $student_id): array` → `['gpa'=>?float,'earned_credits'=>int]` lấy từ `GpaModel::getCumulative`. `recalcGpa` dùng hàm này và giữ nguyên khóa trả về `gpa`, `earned_credits`, `warnings_created`.

- [ ] **Step 1: Viết `tests/db/gpa_consistency.php`** (cần DB đã seed, cấu hình `.env`): với mỗi `student_id`, so `AcademicAlertService::cumulativeGpa` với `GpaAdvisor::policyBase(GpaAdvisor::getCompletedAttempts($sid), 'count_all')['gpa']`; in các sinh viên lệch và thoát mã ≠ 0 nếu có. Chạy trước khi sửa trên máy có DB để thấy lệch hiện tại của `recalcGpa` (hàm hiện cho GPA khác vì lấy điểm chữ từng đầu điểm); bước này chưa chạy được nếu không có DB.
- [ ] **Step 2: Cài `cumulativeGpa`** và thay SQL trong `recalcGpa` bằng lời gọi hàm này (cần `require_once` `Gpa.php`).
- [ ] **Step 3: Chạy lại script** trên máy có DB: không còn sinh viên lệch. Nếu chỉ lệch ở sinh viên có môn thuộc `gpa_excluded_codes`, ghi vào mô tả commit và báo lại nhóm thay vì tự sửa quy tắc.
- [ ] **Step 4: Commit** `git commit -am "alerts: use official cumulative GPA"`.

### Task 5: Endpoint, giao diện và JS

**Files:**
- Create: `public/api/gpa_forecast.php`, `public/assets/js/gpa-forecast.js`
- Modify: `public/assets/student/gpa_forecast.php` (thêm mục "Dự đoán GPA kỳ vọng" ngay sau mục 2 "Đặt mục tiêu tốt nghiệp"; đánh lại số mục)
- Modify: `src/src/models/GpaAdvisor.php` (`recommendCourseGrades`)

**Interfaces:**
- Consumes: `GpaForecast::{evaluate,suggest,sanitizePicks}`, `GpaAdvisor::{getProfile,planningForScope,coursePassGpa}`, `GpaPlanner::getGradeScale()`.
- Produces: `POST public/api/gpa_forecast.php` với `csrf_token`, `mode` (`evaluate`|`suggest`), `target` (0–4), `scope`, `skip[]` (mã môn), `picks[mã]=điểm chữ`. Trả JSON `{ok:true, result:<mảng của evaluate hoặc suggest>}` hoặc `{ok:false,error:string}` kèm mã HTTP 400/403/405. Danh tính chỉ lấy từ session sinh viên (`require_student()`), không nhận mã sinh viên từ client.

- [ ] **Step 1: Cài endpoint.** Chặn không phải POST (405), thiếu/sai CSRF (403), `mode` hoặc `scope` lạ (400); `target` kẹp vào 0–4; `picks` đi qua `sanitizePicks`; nền lấy từ `$profile['base_credits']`/`base_points`.
- [ ] **Step 2: Kiểm tra endpoint bằng script CLI giả lập hoặc trên máy có DB** các trường hợp: thiếu CSRF → 403; `picks[ZZZ]=A` bị bỏ qua và vẫn `ok:true`; `mode=suggest` cho `scope=current` trả `picks` đủ mọi môn đang học.
- [ ] **Step 3: Dựng mục giao diện.** Form chọn phạm vi (3 lựa chọn, gửi GET `?scope=&target=` và tải lại trang), bảng môn (ô bỏ chọn môn, mã, tên, tín chỉ, cột "Gợi ý tối thiểu", `<select>` điểm chữ trống mặc định), khung kết quả (GPA dự đoán, nhãn đạt/chưa đạt, điểm còn thiếu, mức trung bình cần cho môn còn trống) và nút "Dùng gợi ý". Nhãn đạt dùng màu và chữ giống `$feasMeta` hiện có.
- [ ] **Step 4: Viết `gpa-forecast.js`.** Khi đổi bất kỳ ô nào, gọi `mode=evaluate` (chống dồn lệnh khoảng 150 ms); khi tải trang và khi bấm "Dùng gợi ý" gọi `mode=suggest`, điền cột gợi ý hoặc điền sẵn các `<select>`. Lỗi mạng hiện thông báo trong khung kết quả, không để khung trống.
- [ ] **Step 5: Đổi `recommendCourseGrades`** để dùng `GpaForecast::suggest` trên phạm vi `graduation` (giữ nguyên hình dạng các dòng trả về: `target_letter`, `target_gpa`, `min_score_100`, `reason`...), để phần trợ lý và AI narrate dùng cùng con số. Cập nhật `reason` cho khớp (nêu rõ đây là tổ hợp điểm gợi ý, không còn "tối thiểu cho từng môn").
- [ ] **Step 6: Kiểm tra bằng tay trên máy có DB** với một sinh viên seed (`database/seed_v16_students.php`): chọn phạm vi `two_semesters`, đặt mục tiêu bằng GPA hiện tại; bấm "Dùng gợi ý" phải hiện "đạt"; đổi một môn xuống một bậc phải hiện "chưa đạt" và đúng số điểm thiếu; so con số GPA với `php -r` gọi `GpaForecast::evaluate` cùng đầu vào. `php -l` mọi file đã sửa.
- [ ] **Step 7: Commit** `git add public src && git commit -m "add GPA forecast table with live evaluation and suggestions"`.

### Task 6: Dọn code chết

**Files:**
- Modify: `src/src/models/GpaPlanner.php`
- Delete: `src/src/controllers/AlertControoler.php`, `AttendanceController.php`, `AuthController.php`, `GpaController.php`, `src/src/models/Alert.php`, `Attendance.php`, `Enrollment.php` (cả bảy file rỗng)

- [ ] **Step 1: Xác nhận không còn tham chiếu.** Chạy `grep -rn "calcRequiredGpa\|distributeGrades\|getEnrolledCoursesDetail\|projectSemesters\|getCoursesForPlanning" --include=*.php .` và `grep -rn "controllers/\|models/Alert\|models/Attendance\|models/Enrollment" --include=*.php .`; chỉ xóa hàm/file không có nơi gọi nào (ngoài chính định nghĩa).
- [ ] **Step 2: Xóa** các hàm không dùng khỏi `GpaPlanner` (giữ `getGradeScale`, `scoreToGrade`, `gpaToMinGrade`, `saveScenario`, `getScenarios`, `deleteScenario`) và các file rỗng nói trên.
- [ ] **Step 3: Kiểm tra:** `for f in $(find . -name '*.php' -not -path './.git/*' -not -path './storage/*'); do php -l $f; done` không báo lỗi; `php tests/run.php` đạt.
- [ ] **Step 4: Commit** `git add -A src && git commit -m "remove dead planner code and empty stubs"`.
