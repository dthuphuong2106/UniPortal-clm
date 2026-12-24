/**
 * UniPortal – GPA forecast table.
 * All math is done by the server (api/gpa_forecast.php → GpaForecast); this file
 * only collects the choices, calls the API and shows the answer.
 *
 * Two views (data-view on #gf-card):
 *   semester   – the courses being studied now; the goal is this semester's GPA.
 *   graduation – every remaining course; the goal is the graduation GPA.
 */
(function () {
    'use strict';

    var card = document.getElementById('gf-card');
    var table = document.getElementById('gf-table');
    if (!card || !table) return;

    var endpoint = card.dataset.endpoint;
    var view = card.dataset.view === 'graduation' ? 'graduation' : 'semester';
    var rows = Array.prototype.slice.call(table.querySelectorAll('tbody tr'));

    var gpaEl = document.getElementById('gf-gpa');
    var semEl = document.getElementById('gf-sem-gpa');
    var semSubEl = document.getElementById('gf-sem-sub');
    var gradEl = document.getElementById('gf-grad-gpa');
    var gradSubEl = document.getElementById('gf-grad-sub');
    var gradHintEl = document.getElementById('gf-grad-hint');
    var noticeEl = document.getElementById('gf-notice');
    var msgEl = document.getElementById('gf-message');
    var creditsEl = document.getElementById('gf-credits');
    var useBtn = document.getElementById('gf-use-suggestion');
    var semInput = document.getElementById('gf-sem-target');
    var keepCum = document.getElementById('gf-keep-cum');

    var seq = 0;          // ignore out-of-order responses
    var timer = null;

    function included(row) { return row.querySelector('.gf-include').checked; }

    // '' when empty or not a number
    function semTargetValue() {
        if (!semInput) return '';
        var v = parseFloat(semInput.value);
        return isNaN(v) ? '' : String(Math.max(0, Math.min(4, v)));
    }

    // In the semester view the graduation goal only applies if the student ticks the box.
    function cumulativeTarget() {
        if (view === 'semester' && !(keepCum && keepCum.checked)) return '0';
        return card.dataset.target;
    }

    function needsSemTarget() { return view === 'semester' && semTargetValue() === ''; }

    function buildBody(mode) {
        var fd = new FormData();
        fd.append('_csrf', card.dataset.csrf);
        fd.append('mode', mode);
        fd.append('scope', card.dataset.scope);
        fd.append('target', cumulativeTarget());
        if (view === 'semester' && semTargetValue() !== '') fd.append('sem_target', semTargetValue());
        var credits = 0;
        rows.forEach(function (row) {
            var code = row.dataset.code;
            if (!included(row)) {
                fd.append('skip[]', code);
                return;
            }
            credits += parseInt(row.dataset.credits, 10) || 0;
            var pick = row.querySelector('.gf-pick').value;
            if (mode === 'evaluate' && pick !== '') fd.append('picks[' + code + ']', pick);
        });
        if (creditsEl) creditsEl.textContent = String(credits);
        return fd;
    }

    function call(mode) {
        var id = ++seq;
        return fetch(endpoint, { method: 'POST', body: buildBody(mode), credentials: 'same-origin' })
            .then(function (r) {
                return r.json().catch(function () { return { ok: false, error: 'Phản hồi không hợp lệ.' }; });
            })
            .then(function (data) {
                if (id !== seq) return null;   // a newer request superseded this one
                if (!data.ok) throw new Error(data.error || 'Lỗi không xác định.');
                return data.result;
            });
    }

    function fmt(v) { return v === null || v === undefined ? '—' : Number(v).toFixed(2); }
    function set(el, text) { if (el) el.textContent = text; }

    function setTiles(r) {
        set(gpaEl, fmt(r ? r.gpa : null));
        set(semEl, fmt(r ? r.semester_gpa : null));
        set(gradEl, fmt(r ? r.graduation_gpa : null));
        if (!r) { set(gradHintEl, ''); return; }

        var sub = r.semester_credits > 0
            ? r.semester_credits + ' tín chỉ đang học đã chọn điểm'
            : 'Chọn điểm cho các môn đang học để xem GPA học kỳ này';
        if (r.sem_target !== null && r.sem_target !== undefined) {
            if (r.semester_meets === true) sub += ' · ✅ đạt mục tiêu ' + fmt(r.sem_target);
            else if (r.semester_meets === false) sub += ' · ⚠️ chưa đạt mục tiêu ' + fmt(r.sem_target);
            else sub += ' · mục tiêu ' + fmt(r.sem_target);
        }
        set(semSubEl, sub);
        set(gradSubEl, 'Tín chỉ chưa chọn điểm được tính theo mức trung bình ' + fmt(r.assumed_gp) + ' (thang 4)');
        set(gradHintEl, r.graduation_gpa === null || r.graduation_gpa === undefined ? '' :
            'Nếu các tín chỉ còn lại sau học kỳ này giữ mức ' + fmt(r.assumed_gp) + ' (thang 4), GPA khi ra trường khoảng ' +
            fmt(r.graduation_gpa) + '.');
    }

    function showNotice(kind, text) {
        if (!noticeEl) return;
        if (!text) { noticeEl.style.display = 'none'; return; }
        var palette = {
            warn: ['#fffbeb', '#fde68a', '#92400e'],
            ok:   ['#ecfdf5', '#a7f3d0', '#065f46']
        }[kind];
        noticeEl.style.display = 'block';
        noticeEl.style.background = palette[0];
        noticeEl.style.border = '1px solid ' + palette[1];
        noticeEl.style.color = palette[2];
        noticeEl.textContent = text;
    }

    function showError(err) {
        setTiles(null);
        msgEl.textContent = '⚠️ ' + (err && err.message ? err.message : 'Không tính được lúc này.');
    }

    function renderGraduation(r) {
        var target = fmt(r.target);
        if (r.total_credits <= 0) {
            msgEl.textContent = 'Chưa có dữ liệu tín chỉ để tính GPA.';
        } else if (r.unpicked_credits > 0) {
            var need = r.needed_avg_for_rest;
            if (need !== null && need > 4) {
                msgEl.textContent = '❌ Dù các môn còn trống đạt tối đa, GPA cao nhất chỉ là ' + fmt(r.max_possible) +
                    ' (mục tiêu ' + target + ').';
            } else if (need !== null && need <= 0) {
                msgEl.textContent = '✅ Mục tiêu ' + target + ' đã đạt dù các môn còn trống ở mức thấp nhất. GPA tạm tính trên các môn đã chọn.';
            } else {
                msgEl.textContent = 'GPA tạm tính trên các môn đã chọn. Các môn còn trống cần đạt trung bình ít nhất ' +
                    fmt(need) + ' (thang 4) để đạt mục tiêu ' + target + '.';
            }
        } else if (r.meets) {
            msgEl.textContent = '✅ Đạt mục tiêu ' + target + ' với bảng điểm dự đoán này.';
        } else {
            msgEl.textContent = '⚠️ Chưa đạt mục tiêu ' + target + ': còn thiếu ' + fmt(r.points_short) +
                ' điểm tín chỉ (điểm × tín chỉ). Hãy nâng điểm một vài môn nhiều tín chỉ.';
        }
    }

    function renderSemester(r) {
        if (r.sem_target === null || r.sem_target === undefined) {
            msgEl.textContent = 'Nhập mục tiêu GPA học kỳ này để xem gợi ý và đánh giá.';
            return;
        }
        var t = fmt(r.sem_target);
        var text;
        if (r.semester_meets === true) {
            text = '✅ Đạt mục tiêu học kỳ ' + t + ' với bảng điểm này. GPA tích lũy sau học kỳ: ' + fmt(r.gpa) + '.';
        } else if (r.semester_meets === false) {
            text = '⚠️ Chưa đạt mục tiêu học kỳ ' + t + ': còn thiếu ' + fmt(r.semester_points_short) +
                ' điểm tín chỉ (điểm × tín chỉ). Hãy nâng điểm một vài môn nhiều tín chỉ.';
        } else if (r.semester_needed_avg_for_rest !== null && r.semester_needed_avg_for_rest !== undefined) {
            var need = r.semester_needed_avg_for_rest;
            if (need > 4) text = '❌ Dù các môn còn trống đạt tối đa, học kỳ này không thể đạt ' + t + '.';
            else if (need <= 0) text = '✅ Mục tiêu học kỳ ' + t + ' đã chắc chắn đạt dù các môn còn trống ở mức thấp nhất.';
            else text = 'Các môn còn trống cần đạt trung bình ít nhất ' + fmt(need) + ' (thang 4) để học kỳ này đạt ' + t + '.';
        } else {
            text = 'Chọn điểm dự đoán cho các môn đang học, hoặc bấm “Dùng gợi ý”.';
        }
        if (keepCum && keepCum.checked && r.unpicked_credits === 0) {
            text += r.meets
                ? ' ✅ GPA tích lũy đạt mục tiêu ' + fmt(r.target) + '.'
                : ' ⚠️ GPA tích lũy chưa đạt mục tiêu ' + fmt(r.target) + '.';
        }
        msgEl.textContent = text;
    }

    function renderEvaluation(r) {
        setTiles(r);
        if (view === 'semester') renderSemester(r); else renderGraduation(r);
    }

    function evaluate() {
        call('evaluate').then(function (r) { if (r) renderEvaluation(r); }).catch(showError);
    }

    function scheduleEvaluate() {
        clearTimeout(timer);
        timer = setTimeout(evaluate, 150);
    }

    function clearSuggestionColumn() {
        rows.forEach(function (row) {
            var chip = row.querySelector('.gf-suggest');
            chip.textContent = '—';
            chip.className = 'gf-suggest chip chip--slate';
            chip.title = '';
        });
    }

    function applySuggestionColumn(r) {
        var maxed = r.status === 'unachievable';
        rows.forEach(function (row) {
            var chip = row.querySelector('.gf-suggest');
            var letter = r.picks ? r.picks[row.dataset.code] : null;
            chip.textContent = included(row) && letter ? letter + (maxed ? ' (tối đa)' : '') : '—';
            chip.className = 'gf-suggest chip ' + (maxed ? 'chip--amber' : 'chip--slate');
            chip.title = maxed ? 'Mục tiêu không thể đạt trong phạm vi này, đây là mức cao nhất' : '';
        });
        if (maxed) {
            showNotice('warn', 'Mục tiêu tích lũy ' + fmt(r.target) + ' không thể đạt chỉ với các tín chỉ trong bảng: ' +
                'GPA tích lũy cao nhất là ' + fmt(r.max_possible) + ' (kể cả khi mọi môn đạt điểm cao nhất), ' +
                'nên cột gợi ý hiện mức cao nhất cho mọi môn. ' +
                (view === 'semester'
                    ? 'Hãy bỏ chọn “giữ GPA tích lũy”, hoặc chuyển sang tab “Đến khi tốt nghiệp”.'
                    : 'Hãy hạ mục tiêu ở mục 2.'));
        } else if (r.status === 'achieved') {
            showNotice('ok', view === 'semester'
                ? 'Mục tiêu đã đạt ngay cả khi các môn ở mức điểm sàn.'
                : 'Bạn đã đạt mục tiêu ' + fmt(r.target) + ': chỉ cần giữ điểm sàn ở các môn trong bảng.');
        } else {
            showNotice('', '');
        }
    }

    function loadSuggestionColumn() {
        if (needsSemTarget()) {
            clearSuggestionColumn();
            showNotice('warn', 'Nhập mục tiêu GPA học kỳ để xem gợi ý điểm tối thiểu cho từng môn.');
            return Promise.resolve(null);
        }
        return call('suggest').then(function (r) {
            if (!r) return null;
            applySuggestionColumn(r);
            return r;
        });
    }

    function refresh() {
        loadSuggestionColumn().then(evaluate).catch(showError);
    }

    function useSuggestion() {
        if (needsSemTarget()) { refresh(); return; }
        call('suggest').then(function (r) {
            if (!r) return;
            applySuggestionColumn(r);
            rows.forEach(function (row) {
                var letter = r.picks ? r.picks[row.dataset.code] : '';
                row.querySelector('.gf-pick').value = included(row) && letter ? letter : '';
            });
            if (r.status === 'unachievable') {
                setTiles(r);
                msgEl.textContent = '❌ Mục tiêu tích lũy ' + fmt(r.target) + ' không thể đạt trong phạm vi này: GPA tích lũy cao nhất có thể là ' +
                    fmt(r.max_possible) + ' dù mọi môn đạt điểm cao nhất.';
            } else {
                evaluate();
            }
        }).catch(showError);
    }

    rows.forEach(function (row) {
        row.querySelector('.gf-pick').addEventListener('change', scheduleEvaluate);
        row.querySelector('.gf-include').addEventListener('change', function () {
            row.style.opacity = included(row) ? '' : '.45';
            refresh();
        });
    });
    if (useBtn) useBtn.addEventListener('click', useSuggestion);

    if (semInput) {
        var semTimer = null;
        var syncTabLinks = function () {
            // keep the semester goal when switching view
            Array.prototype.forEach.call(document.querySelectorAll('a.gf-view-tab'), function (a) {
                var href = a.getAttribute('href').replace(/&(amp;)?sem_target=[^&]*/, '');
                var v = semTargetValue();
                a.setAttribute('href', v === '' ? href : href + '&sem_target=' + encodeURIComponent(v));
            });
        };
        var onSemChange = function () {
            syncTabLinks();
            clearTimeout(semTimer);
            semTimer = setTimeout(refresh, 300);
        };
        semInput.addEventListener('input', onSemChange);
        Array.prototype.forEach.call(document.querySelectorAll('.gf-sem-preset'), function (b) {
            b.addEventListener('click', function () { semInput.value = b.dataset.value; onSemChange(); });
        });
        if (keepCum) keepCum.addEventListener('change', refresh);
        syncTabLinks();
    }

    refresh();
})();
