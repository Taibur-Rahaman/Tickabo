/* Tickabo marketplace (v3). Plain JS, no libraries, no build step. The page is complete without it:
   every event is in the server-rendered grid, search is a normal GET form, "Add to calendar" is plain links.
   1. Calendar: pick a date, see that day's events and the next dates.
   2. "/" focuses the search box (the nav shows the key as a hint). */
(function () {
    'use strict';
    var reduce = window.matchMedia('(prefers-reduced-motion: reduce)').matches;

    function calendar(root) {
        var months = Array.prototype.slice.call(root.querySelectorAll('.cal-month'));
        function showMonth(key) { months.forEach(function (m) { m.hidden = m.getAttribute('data-month') !== key; }); }
        function select(key, fromUser) {
            var panel = root.querySelector('.cal-panel[data-panel="' + key + '"]');
            if (!panel) return;
            root.querySelectorAll('.cal-panel').forEach(function (p) { p.hidden = p !== panel; });
            root.querySelectorAll('.cal-cell--has').forEach(function (c) {
                var on = c.getAttribute('data-day') === key;
                c.classList.toggle('is-on', on);
                c.setAttribute('aria-pressed', on ? 'true' : 'false');
            });
            showMonth(key.slice(0, 7));
            if (fromUser && window.innerWidth < 720) panel.scrollIntoView({ block: 'nearest', behavior: reduce ? 'auto' : 'smooth' });
        }
        root.addEventListener('click', function (e) {
            var day = e.target.closest('[data-day]');
            if (day) { select(day.getAttribute('data-day'), true); return; }
            var step = e.target.closest('[data-step]');
            if (!step) return;
            var dir = parseInt(step.getAttribute('data-step'), 10);
            var cur = months.findIndex(function (m) { return !m.hidden; });
            var next = months[cur + dir];
            if (!next) return;
            showMonth(next.getAttribute('data-month'));
            var same = next.querySelector('[data-step="' + dir + '"]');
            (same && !same.disabled ? same : next.querySelector('[data-step]:not([disabled])')).focus();
        });
    }

    var c = document.querySelector('.cal');
    if (c) calendar(c);

    /* Brief H, H-F1b v2 (F1b-2): a long event description is clamped to ~6 lines (CSS
       .ev-about-text); show the "আরও পড়ুন" button only when the text is actually clamped,
       and let it expand/collapse the full text. Checked now and again on load, so a late
       font swap cannot leave the button hidden while the text is clamped. */
    function aboutClamp() {
        var text = document.getElementById('evAboutText');
        var more = document.getElementById('evAboutMore');
        if (!text || !more) return;
        if (text.scrollHeight > text.clientHeight + 2) {
            more.hidden = false;
            if (!more.dataset.wired) {
                more.dataset.wired = '1';
                more.addEventListener('click', function () {
                    var open = text.classList.toggle('is-expanded');
                    more.textContent = open ? (more.dataset.readLess || 'Show less') : (more.dataset.readMore || 'Read more');
                    more.setAttribute('aria-expanded', open ? 'true' : 'false');
                });
            }
        }
    }
    aboutClamp();
    window.addEventListener('load', aboutClamp);

    document.addEventListener('keydown', function (e) {
        if (e.key !== '/' || e.ctrlKey || e.metaKey || e.altKey) return;
        var t = e.target;
        if (t && (t.isContentEditable || /^(INPUT|TEXTAREA|SELECT)$/.test(t.tagName))) return;
        var box = document.querySelector('[data-search]');
        if (!box || box.offsetParent === null) box = document.getElementById('hero-q');
        if (box) { e.preventDefault(); box.focus(); }
    });
})();
