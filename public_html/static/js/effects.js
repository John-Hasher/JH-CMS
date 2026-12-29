(function () {
    'use strict';

    const EFFECT = (document.body?.dataset?.siteEffect || 'none').toLowerCase();
    if (!EFFECT || EFFECT === 'none') return;

    const INTENSITY_KEY = (document.body?.dataset?.siteEffectIntensity || 'medium').toLowerCase();
    const INTENSITY = INTENSITY_KEY === 'low' ? 0.55 : (INTENSITY_KEY === 'high' ? 1.6 : 1.0);
    const STORAGE_KEY = 'jh_effects_off';

    let canvas = null;
    let ctx = null;
    let lightsEl = null;
    let rafId = 0;
    let running = false;
    let isDark = document.documentElement.getAttribute('data-bs-theme') === 'dark';
    let vw = 0;
    let vh = 0;
    let dpr = 1;
    let lastTs = 0;
    let state = null;
    let themeObserver = null;

    const rand = (min, max) => min + Math.random() * (max - min);
    const pick = (arr) => arr[Math.floor(Math.random() * arr.length)];
    const scaled = (base, min, max) => Math.max(min, Math.min(max, Math.round(base * INTENSITY)));

    function isMuted() {
        try {
            return localStorage.getItem(STORAGE_KEY) === '1';
        } catch {
            return false;
        }
    }

    function setMuted(muted) {
        try {
            if (muted) localStorage.setItem(STORAGE_KEY, '1');
            else localStorage.removeItem(STORAGE_KEY);
        } catch {
            // ignore storage errors
        }
    }

    function updateToggleButton() {
        const btn = document.getElementById('siteEffectToggleBtn');
        if (!btn) return;
        const off = isMuted();
        btn.setAttribute('aria-pressed', off ? 'false' : 'true');
        const label = btn.querySelector('[data-effect-label]');
        if (label) {
            label.textContent = off ? 'Effects: Off' : 'Effects: On';
        }
    }

    function resize() {
        if (!canvas || !ctx) return;
        vw = Math.max(1, window.innerWidth);
        vh = Math.max(1, window.innerHeight);
        dpr = Math.min(1.5, window.devicePixelRatio || 1);
        canvas.width = Math.round(vw * dpr);
        canvas.height = Math.round(vh * dpr);
        ctx.setTransform(dpr, 0, 0, dpr, 0, 0);
        if (EFFECT === 'matrix' && state) {
            initMatrixColumns(state);
        }
    }

    function ensureLights() {
        if (EFFECT !== 'christmas' || lightsEl) return;
        const wrap = document.createElement('div');
        wrap.className = 'jh-xmas-lights';
        wrap.setAttribute('aria-hidden', 'true');
        const count = Math.max(12, Math.min(44, Math.floor(window.innerWidth / 44)));
        const frag = document.createDocumentFragment();
        for (let i = 0; i < count; i++) {
            const bulb = document.createElement('span');
            bulb.className = 'jh-xmas-bulb jh-xmas-bulb--' + (i % 5);
            frag.appendChild(bulb);
        }
        wrap.appendChild(frag);
        document.body.appendChild(wrap);
        lightsEl = wrap;
    }

    function removeLights() {
        if (lightsEl) {
            lightsEl.remove();
            lightsEl = null;
        }
    }

    /* ---------------- Snow (shared by snow & christmas) ---------------- */
    function initSnow() {
        const count = scaled(Math.min(120, Math.floor((vw * vh) / 14000)), 24, 190);
        const flakes = [];
        for (let i = 0; i < count; i++) {
            flakes.push({
                x: rand(0, vw),
                y: rand(-vh, vh),
                r: rand(1.3, 4.2),
                vy: rand(22, 62),
                vx: rand(-12, 12),
                phase: rand(0, Math.PI * 2),
                sway: rand(14, 38),
                alpha: rand(0.35, 0.9),
            });
        }
        return { flakes };
    }

    function stepSnow(s, dt) {
        ctx.clearRect(0, 0, vw, vh);
        const fill = isDark ? '255,255,255' : '130,170,220';
        for (const f of s.flakes) {
            f.phase += dt * rand(0.9, 1.4);
            f.y += f.vy * dt;
            f.x += (f.vx + Math.sin(f.phase) * f.sway * 0.5) * dt;
            if (f.y > vh + 8) {
                f.y = -8;
                f.x = rand(0, vw);
            }
            if (f.x < -12) f.x = vw + 12;
            else if (f.x > vw + 12) f.x = -12;

            ctx.beginPath();
            ctx.arc(f.x, f.y, f.r, 0, Math.PI * 2);
            ctx.fillStyle = `rgba(${fill},${f.alpha.toFixed(2)})`;
            ctx.fill();
        }
    }

    /* ---------------- New Year (fireworks + confetti) ---------------- */
    const NY_COLORS = ['#ffd166', '#ff595e', '#1982c4', '#8ac926', '#ff924c', '#c77dff', '#ffffff'];

    function initNewYear() {
        const confettiCount = scaled(42, 16, 90);
        const confetti = [];
        for (let i = 0; i < confettiCount; i++) {
            confetti.push({
                x: rand(0, vw),
                y: rand(-vh, vh),
                w: rand(5, 9),
                h: rand(3, 6),
                vy: rand(35, 85),
                vx: rand(-20, 20),
                rot: rand(0, Math.PI * 2),
                vrot: rand(-3.5, 3.5),
                color: pick(NY_COLORS),
                phase: rand(0, Math.PI * 2),
            });
        }
        return { confetti, rockets: [], sparks: [], nextLaunch: 0.4 };
    }

    function launchRocket(s) {
        s.rockets.push({
            x: rand(vw * 0.12, vw * 0.88),
            y: vh + 10,
            vx: rand(-45, 45),
            vy: -rand(vh * 0.55, vh * 0.85),
            targetY: rand(vh * 0.12, vh * 0.44),
            color: pick(NY_COLORS),
            trail: [],
        });
    }

    function explodeRocket(s, r) {
        const count = scaled(34, 18, 60);
        for (let i = 0; i < count; i++) {
            const angle = (Math.PI * 2 * i) / count + rand(-0.08, 0.08);
            const speed = rand(55, 190);
            s.sparks.push({
                x: r.x,
                y: r.y,
                vx: Math.cos(angle) * speed,
                vy: Math.sin(angle) * speed,
                life: 0,
                maxLife: rand(0.9, 1.6),
                color: Math.random() < 0.25 ? '#ffd166' : r.color,
                size: rand(1.6, 2.8),
            });
        }
    }

    function stepNewYear(s, dt) {
        ctx.clearRect(0, 0, vw, vh);

        s.nextLaunch -= dt;
        const maxRockets = scaled(3, 1, 5);
        if (s.nextLaunch <= 0 && s.rockets.length < maxRockets) {
            launchRocket(s);
            s.nextLaunch = rand(0.7, 1.9) / Math.max(0.7, INTENSITY);
        }

        for (let i = s.rockets.length - 1; i >= 0; i--) {
            const r = s.rockets[i];
            r.trail.push({ x: r.x, y: r.y });
            if (r.trail.length > 7) r.trail.shift();
            r.x += r.vx * dt;
            r.y += r.vy * dt;
            r.vy += 120 * dt;

            for (let t = 0; t < r.trail.length; t++) {
                const pt = r.trail[t];
                ctx.beginPath();
                ctx.arc(pt.x, pt.y, 1.5, 0, Math.PI * 2);
                ctx.fillStyle = `rgba(255,214,102,${((t + 1) / r.trail.length) * 0.5})`;
                ctx.fill();
            }

            if (r.y <= r.targetY || r.vy >= -20) {
                explodeRocket(s, r);
                s.rockets.splice(i, 1);
            }
        }

        for (let i = s.sparks.length - 1; i >= 0; i--) {
            const sp = s.sparks[i];
            sp.life += dt;
            if (sp.life >= sp.maxLife) {
                s.sparks.splice(i, 1);
                continue;
            }
            sp.x += sp.vx * dt;
            sp.y += sp.vy * dt;
            sp.vx *= 0.985;
            sp.vy = sp.vy * 0.985 + 95 * dt;
            const alpha = Math.max(0, 1 - sp.life / sp.maxLife);
            ctx.globalAlpha = alpha * (isDark ? 0.95 : 0.78);
            ctx.fillStyle = sp.color;
            ctx.beginPath();
            ctx.arc(sp.x, sp.y, sp.size, 0, Math.PI * 2);
            ctx.fill();
        }
        ctx.globalAlpha = 1;

        for (const c of s.confetti) {
            c.phase += dt * 2.1;
            c.y += c.vy * dt;
            c.x += (c.vx + Math.sin(c.phase) * 24) * dt;
            c.rot += c.vrot * dt;
            if (c.y > vh + 12) {
                c.y = -12;
                c.x = rand(0, vw);
            }
            ctx.save();
            ctx.translate(c.x, c.y);
            ctx.rotate(c.rot);
            ctx.globalAlpha = 0.78;
            ctx.fillStyle = c.color;
            ctx.fillRect(-c.w / 2, -c.h / 2, c.w, c.h);
            ctx.restore();
        }
        ctx.globalAlpha = 1;
    }

    /* ---------------- Halloween (embers, ghosts & bats) ---------------- */
    function initHalloween() {
        const emberCount = scaled(40, 16, 80);
        const embers = [];
        for (let i = 0; i < emberCount; i++) {
            embers.push({
                x: rand(0, vw),
                y: rand(0, vh),
                r: rand(1.4, 3.6),
                vy: -rand(18, 52),
                vx: rand(-14, 14),
                phase: rand(0, Math.PI * 2),
                color: Math.random() < 0.7 ? '255,119,0' : '168,85,247',
                alpha: rand(0.28, 0.75),
            });
        }
        const creatures = [];
        const creatureCount = scaled(6, 3, 12);
        for (let i = 0; i < creatureCount; i++) {
            const isBat = i % 2 === 0;
            creatures.push({
                kind: isBat ? 'bat' : 'ghost',
                x: rand(0, vw),
                y: rand(vh * 0.08, vh * 0.85),
                vx: (Math.random() < 0.5 ? -1 : 1) * rand(isBat ? 42 : 18, isBat ? 78 : 34),
                phase: rand(0, Math.PI * 2),
                scale: rand(0.75, 1.25),
            });
        }
        return { embers, creatures };
    }

    function drawBat(x, y, s, flap) {
        ctx.save();
        ctx.translate(x, y);
        ctx.scale(s, s);
        ctx.fillStyle = isDark ? 'rgba(18,14,28,0.82)' : 'rgba(42,32,58,0.62)';
        const wy = Math.sin(flap) * 7;
        ctx.beginPath();
        ctx.moveTo(0, 0);
        ctx.quadraticCurveTo(-8, -10 + wy, -18, -2 + wy);
        ctx.quadraticCurveTo(-10, 4, -5, 2);
        ctx.lineTo(0, 6);
        ctx.lineTo(5, 2);
        ctx.quadraticCurveTo(10, 4, 18, -2 + wy);
        ctx.quadraticCurveTo(8, -10 + wy, 0, 0);
        ctx.fill();
        ctx.restore();
    }

    function drawGhost(x, y, s) {
        ctx.save();
        ctx.translate(x, y);
        ctx.scale(s, s);
        ctx.fillStyle = isDark ? 'rgba(240,244,255,0.28)' : 'rgba(110,120,145,0.24)';
        ctx.beginPath();
        ctx.arc(0, -6, 10, Math.PI, 0, false);
        ctx.lineTo(10, 10);
        ctx.lineTo(5, 6);
        ctx.lineTo(0, 10);
        ctx.lineTo(-5, 6);
        ctx.lineTo(-10, 10);
        ctx.closePath();
        ctx.fill();
        ctx.fillStyle = isDark ? 'rgba(20,20,30,0.6)' : 'rgba(45,45,60,0.45)';
        ctx.beginPath();
        ctx.arc(-3.5, -6, 1.7, 0, Math.PI * 2);
        ctx.arc(3.5, -6, 1.7, 0, Math.PI * 2);
        ctx.fill();
        ctx.restore();
    }

    function stepHalloween(s, dt) {
        ctx.clearRect(0, 0, vw, vh);
        for (const e of s.embers) {
            e.phase += dt * 1.8;
            e.y += e.vy * dt;
            e.x += (e.vx + Math.sin(e.phase) * 14) * dt;
            if (e.y < -10) {
                e.y = vh + 10;
                e.x = rand(0, vw);
            }
            ctx.beginPath();
            ctx.arc(e.x, e.y, e.r, 0, Math.PI * 2);
            ctx.fillStyle = `rgba(${e.color},${e.alpha.toFixed(2)})`;
            ctx.fill();
        }
        for (const c of s.creatures) {
            c.phase += dt * (c.kind === 'bat' ? 9 : 1.8);
            c.x += c.vx * dt;
            c.y += Math.sin(c.phase * (c.kind === 'bat' ? 0.25 : 1)) * 18 * dt;
            if (c.x < -50) c.x = vw + 40;
            if (c.x > vw + 50) c.x = -40;
            if (c.kind === 'bat') drawBat(c.x, c.y, c.scale, c.phase);
            else drawGhost(c.x, c.y, c.scale);
        }
    }

    /* ---------------- Autumn Falling Leaves ---------------- */
    const AUTUMN_COLORS = ['#d97706', '#ea580c', '#b91c1c', '#f59e0b', '#9a3412'];

    function initAutumn() {
        const count = scaled(36, 14, 72);
        const leaves = [];
        for (let i = 0; i < count; i++) {
            leaves.push({
                x: rand(0, vw),
                y: rand(-vh, vh),
                size: rand(6, 12),
                vy: rand(26, 56),
                vx: rand(-18, 22),
                rot: rand(0, Math.PI * 2),
                vrot: rand(-2.2, 2.2),
                phase: rand(0, Math.PI * 2),
                color: pick(AUTUMN_COLORS),
                alpha: rand(0.55, 0.88),
            });
        }
        return { leaves };
    }

    function stepAutumn(s, dt) {
        ctx.clearRect(0, 0, vw, vh);
        for (const l of s.leaves) {
            l.phase += dt * 1.6;
            l.y += l.vy * dt;
            l.x += (l.vx + Math.sin(l.phase) * 32) * dt;
            l.rot += l.vrot * dt;
            if (l.y > vh + 20) {
                l.y = -20;
                l.x = rand(0, vw);
            }
            if (l.x < -20) l.x = vw + 20;
            else if (l.x > vw + 20) l.x = -20;

            ctx.save();
            ctx.translate(l.x, l.y);
            ctx.rotate(l.rot);
            ctx.globalAlpha = l.alpha;
            ctx.fillStyle = l.color;
            ctx.beginPath();
            ctx.moveTo(0, -l.size);
            ctx.quadraticCurveTo(l.size * 0.85, -l.size * 0.2, 0, l.size);
            ctx.quadraticCurveTo(-l.size * 0.85, -l.size * 0.2, 0, -l.size);
            ctx.fill();
            ctx.restore();
        }
        ctx.globalAlpha = 1;
    }

    /* ---------------- Spring Cherry Blossoms ---------------- */
    const CHERRY_COLORS = ['#f9a8d4', '#fbcfe8', '#f472b6', '#fda4af'];

    function initCherry() {
        const count = scaled(38, 16, 75);
        const petals = [];
        for (let i = 0; i < count; i++) {
            petals.push({
                x: rand(0, vw),
                y: rand(-vh, vh),
                size: rand(5, 9),
                vy: rand(22, 48),
                vx: rand(-12, 24),
                rot: rand(0, Math.PI * 2),
                vrot: rand(-2.4, 2.4),
                phase: rand(0, Math.PI * 2),
                color: pick(CHERRY_COLORS),
                alpha: rand(0.5, 0.88),
            });
        }
        return { petals };
    }

    function stepCherry(s, dt) {
        ctx.clearRect(0, 0, vw, vh);
        for (const p of s.petals) {
            p.phase += dt * 1.9;
            p.y += p.vy * dt;
            p.x += (p.vx + Math.sin(p.phase) * 28) * dt;
            p.rot += p.vrot * dt;
            if (p.y > vh + 16) {
                p.y = -16;
                p.x = rand(0, vw);
            }
            if (p.x < -16) p.x = vw + 16;
            else if (p.x > vw + 16) p.x = -16;

            ctx.save();
            ctx.translate(p.x, p.y);
            ctx.rotate(p.rot);
            ctx.scale(1, 0.55 + Math.abs(Math.cos(p.phase)) * 0.45);
            ctx.globalAlpha = p.alpha;
            ctx.fillStyle = p.color;
            ctx.beginPath();
            ctx.ellipse(0, 0, p.size, p.size * 0.55, 0, 0, Math.PI * 2);
            ctx.fill();
            ctx.restore();
        }
        ctx.globalAlpha = 1;
    }

    /* ---------------- Valentine Floating Hearts ---------------- */
    const HEART_COLORS = ['#fb7185', '#f43f5e', '#ec4899', '#e11d48'];

    function initHearts() {
        const count = scaled(24, 10, 48);
        const hearts = [];
        for (let i = 0; i < count; i++) {
            hearts.push({
                x: rand(0, vw),
                y: rand(0, vh + 40),
                size: rand(7, 15),
                vy: -rand(20, 48),
                phase: rand(0, Math.PI * 2),
                color: pick(HEART_COLORS),
                alpha: rand(0.28, 0.62),
            });
        }
        return { hearts };
    }

    function stepHearts(s, dt) {
        ctx.clearRect(0, 0, vw, vh);
        for (const h of s.hearts) {
            h.phase += dt * 1.4;
            h.y += h.vy * dt;
            h.x += Math.sin(h.phase) * 18 * dt;
            if (h.y < -30) {
                h.y = vh + 24;
                h.x = rand(0, vw);
            }
            const sz = h.size;
            ctx.save();
            ctx.translate(h.x, h.y);
            ctx.globalAlpha = h.alpha;
            ctx.fillStyle = h.color;
            ctx.beginPath();
            ctx.moveTo(0, sz * 0.35);
            ctx.bezierCurveTo(-sz, -sz * 0.3, -sz * 0.55, -sz, 0, -sz * 0.45);
            ctx.bezierCurveTo(sz * 0.55, -sz, sz, -sz * 0.3, 0, sz * 0.35);
            ctx.fill();
            ctx.restore();
        }
        ctx.globalAlpha = 1;
    }

    /* ---------------- Twinkling Starfield ---------------- */
    function initStars() {
        const count = scaled(65, 25, 130);
        const stars = [];
        for (let i = 0; i < count; i++) {
            stars.push({
                x: rand(0, vw),
                y: rand(0, vh),
                r: rand(0.9, 2.4),
                phase: rand(0, Math.PI * 2),
                speed: rand(1.1, 3.2),
            });
        }
        return { stars, shooter: null, nextShoot: rand(2.5, 6) };
    }

    function stepStars(s, dt) {
        ctx.clearRect(0, 0, vw, vh);
        const rgb = isDark ? '255,250,220' : '99,102,241';
        for (const st of s.stars) {
            st.phase += dt * st.speed;
            const alpha = (0.18 + 0.62 * (0.5 + 0.5 * Math.sin(st.phase))) * (isDark ? 1 : 0.65);
            ctx.beginPath();
            ctx.arc(st.x, st.y, st.r, 0, Math.PI * 2);
            ctx.fillStyle = `rgba(${rgb},${alpha.toFixed(2)})`;
            ctx.fill();
        }

        s.nextShoot -= dt;
        if (!s.shooter && s.nextShoot <= 0) {
            s.shooter = {
                x: rand(vw * 0.05, vw * 0.65),
                y: rand(0, vh * 0.35),
                vx: rand(340, 520),
                vy: rand(160, 260),
                life: 0,
                maxLife: 0.75,
            };
            s.nextShoot = rand(4, 9);
        }
        if (s.shooter) {
            const sh = s.shooter;
            sh.life += dt;
            sh.x += sh.vx * dt;
            sh.y += sh.vy * dt;
            const alpha = Math.max(0, 1 - sh.life / sh.maxLife);
            ctx.strokeStyle = `rgba(${rgb},${(alpha * 0.85).toFixed(2)})`;
            ctx.lineWidth = 2;
            ctx.beginPath();
            ctx.moveTo(sh.x, sh.y);
            ctx.lineTo(sh.x - sh.vx * 0.14, sh.y - sh.vy * 0.14);
            ctx.stroke();
            if (sh.life >= sh.maxLife) s.shooter = null;
        }
    }

    /* ---------------- Matrix Digital Rain ---------------- */
    const MATRIX_CHARS = '0123456789ABCDEFアイウエオカキクケコサシスセソタチツテト';

    function initMatrixColumns(s) {
        const fontSize = 14;
        const step = Math.max(1, Math.round(2 / Math.max(0.55, INTENSITY)));
        const totalCols = Math.max(1, Math.floor(vw / fontSize));
        s.fontSize = fontSize;
        s.drops = [];
        for (let i = 0; i < totalCols; i += step) {
            s.drops.push({
                x: i * fontSize,
                y: rand(-vh, vh),
                vy: rand(90, 210),
                chars: Array.from({ length: 10 }, () => MATRIX_CHARS[Math.floor(Math.random() * MATRIX_CHARS.length)]),
                swapTimer: rand(0.05, 0.25),
            });
        }
    }

    function initMatrix() {
        const s = { fontSize: 14, drops: [] };
        initMatrixColumns(s);
        return s;
    }

    function stepMatrix(s, dt) {
        ctx.clearRect(0, 0, vw, vh);
        ctx.font = `${s.fontSize}px monospace`;
        const headColor = isDark ? 'rgba(134,239,172,0.5)' : 'rgba(22,163,74,0.34)';
        const tailRgb = isDark ? '34,197,94' : '21,128,61';
        const tailMax = isDark ? 0.26 : 0.16;

        for (const d of s.drops) {
            d.y += d.vy * dt;
            d.swapTimer -= dt;
            if (d.swapTimer <= 0) {
                d.swapTimer = rand(0.08, 0.24);
                const idx = Math.floor(Math.random() * d.chars.length);
                d.chars[idx] = MATRIX_CHARS[Math.floor(Math.random() * MATRIX_CHARS.length)];
            }
            if (d.y - d.chars.length * s.fontSize > vh) {
                d.y = rand(-180, -20);
                d.vy = rand(90, 210);
            }
            for (let i = 0; i < d.chars.length; i++) {
                const cy = d.y - i * s.fontSize;
                if (cy < -s.fontSize || cy > vh + s.fontSize) continue;
                ctx.fillStyle = i === 0
                    ? headColor
                    : `rgba(${tailRgb},${((1 - i / d.chars.length) * tailMax).toFixed(2)})`;
                ctx.fillText(d.chars[i], d.x, cy);
            }
        }
    }

    const EFFECTS = {
        snow: { init: initSnow, step: stepSnow },
        christmas: { init: initSnow, step: stepSnow },
        newyear: { init: initNewYear, step: stepNewYear },
        halloween: { init: initHalloween, step: stepHalloween },
        autumn: { init: initAutumn, step: stepAutumn },
        cherry: { init: initCherry, step: stepCherry },
        hearts: { init: initHearts, step: stepHearts },
        stars: { init: initStars, step: stepStars },
        matrix: { init: initMatrix, step: stepMatrix },
    };

    const impl = EFFECTS[EFFECT];
    if (!impl) return;

    function loop(ts) {
        if (!running || document.hidden) {
            rafId = 0;
            return;
        }
        const dt = lastTs ? Math.min(0.05, (ts - lastTs) / 1000) : 0.016;
        lastTs = ts;
        impl.step(state, dt);
        rafId = window.requestAnimationFrame(loop);
    }

    function start() {
        if (running || isMuted()) return;
        running = true;
        if (!canvas) {
            canvas = document.createElement('canvas');
            canvas.className = 'jh-effect-canvas';
            canvas.setAttribute('aria-hidden', 'true');
            document.body.appendChild(canvas);
            ctx = canvas.getContext('2d');
        }
        resize();
        state = impl.init();
        ensureLights();
        lastTs = 0;
        rafId = window.requestAnimationFrame(loop);
    }

    function stop() {
        running = false;
        if (rafId) {
            window.cancelAnimationFrame(rafId);
            rafId = 0;
        }
        if (canvas) {
            canvas.remove();
            canvas = null;
            ctx = null;
        }
        removeLights();
        state = null;
    }

    function bindEvents() {
        window.addEventListener('resize', () => {
            if (running) resize();
        }, { passive: true });

        document.addEventListener('visibilitychange', () => {
            if (!running) return;
            if (document.hidden) {
                if (rafId) {
                    window.cancelAnimationFrame(rafId);
                    rafId = 0;
                }
            } else if (!rafId) {
                lastTs = 0;
                rafId = window.requestAnimationFrame(loop);
            }
        });

        themeObserver = new MutationObserver(() => {
            isDark = document.documentElement.getAttribute('data-bs-theme') === 'dark';
        });
        themeObserver.observe(document.documentElement, { attributes: true, attributeFilter: ['data-bs-theme'] });

        const btn = document.getElementById('siteEffectToggleBtn');
        if (btn) {
            btn.addEventListener('click', () => {
                const nextMuted = !isMuted();
                setMuted(nextMuted);
                updateToggleButton();
                if (nextMuted) stop();
                else start();
            });
        }
    }

    function boot() {
        updateToggleButton();
        bindEvents();
        start();
    }

    if (document.readyState === 'loading') {
        document.addEventListener('DOMContentLoaded', boot, { once: true });
    } else {
        boot();
    }
})();
