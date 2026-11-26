/* Tickabo marketplace. Plain JS, no libraries, no build step. The page is complete without it:
   every event is in the server-rendered grid, and "Add to calendar" is plain links.
   1. Stage: a small WebGL shader behind the hero (ridged-noise haze + two stage lights + grain).
   2. Featured gallery: 3D hover gallery mechanics (after Lightswind's 3d-hover-gallery).
   3. Calendar: pick a date, see that day's events and the next dates.
   4. Pointer physics on fine pointers only: card tilt with foil sheen, magnetic primary button. */
(function () {
    'use strict';
    var reduce = window.matchMedia('(prefers-reduced-motion: reduce)').matches;
    var fine = window.matchMedia('(hover: hover) and (pointer: fine)').matches;
    var saveData = !!(navigator.connection && navigator.connection.saveData);

    /* ---------- 1. Stage shader ---------- */
    function stage(canvas) {
        var gl = canvas.getContext('webgl', { antialias: false, alpha: false, depth: false, powerPreference: 'low-power' });
        if (!gl) return;
        var vs = 'attribute vec2 p;void main(){gl_Position=vec4(p,0.,1.);}';
        var fs = [
            'precision mediump float;uniform vec2 r;uniform float t;uniform vec2 m;',
            'float h(vec2 p){return fract(sin(dot(p,vec2(127.1,311.7)))*43758.5453);}',
            'float n(vec2 p){vec2 i=floor(p),f=fract(p);f=f*f*(3.-2.*f);',
            'return mix(mix(h(i),h(i+vec2(1.,0.)),f.x),mix(h(i+vec2(0.,1.)),h(i+1.),f.x),f.y);}',
            'float rg(vec2 p){float s=0.,a=.5;for(int i=0;i<5;i++){float v=1.-abs(n(p)*2.-1.);s+=v*v*a;p=p*2.03+vec2(1.7,9.2);a*=.5;}return s;}',
            'void main(){vec2 uv=gl_FragCoord.xy/r;vec2 q=uv;q.x*=r.x/r.y;float k=t*.04;',
            'vec2 w=vec2(rg(q*1.6+vec2(k,-k*.6)),rg(q*1.6+vec2(-k*.7,k)+4.));',
            'float f=rg(q*1.2+w*1.1+vec2(0.,k));',
            'float L1=smoothstep(.95,0.,distance(uv,vec2(.78+m.x*.12,1.-m.y*.12)));',
            'float L2=smoothstep(.8,0.,distance(uv,vec2(.08,-.05)));',
            'vec3 c=vec3(.043,.290,.267)*(.72+.5*f);',
            'c=mix(c,vec3(.957,.647,.110),L1*f*.6);',
            'c=mix(c,vec3(.769,.165,.235),L2*f*.5);',
            'c*=.78+.22*smoothstep(0.,.75,uv.x);',
            'c+=(h(gl_FragCoord.xy+fract(t))-.5)*.035;',
            'gl_FragColor=vec4(c,1.);}'
        ].join('');
        function sh(type, src) { var s = gl.createShader(type); gl.shaderSource(s, src); gl.compileShader(s); return gl.getShaderParameter(s, gl.COMPILE_STATUS) ? s : null; }
        var v = sh(gl.VERTEX_SHADER, vs), f = sh(gl.FRAGMENT_SHADER, fs);
        if (!v || !f) return;
        var prog = gl.createProgram(); gl.attachShader(prog, v); gl.attachShader(prog, f); gl.linkProgram(prog);
        if (!gl.getProgramParameter(prog, gl.LINK_STATUS)) return;
        gl.useProgram(prog);
        gl.bindBuffer(gl.ARRAY_BUFFER, gl.createBuffer());
        gl.bufferData(gl.ARRAY_BUFFER, new Float32Array([-1, -1, 3, -1, -1, 3]), gl.STATIC_DRAW);
        var loc = gl.getAttribLocation(prog, 'p'); gl.enableVertexAttribArray(loc); gl.vertexAttribPointer(loc, 2, gl.FLOAT, false, 0, 0);
        var uR = gl.getUniformLocation(prog, 'r'), uT = gl.getUniformLocation(prog, 't'), uM = gl.getUniformLocation(prog, 'm');

        var SCALE = 0.5; // render at half resolution: it is haze, sharpness is wasted GPU on a phone
        var mx = 0, my = 0, tx = 0, ty = 0, visible = true, raf = 0, last = 0, t0 = performance.now();
        function size() {
            var w = Math.max(1, Math.round(canvas.clientWidth * SCALE)), hgt = Math.max(1, Math.round(canvas.clientHeight * SCALE));
            if (canvas.width !== w || canvas.height !== hgt) { canvas.width = w; canvas.height = hgt; gl.viewport(0, 0, w, hgt); }
        }
        function draw(now) {
            size();
            mx += (tx - mx) * 0.05; my += (ty - my) * 0.05;
            gl.uniform2f(uR, canvas.width, canvas.height);
            gl.uniform1f(uT, (now - t0) / 1000);
            gl.uniform2f(uM, mx, my);
            gl.drawArrays(gl.TRIANGLES, 0, 3);
        }
        function loop(now) {
            raf = 0;
            if (!visible || document.hidden) return;
            if (now - last > 33) { last = now; draw(now); } // ~30 fps is plenty for slow haze
            raf = requestAnimationFrame(loop);
        }
        function start() { if (!raf && !reduce && !saveData) raf = requestAnimationFrame(loop); }

        draw(t0 + 8000);
        canvas.classList.add('is-live');
        if (reduce || saveData) { window.addEventListener('resize', function () { draw(t0 + 8000); }); return; }
        if ('IntersectionObserver' in window) {
            new IntersectionObserver(function (e) { visible = e[0].isIntersecting; if (visible) start(); }).observe(canvas);
        }
        document.addEventListener('visibilitychange', start);
        if (fine) {
            canvas.parentElement.addEventListener('pointermove', function (e) {
                var r = canvas.getBoundingClientRect();
                tx = (e.clientX - r.left) / r.width - 0.5; ty = (e.clientY - r.top) / r.height - 0.5;
            });
        }
        start();
    }

    /* ---------- 2. Featured gallery ---------- */
    function gallery(root) {
        var items = Array.prototype.slice.call(root.querySelectorAll('[data-g-item]'));
        var toggles = items.map(function (it) { return it.querySelector('.g-toggle'); });
        function activate(i) {
            items.forEach(function (it, j) {
                it.classList.toggle('is-active', j === i);
                toggles[j].setAttribute('aria-pressed', j === i ? 'true' : 'false');
            });
        }
        items.forEach(function (it, i) {
            // Unlike the original (which collapses on mouse leave), one event always stays open, so touch users see details.
            if (fine) it.addEventListener('pointerenter', function () { activate(i); });
            toggles[i].addEventListener('click', function () { activate(i); });
            toggles[i].addEventListener('focus', function () { activate(i); });
            toggles[i].addEventListener('keydown', function (e) {
                var d = e.key === 'ArrowRight' || e.key === 'ArrowDown' ? 1 : e.key === 'ArrowLeft' || e.key === 'ArrowUp' ? -1 : 0;
                if (!d) return;
                e.preventDefault();
                toggles[(i + d + items.length) % items.length].focus();
            });
        });
    }

    /* ---------- 3. Calendar ---------- */
    function calendar(root) {
        var months = Array.prototype.slice.call(root.querySelectorAll('.cal-month'));
        function showMonth(key) { months.forEach(function (m) { m.hidden = m.getAttribute('data-month') !== key; }); }
        function select(key, fromUser) {
            var panel = root.querySelector('.cal-panel[data-panel="' + key + '"]');
            if (!panel) return;
            root.querySelectorAll('.cal-panel').forEach(function (p) { p.hidden = p !== panel; });
            root.querySelectorAll('.cal-cell--has').forEach(function (c) {
                var on = c.getAttribute('data-day') === key;
                c.classList.toggle('is-on', on); c.setAttribute('aria-pressed', on ? 'true' : 'false');
            });
            showMonth(key.slice(0, 7));
            if (fromUser && window.innerWidth < 720) panel.scrollIntoView({ block: 'nearest', behavior: reduce ? 'auto' : 'smooth' });
        }
        root.addEventListener('click', function (e) {
            var day = e.target.closest('[data-day]');
            if (day) { select(day.getAttribute('data-day'), true); return; }
            var step = e.target.closest('[data-step]');
            if (step) {
                var cur = months.findIndex(function (m) { return !m.hidden; });
                var next = months[cur + parseInt(step.getAttribute('data-step'), 10)];
                if (next) { showMonth(next.getAttribute('data-month')); var b = next.querySelector('[data-step="' + step.getAttribute('data-step') + '"]'); (b && !b.disabled ? b : next.querySelector('[data-step]:not([disabled])')).focus(); }
            }
        });
    }

    /* ---------- 4. Pointer physics (fine pointers, motion allowed) ---------- */
    function tilt(card) {
        var poster = card.querySelector('.poster'), frame = 0, px = 0, py = 0;
        function apply() {
            frame = 0;
            var r = card.getBoundingClientRect(), x = (px - r.left) / r.width, y = (py - r.top) / r.height;
            card.style.setProperty('--ry', ((x - 0.5) * 5).toFixed(2) + 'deg');
            card.style.setProperty('--rx', ((0.5 - y) * 3).toFixed(2) + 'deg');
            if (poster) poster.style.setProperty('--sheen', Math.round(x * 140 - 20) + '%');
        }
        card.addEventListener('pointerenter', function () { card.classList.add('is-tilting'); });
        card.addEventListener('pointermove', function (e) { px = e.clientX; py = e.clientY; if (!frame) frame = requestAnimationFrame(apply); });
        card.addEventListener('pointerleave', function () {
            if (frame) cancelAnimationFrame(frame); frame = 0;
            card.classList.remove('is-tilting'); // release springs back via the stylesheet easing
            card.style.removeProperty('--rx'); card.style.removeProperty('--ry');
        });
    }
    function magnetic(el) {
        el.addEventListener('pointermove', function (e) {
            var r = el.getBoundingClientRect();
            var dx = e.clientX - (r.left + r.width / 2), dy = e.clientY - (r.top + r.height / 2);
            el.style.transform = 'translate(' + (dx * 0.18).toFixed(1) + 'px,' + (dy * 0.28).toFixed(1) + 'px)';
        });
        el.addEventListener('pointerleave', function () { el.style.transform = ''; });
    }

    var canvas = document.querySelector('.hero-stage');
    if (canvas) { try { stage(canvas); } catch (e) { /* static stage light stays */ } }
    var g = document.querySelector('.gallery'); if (g) gallery(g);
    var c = document.querySelector('.cal'); if (c) calendar(c);
    if (fine && !reduce) {
        document.querySelectorAll('.card').forEach(tilt);
        document.querySelectorAll('[data-magnetic]').forEach(magnetic);
    }
})();
