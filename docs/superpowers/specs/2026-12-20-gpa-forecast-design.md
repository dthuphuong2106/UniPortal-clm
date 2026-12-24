# Thiết kế: làm lại chức năng dự đoán GPA kỳ vọng

Ngày: 2026-12-20 · Trạng thái: đã được nhóm đồng ý ("ok")

## Mục đích

Sinh viên đặt GPA mong muốn và biết ngay cần đạt bao nhiêu ở các tín chỉ còn lại. Tính năng nằm trên cổng trường để dùng sẵn môn đã đăng ký và chương trình khung, không phải nhập lại.

## Vấn đề hiện tại (tìm thấy khi đọc code)

1. Không có bảng tự dự đoán (chọn điểm chữ từng môn). Mục 6 của `gpa_forecast.php` chỉ mô phỏng học cải thiện với một ô "GPA các kỳ còn lại".
2. Số tín chỉ còn lại luôn = 130 − tín chỉ đã tích lũy (`GpaAdvisor::getProfile`), không chọn được phạm vi (ví dụ 21 tín chỉ).
3. `GpaAdvisor::recommendCourseGrades` gán một mức điểm giống nhau cho mọi môn, không phối mức điểm theo tín chỉ.
4. `GpaPlanner::distributeGrades`, `getEnrolledCoursesDetail`, `projectSemesters`, `calcRequiredGpa` không được gọi ở đâu (code chết, trùng với GpaAdvisor).
5. `AcademicAlertService::recalcGpa` tính GPA theo điểm chữ của từng đầu điểm, lệch với GPA chính thức (`GpaModel`, `GpaAdvisor`).
6. `src/src/controllers/*` là file rỗng (có lỗi chính tả `AlertControoler.php`); đường dẫn `/UniPortal/public/...` viết cứng.

## Mục tiêu

- Một nguồn duy nhất tính GPA; cảnh báo, bảng điểm, dự đoán cho cùng một con số.
- Sinh viên chọn phạm vi tín chỉ: học kỳ này / học kỳ này và kỳ sau / đến khi tốt nghiệp.
- Chế độ gợi ý: tổ hợp điểm chữ từng môn đạt đúng mục tiêu với mức cố gắng thấp nhất, ưu tiên nâng điểm môn nhiều tín chỉ.
- Chế độ tự dự đoán: mỗi môn một ô chọn điểm chữ; GPA và "đạt / còn thiếu" cập nhật ngay; nút "dùng gợi ý" điền sẵn.
- Dự đoán không ghi vào Grade hay Enrollment.

## Không làm (non-goals)

- Không đổi quy chế tính điểm, thang điểm hay chính sách học lại (giữ `SystemConfig`).
- Chưa thiết kế lại giao diện toàn trang; chỉ thay các mục liên quan dự đoán.

## Hướng thực hiện (do tôi chọn, nhóm đồng ý ở mức thiết kế)

Gom logic vào `GpaAdvisor` (đã dùng điểm tổng kết có trọng số và chính sách học lại), thêm hai hàm thuần túy: tính tổ hợp điểm tối ưu và tính GPA từ bảng điểm chọn. Tính toán chạy ở server, có endpoint nhỏ để bảng cập nhật tức thì bằng JS. Các hàm của `GpaPlanner` còn dùng được thì chuyển sang, phần thừa xóa.

Phương án đã cân nhắc: (a) sửa tại chỗ từng hàm; (b) gom về một engine rồi dựng lại hai chế độ trên đó (chọn); (c) viết module mới song song (bị loại vì thêm bản sao thứ tư của công thức).

## Thuật toán gợi ý

Với M tín chỉ trong phạm vi, cần tổng điểm P = mục tiêu × (đã có + M) − điểm đã có. Chọn điểm chữ cho từng môn sao cho tổng (điểm × tín chỉ) ≥ P và tổng "mức nâng so với điểm sàn" nhỏ nhất. Giải bằng quy hoạch động theo tín chỉ (số môn nhỏ). Nếu ngay cả toàn A cũng không đủ thì báo "không khả thi" kèm GPA tối đa.

## Việc để người xây quyết định

- Cách đặt tên và tách file, miễn giữ đúng hành vi trên.
- Mức điểm sàn cho môn bắt buộc đạt (D) lấy từ `SystemConfig`.

## Kiểm thử

Test thuần PHP cho công thức: ví dụ GPA 3.2, 21 tín chỉ, 7 môn 3 tín; trường hợp đã đạt, không khả thi, không có tín chỉ, hai chính sách học lại. Test đồng nhất: `recalcGpa` và `GpaModel::getCumulative` cho cùng kết quả trên dữ liệu mẫu.
