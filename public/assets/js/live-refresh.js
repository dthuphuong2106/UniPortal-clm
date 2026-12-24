/**
 * UniPortal – live refresh for assignment / submission pages.
 * Polls api/assignment_live.php; when the data (or a deadline) changes, the
 * page reloads itself keeping the scroll position. If the user is typing,
 * has picked a file or has a dialog open, nothing is thrown away: a banner
 * offers the reload instead.
 */
(function () {
    'use strict';

    var script   = document.currentScript;
    var ENDPOINT = (script && script.getAttribute('data-endpoint')) || '../../api/assignment_live.php';
    var INTERVAL = 5000;
    var KEY      = 'uniportal-live-scroll:' + location.pathname + location.search;

    var lastHash = null;
    var dirty    = false;
    var pending  = false;
    var busy     = false;

    // Restore scroll saved just before an automatic reload.
    try {
        var saved = sessionStorage.getItem(KEY);
        if (saved) {
            sessionStorage.removeItem(KEY);
            var s = JSON.parse(saved);
            window.addEventListener('load', function () {
                window.scrollTo(0, s.y || 0);
                (s.inner || []).forEach(function (v, i) {
                    var el = scrollers()[i];
                    if (el) el.scrollTop = v;
                });
            });
        }
    } catch (e) { /* storage unavailable – ignore */ }

    function scrollers() {
        return Array.prototype.filter.call(document.querySelectorAll('[class*="scroll"], .modal-box'), function (el) {
            return el.scrollHeight > el.clientHeight;
        });
    }

    // A form the user has started filling in must never be discarded.
    document.addEventListener('input', function (e) {
        var f = e.target && e.target.form;
        if (f && (f.method || '').toLowerCase() === 'post') dirty = true;
    }, true);
    document.addEventListener('change', function (e) {
        var f = e.target && e.target.form;
        if (f && (f.method || '').toLowerCase() === 'post') dirty = true;
    }, true);

    function dialogOpen() {
        var open = false;
        document.querySelectorAll('.modal-bg, [id^="modal"]').forEach(function (m) {
            if (m.offsetParent !== null || getComputedStyle(m).display === 'flex') {
                if (getComputedStyle(m).display !== 'none') open = true;
            }
        });
        return open;
    }

    function userIsBusy() {
        var a = document.activeElement;
        var typing = a && (a.tagName === 'TEXTAREA' ||
            (a.tagName === 'INPUT' && /^(text|number|search|datetime-local|date|time|email)$/i.test(a.type)));
        var files = Array.prototype.some.call(document.querySelectorAll('input[type=file]'), function (i) {
            return i.files && i.files.length > 0;
        });
        return dirty || typing || files || dialogOpen();
    }

    function banner() {
        if (document.getElementById('live-update-banner')) return;
        var box = document.createElement('div');
        box.id = 'live-update-banner';
        box.setAttribute('role', 'status');
        box.style.cssText = 'position:fixed;left:50%;bottom:20px;transform:translateX(-50%);z-index:3000;' +
            'background:#001634;color:#fff;padding:11px 16px;border-radius:12px;font-size:13px;font-weight:600;' +
            'box-shadow:0 8px 24px rgba(0,22,52,.35);display:flex;gap:12px;align-items:center;';
        var t = document.createElement('span');
        t.textContent = 'Có cập nhật mới cho bài tập.';
        var b = document.createElement('button');
        b.type = 'button';
        b.textContent = 'Tải lại';
        b.style.cssText = 'background:#fdcc35;color:#001634;border:0;border-radius:8px;padding:6px 12px;font-weight:800;cursor:pointer;';
        b.addEventListener('click', reloadNow);
        box.appendChild(t);
        box.appendChild(b);
        document.body.appendChild(box);
    }

    function reloadNow() {
        try {
            sessionStorage.setItem(KEY, JSON.stringify({
                y: window.pageYOffset,
                inner: scrollers().map(function (el) { return el.scrollTop; })
            }));
        } catch (e) { /* ignore */ }
        location.reload();
    }

    function onChange() {
        if (userIsBusy()) { pending = true; banner(); return; }
        reloadNow();
    }

    function poll() {
        if (busy || document.hidden) return;
        busy = true;
        fetch(ENDPOINT, { credentials: 'same-origin', headers: { 'Accept': 'application/json' }, cache: 'no-store' })
            .then(function (r) { return r.ok ? r.json() : null; })
            .then(function (d) {
                if (!d || !d.ok) return;
                if (lastHash === null) { lastHash = d.hash; return; }
                if (d.hash !== lastHash) {
                    lastHash = d.hash;
                    onChange();
                } else if (pending && !userIsBusy()) {
                    reloadNow();
                }
            })
            .catch(function () { /* transient network error – keep polling */ })
            .then(function () { busy = false; });
    }

    poll();
    setInterval(poll, INTERVAL);
    document.addEventListener('visibilitychange', function () { if (!document.hidden) poll(); });
})();
