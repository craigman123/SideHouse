(function () {
    const roots = document.querySelectorAll('body.christmas-theme');
    const motionPreference = window.matchMedia
        ? window.matchMedia('(prefers-reduced-motion: reduce)')
        : { matches: false };

    roots.forEach(initTheme);

    function initTheme(root) {
        const layoutRoot = root.querySelector('.landing-wrapper, .auth-wrapper');
        const layer = layoutRoot?.querySelector('.christmas-decoration-layer');
        if (!layoutRoot || !layer) return;

        const garland = layer.querySelector('.christmas-garland');
        const hangers = Array.from(layer.querySelectorAll('[data-christmas-swing]'));
        // The old page-sized snow canvas is replaced by one viewport-fixed canvas (see createSnow).
        layer.querySelector('.christmas-snowfall')?.remove();

        const items = hangers.map(element => ({
            element,
            box: null,
            angle: 0,
            velocity: 0,
        }));

        let boxRefreshFrame = 0;
        let pointerFrame = 0;
        let swayFrame = 0;
        let lastSwayTime = 0;
        let previousPoint = null;
        let pendingSamples = [];
        let motionListenersInstalled = false;
        let mutationObserver = null;
        let snow = null;
        let checkClock = 0;

        renderGarland();
        refreshBoxes();
        window.addEventListener('resize', onResize, { passive: true });

        const resizeObserver = typeof ResizeObserver === 'undefined'
            ? null
            : new ResizeObserver(scheduleBoxRefresh);
        resizeObserver?.observe(layoutRoot);
        resizeObserver?.observe(layer);
        hangers.forEach(hanger => resizeObserver?.observe(hanger));

        if (typeof motionPreference.addEventListener === 'function') {
            motionPreference.addEventListener('change', onMotionChange);
        } else if (typeof motionPreference.addListener === 'function') {
            motionPreference.addListener(onMotionChange);
        }

        if (!motionPreference.matches) enableMotion();

        function enableMotion() {
            if (!motionListenersInstalled) {
                motionListenersInstalled = true;
                document.addEventListener('mousemove', onMouseMove, { passive: true });
                document.addEventListener('touchstart', onTouchStart, { passive: true });
                document.addEventListener('touchmove', onTouchMove, { passive: true });
                document.addEventListener('scroll', scheduleBoxRefresh, { capture: true, passive: true });
                document.addEventListener('visibilitychange', onVisibilityChange);
                mutationObserver = typeof MutationObserver === 'undefined'
                    ? null
                    : new MutationObserver(scheduleBoxRefresh);
                mutationObserver?.observe(layoutRoot, { childList: true, subtree: true });
            }

            if (!snow) snow = createSnow();
            snow?.start();
        }

        function renderGarland() {
            if (!garland) return;
            const tileHeight = garland.clientHeight;
            const tileWidth = tileHeight * (630 / 240);
            const containerWidth = garland.clientWidth;
            if (!tileHeight || !tileWidth || !containerWidth) return;

            const needed = Math.ceil(containerWidth / tileWidth) + 1;
            while (garland.children.length < needed) {
                const tile = document.createElement('img');
                tile.className = 'christmas-garland-tile';
                tile.src = garland.dataset.garlandSrc;
                tile.width = 630;
                tile.height = 240;
                tile.loading = 'lazy';
                tile.decoding = 'async';
                tile.alt = '';
                tile.setAttribute('aria-hidden', 'true');
                garland.appendChild(tile);
            }
            while (garland.children.length > needed) {
                garland.lastElementChild.remove();
            }
        }

        function refreshBoxes() {
            items.forEach(item => {
                const rect = item.element.getBoundingClientRect();
                if (!rect.width || !rect.height) {
                    item.box = null;
                    return;
                }
                item.box = {
                    left: rect.left - 5,
                    right: rect.right + 5,
                    top: rect.top - 5,
                    bottom: rect.bottom + 5,
                };
            });
        }

        function scheduleBoxRefresh() {
            if (boxRefreshFrame || document.hidden) return;
            boxRefreshFrame = requestAnimationFrame(() => {
                boxRefreshFrame = 0;
                renderGarland();
                refreshBoxes();
            });
        }

        function onResize() {
            scheduleBoxRefresh();
            snow?.scheduleRebuild();
        }

        function onMouseMove(event) {
            queuePoint(event.clientX, event.clientY, false);
        }

        function onTouchStart(event) {
            const touch = event.changedTouches[0];
            if (touch) queuePoint(touch.clientX, touch.clientY, true);
        }

        function onTouchMove(event) {
            const touch = event.touches[0];
            if (touch) queuePoint(touch.clientX, touch.clientY, false);
        }

        function queuePoint(x, y, tap) {
            if (motionPreference.matches || document.hidden) return;
            const dx = previousPoint && !tap ? x - previousPoint.x : 0;
            const dy = previousPoint && !tap ? y - previousPoint.y : 0;
            previousPoint = { x, y };
            pendingSamples.push({ x, y, dx, dy, tap });
            if (pendingSamples.length > 64) pendingSamples.shift();
            if (!pointerFrame) pointerFrame = requestAnimationFrame(processPointerSamples);
        }

        function processPointerSamples() {
            pointerFrame = 0;
            const samples = pendingSamples;
            pendingSamples = [];

            samples.forEach(sample => {
                snow?.sweepSample(sample);
                items.forEach(item => {
                    const box = item.box;
                    if (
                        !box
                        || sample.x < box.left
                        || sample.x > box.right
                        || sample.y < box.top
                        || sample.y > box.bottom
                    ) {
                        return;
                    }

                    const impulse = sample.tap && sample.dx === 0
                        ? 0.65
                        : Math.max(-1.25, Math.min(1.25, -sample.dx * 0.009));
                    item.velocity = Math.max(-1.8, Math.min(1.8, item.velocity + impulse));
                    requestSway();
                });
            });
        }

        function requestSway() {
            if (!swayFrame && !document.hidden) {
                lastSwayTime = 0;
                swayFrame = requestAnimationFrame(animateSway);
            }
        }

        function animateSway(time) {
            swayFrame = 0;
            if (document.hidden || motionPreference.matches) return;

            const delta = lastSwayTime
                ? Math.min((time - lastSwayTime) / 1000, 0.04)
                : 0;
            lastSwayTime = time;
            let moving = false;

            items.forEach(item => {
                if (Math.abs(item.angle) < 0.002 && Math.abs(item.velocity) < 0.01) {
                    item.angle = 0;
                    item.velocity = 0;
                    item.element.style.transform = 'rotate(0deg)';
                    return;
                }

                item.velocity += -item.angle * 9 * delta;
                item.velocity *= Math.exp(-2.2 * delta);
                item.angle += item.velocity * delta;
                item.angle = Math.max(-0.38, Math.min(0.38, item.angle));
                item.element.style.transform = `rotate(${item.angle}rad)`;
                moving = true;
            });

            if (moving) {
                swayFrame = requestAnimationFrame(animateSway);
            } else {
                lastSwayTime = 0;
            }
        }

        function onVisibilityChange() {
            if (document.hidden) {
                cancelAnimationFrame(swayFrame);
                cancelAnimationFrame(pointerFrame);
                cancelAnimationFrame(boxRefreshFrame);
                swayFrame = 0;
                pointerFrame = 0;
                boxRefreshFrame = 0;
                previousPoint = null;
                pendingSamples = [];
                snow?.pause();
                return;
            }

            scheduleBoxRefresh();
            snow?.resume();
            if (items.some(item => item.angle !== 0 || item.velocity !== 0)) requestSway();
        }

        function onMotionChange() {
            if (motionPreference.matches) {
                cancelAnimationFrame(swayFrame);
                cancelAnimationFrame(pointerFrame);
                swayFrame = 0;
                pointerFrame = 0;
                previousPoint = null;
                pendingSamples = [];
                items.forEach(item => {
                    item.angle = 0;
                    item.velocity = 0;
                    item.element.style.transform = 'rotate(0deg)';
                });
                snow?.destroy();
                snow = null;
                return;
            }

            refreshBoxes();
            enableMotion();
        }

        /*
         * Snow engine. One viewport-fixed canvas draws everything:
         *  - ambient snowfall (flakes that land on a surface add to its pile),
         *  - snow piles that follow the real shape (border-radius) of panels and buttons,
         *    and sit on the letters of the main headings,
         *  - chunks that break off when the pointer sweeps a pile; they fall with gravity and
         *    land on whatever is below (another panel, a button, a letter) and stack there.
         * Nothing here ever receives pointer events.
         */
        function createSnow() {
            const BUTTONS_ALL = [
                '.nav-link-book',
                '.btn-hero-primary',
                '.floating-directions',
                'button[class*="theme-toggle"]',
                '.landing-nav .nav-link.active',
                '.auth-box button[type="submit"]',
            ];
            const BUTTONS_MOBILE = ['.btn-hero-primary', '.auth-box button[type="submit"]'];
            const TEXT_SELECTOR = '.hero h1, .book-now-intro h2, .stats-intro h2, .faq-intro h2, .member-cta-inner h2';
            const SPILL = [0, 1, -1, 2, -2, 3, -3];
            const MAX_POINTS = 400;

            const canvas = document.createElement('canvas');
            canvas.className = 'christmas-fx';
            canvas.setAttribute('aria-hidden', 'true');
            document.body.appendChild(canvas);
            const ctx = canvas.getContext('2d');
            if (!ctx) {
                canvas.remove();
                return null;
            }
            const measureCtx = document.createElement('canvas').getContext('2d');
            const sigRange = document.createRange();

            /* Where the heading's text actually sits right now. */
            function textSig(element) {
                sigRange.selectNodeContents(element);
                const r = sigRange.getBoundingClientRect();
                const h = element.getBoundingClientRect();
                return Math.round((r.left - h.left) * 2) + '|' + Math.round(r.width * 2) + '|' + Math.round(r.height);
            }

            /* Fast scrolling: the page scrolls ahead of the canvas, so piles are hidden briefly. */
            function onScroll() {
                const y = window.scrollY;
                if (Math.abs(y - lastScrollY) > FAST_SCROLL_PX) {
                    scrollingUntil = performance.now() + 180;
                }
                lastScrollY = y;
            }

            const glyphCanvas = document.createElement('canvas');
            const glyphCtx = glyphCanvas.getContext('2d', { willReadFrequently: true });

            /* Finds the top edge of a letter's ink, column by column. */
            function glyphTopProfile(char, font, width, height, ascent, n) {
                const pad = 4;
                const cw = Math.ceil(width) + pad * 2;
                const ch = Math.ceil(height) + pad * 2;
                glyphCanvas.width = cw;
                glyphCanvas.height = ch;
                glyphCtx.font = font;
                glyphCtx.textBaseline = 'alphabetic';
                glyphCtx.fillStyle = '#000';
                glyphCtx.fillText(char, pad, pad + ascent);
                const data = glyphCtx.getImageData(0, 0, cw, ch).data;

                const first = new Float32Array(n).fill(Infinity);
                let top = Infinity;
                for (let i = 0; i < n; i++) {
                    const x0 = Math.floor(pad + i * width / n);
                    const x1 = Math.max(x0 + 1, Math.ceil(pad + (i + 1) * width / n));
                    for (let x = x0; x < x1 && x < cw; x++) {
                        for (let y = 0; y < ch; y++) {
                            if (data[(y * cw + x) * 4 + 3] > 110) {
                                if (y - pad < first[i]) first[i] = y - pad;
                                break;
                            }
                        }
                    }
                    if (first[i] < top) top = first[i];
                }
                if (top === Infinity) return null;

                const drop = new Float32Array(n);
                let reach = 0;
                for (let i = 0; i < n; i++) {
                    if (first[i] === Infinity) {
                        drop[i] = 999; // no ink in this column, so no snow
                    } else {
                        drop[i] = first[i] - top;
                        reach = Math.max(reach, drop[i]);
                    }
                }
                return { drop, top, reach: Math.min(reach, 14) };
            }

            const surfaces = [];
            const hosts = [];
            const active = [];
            const flakes = [];
            const chunks = [];
            const dust = [];
            const piles = new WeakMap();
            const hostLetters = new WeakMap();
            const observed = new WeakSet();
            const opacityCache = new Map();
            let clipElements = [];

            const PX = new Float32Array(MAX_POINTS);
            const PT = new Float32Array(MAX_POINTS);
            const PB = new Float32Array(MAX_POINTS);
            const PH = new Float32Array(MAX_POINTS);

            let W = 0;
            let H = 0;
            let dpr = 1;
            let running = false;
            let rafId = 0;
            let lastTime = 0;
            let growClock = 0;
            let modalClock = 0;
            let modalBlocked = false;
            let mobile = false;
            let rebuildTimer = 0;
            let landSurface = null;
            let landIndex = 0;
            let scrollFade = 1;
            let scrollingUntil = 0;
            let lastScrollY = window.scrollY;
            const FAST_SCROLL_PX = 24; // pixels per scroll event that counts as "fast"

            const clamp = (value, low, high) => Math.max(low, Math.min(high, value));
            const smooth = t => t * t * (3 - 2 * t);

            const surfaceObserver = typeof ResizeObserver === 'undefined'
                ? null
                : new ResizeObserver(() => scheduleRebuild());

            /* ---------- piles ---------- */

            function makeTargets(n, maxH) {
                const raw = new Float32Array(n);
                let value = 0.5;
                for (let i = 0; i < n; i++) {
                    value = clamp(value + (Math.random() - 0.5) * 0.7, 0, 1);
                    raw[i] = value;
                }
                const out = new Float32Array(n);
                for (let i = 0; i < n; i++) {
                    const a = raw[Math.max(0, i - 1)];
                    const c = raw[Math.min(n - 1, i + 1)];
                    out[i] = maxH * (0.55 + 0.45 * ((a + 2 * raw[i] + c) / 4));
                }
                return out;
            }

            function makePile(n, maxH) {
                const tgt = makeTargets(n, maxH);
                const hgt = new Float32Array(n);
                for (let i = 0; i < n; i++) hgt[i] = tgt[i] * (0.42 + Math.random() * 0.2);
                return { hgt, tgt };
            }

            function resample(source, n) {
                const out = new Float32Array(n);
                for (let i = 0; i < n; i++) {
                    const position = (i + 0.5) * source.length / n - 0.5;
                    const low = clamp(Math.floor(position), 0, source.length - 1);
                    const high = Math.min(source.length - 1, low + 1);
                    const fraction = clamp(position - low, 0, 1);
                    out[i] = source[low] * (1 - fraction) + source[high] * fraction;
                }
                return out;
            }

            function fitPile(pile, n) {
                if (pile.hgt.length !== n) {
                    pile.hgt = resample(pile.hgt, n);
                    pile.tgt = resample(pile.tgt, n);
                }
                return pile;
            }

            function getPile(element, n, maxH) {
                let pile = piles.get(element);
                if (!pile) {
                    pile = makePile(n, maxH);
                    piles.set(element, pile);
                }
                return fitPile(pile, n);
            }

            function getLetterPile(hostElement, index, n, maxH) {
                let map = hostLetters.get(hostElement);
                if (!map) {
                    map = new Map();
                    hostLetters.set(hostElement, map);
                }
                let pile = map.get(index);
                if (!pile) {
                    pile = makePile(n, maxH);
                    map.set(index, pile);
                }
                return fitPile(pile, n);
            }

            /* ---------- surfaces ---------- */

            function readRadii(element, w, h) {
                const style = getComputedStyle(element);
                const toPx = value => {
                    const first = String(value).split(' ')[0];
                    return first.endsWith('%') ? parseFloat(first) / 100 * w : (parseFloat(first) || 0);
                };
                const tl = toPx(style.borderTopLeftRadius);
                const tr = toPx(style.borderTopRightRadius);
                const br = toPx(style.borderBottomRightRadius);
                const bl = toPx(style.borderBottomLeftRadius);
                const factor = Math.min(
                    1,
                    tl + tr ? w / (tl + tr) : 1,
                    tl + bl ? h / (tl + bl) : 1,
                    bl + br ? w / (bl + br) : 1,
                    tr + br ? h / (tr + br) : 1,
                );
                return [tl * factor, tr * factor];
            }

            function observe(element) {
                if (!surfaceObserver || observed.has(element)) return;
                observed.add(element);
                surfaceObserver.observe(element);
            }

            function addElementSurface(element, maxH, kind, seen) {
                if (seen.has(element)) return;
                seen.add(element);
                const rect = element.getBoundingClientRect();
                if (!rect.width || !rect.height) {
                    observe(element);
                    return;
                }
                const [rl, rr] = readRadii(element, rect.width, rect.height);
                const n = clamp(Math.round(rect.width / 12), 3, 160);
                const pile = getPile(element, n, maxH);
                surfaces.push({
                    kind,
                    el: element,
                    host: null,
                    maxH,
                    rl,
                    rr,
                    w: rect.width,
                    n,
                    sw: rect.width / n,
                    hgt: pile.hgt,
                    tgt: pile.tgt,
                    x: 0,
                    y: 0,
                    ox: 0,
                    oy: 0,
                    alpha: 1,
                    fixed: Boolean(element.closest('.landing-nav-wrap')),
                    fade: element.closest('.fade-in'),
                });
                observe(element);
            }

            function addTextHost(element) {
                const hostRect = element.getBoundingClientRect();
                if (!hostRect.width || !hostRect.height) {
                    observe(element);
                    return;
                }
                const host = { el: element, rect: hostRect, alpha: 1, fade: element.closest('.fade-in'), sig: textSig(element) };
                hosts.push(host);
                observe(element);

                const walker = document.createTreeWalker(element, NodeFilter.SHOW_TEXT);
                const range = document.createRange();
                let index = 0;
                let node;
                while ((node = walker.nextNode())) {
                    const parent = node.parentElement;
                    const text = node.nodeValue || '';
                    if (!parent) {
                        index += text.length;
                        continue;
                    }
                    const style = getComputedStyle(parent);
                    const fontSize = parseFloat(style.fontSize) || 16;
                    measureCtx.font = `${style.fontStyle} ${style.fontWeight} ${fontSize}px ${style.fontFamily}`;

                    for (let i = 0; i < text.length; i++, index++) {
                        const character = text[i];
                        if (!/[\p{L}\p{N}]/u.test(character)) continue;

                        range.setStart(node, i);
                        range.setEnd(node, i + 1);
                        const box = range.getBoundingClientRect();
                        if (!box.width || !box.height) continue;

                        const shown = style.textTransform === 'uppercase'
                            ? character.toUpperCase()
                            : style.textTransform === 'lowercase' ? character.toLowerCase() : character;
                        const metrics = measureCtx.measureText(shown);
                        const ascent = metrics.fontBoundingBoxAscent || box.height * 0.8;
                        const maxH = clamp(fontSize * 0.07, 2.4, 6);
                        const n = Math.max(3, Math.round(box.width / 3));
                        const profile = glyphTopProfile(shown, measureCtx.font, box.width, box.height, ascent, n);
                        if (!profile) continue;
                        const pile = getLetterPile(element, index, n, maxH);

                        surfaces.push({
                            kind: 'letter',
                            el: element,
                            host,
                            maxH,
                            rl: profile.reach,
                            rr: profile.reach,
                            prof: profile.drop,
                            w: box.width,
                            n,
                            sw: box.width / n,
                            hgt: pile.hgt,
                            tgt: pile.tgt,
                            x: 0,
                            y: 0,
                            ox: box.left - hostRect.left,
                            oy: box.top + profile.top - hostRect.top,
                            alpha: 1,
                            fixed: false,
                            fade: null,
                        });
                    }
                }
            }

            function build() {
                surfaces.length = 0;
                hosts.length = 0;
                mobile = Boolean(window.matchMedia && window.matchMedia('(max-width: 600px)').matches);
                const seen = new Set();

                layoutRoot.querySelectorAll('[data-christmas-snow-panel]').forEach(element => {
                    const kind = element.dataset.christmasSnowPanel;
                    if (mobile && !['nav', 'booking', 'auth', 'footer'].includes(kind)) return;
                    addElementSurface(element, kind === 'nav' ? 8 : 12, 'panel', seen);
                });

                (mobile ? BUTTONS_MOBILE : BUTTONS_ALL).forEach(selector => {
                    layoutRoot.querySelectorAll(selector).forEach(element => {
                        addElementSurface(element, 5, 'button', seen);
                    });
                });

                layoutRoot.querySelectorAll(TEXT_SELECTOR).forEach(addTextHost);

                clipElements = Array.from(layoutRoot.querySelectorAll('.landing-nav, .landing-nav-actions'));
                setFlakeCount();
            }

            function scheduleRebuild() {
                if (!running || rebuildTimer) return;
                rebuildTimer = window.setTimeout(() => {
                    rebuildTimer = 0;
                    resize();
                    build();
                }, 150);
            }

            function resize() {
                dpr = Math.min(window.devicePixelRatio || 1, 1.5);
                W = document.documentElement.clientWidth || window.innerWidth;
                H = window.innerHeight;
                canvas.width = Math.ceil(W * dpr);
                canvas.height = Math.ceil(H * dpr);
                canvas.style.width = W + 'px';
                canvas.style.height = H + 'px';
            }

            /* ---------- geometry ---------- */

            function dropAt(s, u) {
                if (s.prof) {
                    const x = clamp(u / s.sw - 0.5, 0, s.n - 1);
                    const i = Math.floor(x);
                    const j = Math.min(s.n - 1, i + 1);
                    const a = s.prof[i];
                    const b = s.prof[j];
                    return a > 500 || b > 500 ? 999 : a + (b - a) * (x - i);
                }
                if (u < s.rl) {
                    const dx = s.rl - u;
                    return s.rl - Math.sqrt(Math.max(0, s.rl * s.rl - dx * dx));
                }
                if (u > s.w - s.rr) {
                    const dx = u - (s.w - s.rr);
                    return s.rr - Math.sqrt(Math.max(0, s.rr * s.rr - dx * dx));
                }
                return 0;
            }

            function coverAt(s, u, d) {
                const slide = s.maxH * 1.7 + 2;
                const slope = smooth(clamp(1 - d / slide, 0, 1));
                const fade = s.kind === 'letter' ? 1.5 : Math.max(4, Math.min(14, s.w * 0.3));
                const edge = Math.min(u, s.w - u) / fade;
                return slope * smooth(clamp(edge, 0, 1));
            }

            function opacityOf(element) {
                if (!element) return 1;
                let value = opacityCache.get(element);
                if (value === undefined) {
                    value = parseFloat(getComputedStyle(element).opacity);
                    if (Number.isNaN(value)) value = 1;
                    opacityCache.set(element, value);
                }
                return value;
            }

            function computeActive() {
                opacityCache.clear();
                active.length = 0;

                hosts.forEach(host => {
                    host.rect = host.el.getBoundingClientRect();
                    host.alpha = opacityOf(host.fade);
                });

                for (let k = 0; k < surfaces.length; k++) {
                    const s = surfaces[k];
                    if (s.host) {
                        s.x = s.host.rect.left + s.ox;
                        s.y = s.host.rect.top + s.oy;
                        s.alpha = s.host.alpha;
                    } else {
                        const rect = s.el.getBoundingClientRect();
                        if (!rect.width) continue;
                        s.x = rect.left;
                        s.y = rect.top;
                        s.w = rect.width;
                        s.sw = s.w / s.n;
                        s.alpha = opacityOf(s.fade);
                    }
                    if (s.alpha < 0.05) continue;
                    if (s.y > H + 30 || s.y + 60 < 0 || s.x > W + 20 || s.x + s.w < -20) continue;
                    active.push(s);
                }
            }

            /* ---------- physics ---------- */

            function findLanding(x, y0, y1, skip) {
                let best = Infinity;
                landSurface = null;
                for (let k = 0; k < active.length; k++) {
                    const s = active[k];
                    if (s === skip) continue;
                    if (x < s.x || x > s.x + s.w) continue;
                    if (y1 < s.y - s.maxH * 1.5 - 2 || y0 > s.y + Math.max(s.rl, s.rr) + 2) continue;
                    const u = x - s.x;
                    const d = dropAt(s, u);
                    const cover = coverAt(s, u, d);
                    if (cover < 0.25) continue;
                    const i = Math.min(s.n - 1, Math.floor(u / s.sw));
                    const top = s.y + d - s.hgt[i] * cover;
                    if (y0 <= top + 0.5 && y1 >= top && top < best) {
                        best = top;
                        landSurface = s;
                        landIndex = i;
                    }
                }
                return landSurface !== null;
            }

            function deposit(s, index, volume) {
                const cap = s.maxH * 1.4;
                let remaining = volume;
                for (let k = 0; k < SPILL.length && remaining > 0.02; k++) {
                    const j = index + SPILL[k];
                    if (j < 0 || j >= s.n) continue;
                    const add = Math.min(cap - s.hgt[j], remaining);
                    if (add > 0) {
                        s.hgt[j] += add;
                        remaining -= add;
                    }
                }
            }

            function puff(x, y, count, direction) {
                for (let i = 0; i < count && dust.length < 60; i++) {
                    const life = 0.3 + Math.random() * 0.2;
                    dust.push({
                        x,
                        y,
                        vx: (direction || (Math.random() < 0.5 ? -1 : 1)) * (8 + Math.random() * 22),
                        vy: -(12 + Math.random() * 22),
                        life,
                        total: life,
                        r: 0.9 + Math.random() * 1.2,
                    });
                }
            }

            function spawnChunks(s, x, y, volume, direction, speed, dy) {
                if (volume < 0.15) return;
                const count = Math.min(3, Math.ceil(volume / 1.2));
                for (let c = 0; c < count && chunks.length < 90; c++) {
                    chunks.push({
                        x: x + (Math.random() - 0.5) * s.sw,
                        y: y - 0.5,
                        vx: direction * (18 + Math.random() * 40 + speed * 2) + (Math.random() - 0.5) * 30,
                        vy: -(10 + Math.random() * 40) + clamp(dy, -10, 10) * 2,
                        r: clamp(0.9 + (volume / count) * 0.6 + Math.random() * 0.6, 1, 3.2),
                        vol: volume / count,
                        skip: s,
                        t: 0,
                    });
                }
                puff(x, y, 1, direction);
            }

            function sweep(px, py, dx, dy, speed) {
                const direction = dx >= 0 ? 1 : -1;
                for (let k = 0; k < active.length; k++) {
                    const s = active[k];
                    const reach = s.kind === 'letter' ? 8 : 15;
                    if (px < s.x - reach || px > s.x + s.w + reach) continue;
                    if (py < s.y - s.maxH * 1.6 - reach || py > s.y + Math.max(s.rl, s.rr) + reach) continue;

                    const u = px - s.x;
                    const first = Math.max(0, Math.floor((u - reach) / s.sw));
                    const last = Math.min(s.n - 1, Math.floor((u + reach) / s.sw));
                    for (let i = first; i <= last; i++) {
                        const height = s.hgt[i];
                        if (height < 0.3) continue;
                        const uc = (i + 0.5) * s.sw;
                        const d = dropAt(s, uc);
                        const cover = coverAt(s, uc, d);
                        if (cover < 0.2) continue;
                        const topY = s.y + d - height * cover;
                        if (py < topY - reach || py > s.y + d + reach * 0.7) continue;

                        const take = Math.min(height, 1.1 + speed * 0.06);
                        s.hgt[i] = height - take;

                        // Part of the swept snow is pushed onto the neighbouring snow and stacks there.
                        const j = i + direction;
                        let pushed = 0;
                        if (j >= 0 && j < s.n) {
                            pushed = Math.min(Math.max(0, s.maxH * 1.4 - s.hgt[j]), take * 0.45);
                            s.hgt[j] += pushed;
                        }
                        // The rest breaks off and falls.
                        spawnChunks(s, s.x + uc, topY, take - pushed, direction, speed, dy);
                    }
                }
            }

            function sweepSample(sample) {
                if (!running || modalBlocked) return;
                const distance = Math.hypot(sample.dx, sample.dy);
                if (distance < 0.5 || distance > 400) return;
                const steps = clamp(Math.ceil(distance / 8), 1, 14);
                for (let step = 1; step <= steps; step++) {
                    const t = step / steps;
                    sweep(
                        sample.x - sample.dx * (1 - t),
                        sample.y - sample.dy * (1 - t),
                        sample.dx,
                        sample.dy,
                        distance / steps,
                    );
                }
            }

            function makeFlake(randomY) {
                return {
                    x: Math.random() * W,
                    y: randomY ? Math.random() * H : -6 - Math.random() * 20,
                    r: 0.8 + Math.random() * 1.8,
                    v: 24 + Math.random() * 46,
                    drift: -10 + Math.random() * 20,
                    phase: Math.random() * 6.2832,
                };
            }

            function setFlakeCount() {
                const target = mobile
                    ? clamp(Math.round(W * H / 12000), 30, 70)
                    : clamp(Math.round(W * H / 9500), 70, 220);
                while (flakes.length < target) flakes.push(makeFlake(true));
                flakes.length = Math.min(flakes.length, target);
            }

            function stepFlakes(dt, time) {
                for (let i = 0; i < flakes.length; i++) {
                    const f = flakes[i];
                    const previousY = f.y;
                    f.y += f.v * dt;
                    f.x += (f.drift + Math.sin(time * 0.0007 + f.phase) * 9) * dt;
                    if (f.x < -6) f.x = W + 6;
                    else if (f.x > W + 6) f.x = -6;
                    if (f.y > H + 6) {
                        flakes[i] = makeFlake(false);
                        continue;
                    }
                    // A flake that crosses the top of a pile sometimes lands and adds to it.
                    if (findLanding(f.x, previousY, f.y, null) && Math.random() < 0.38) {
                        deposit(landSurface, landIndex, f.r * f.r * 0.22);
                        flakes[i] = makeFlake(false);
                    }
                }
            }

            function stepChunks(dt) {
                for (let i = chunks.length - 1; i >= 0; i--) {
                    const c = chunks[i];
                    c.t += dt;
                    c.vy = Math.min(c.vy + 760 * dt, 540);
                    c.vx *= Math.exp(-1.0 * dt);
                    const previousY = c.y;
                    c.x += c.vx * dt;
                    c.y += c.vy * dt;
                    if (c.y > H + 30 || c.x < -40 || c.x > W + 40) {
                        chunks.splice(i, 1);
                        continue;
                    }
                    if (c.vy > 0 && findLanding(c.x, previousY, c.y, c.t < 0.18 ? c.skip : null)) {
                        deposit(landSurface, landIndex, c.vol);
                        puff(c.x, c.y, 2, 0);
                        chunks.splice(i, 1);
                    }
                }
            }

            function stepDust(dt) {
                for (let i = dust.length - 1; i >= 0; i--) {
                    const d = dust[i];
                    d.life -= dt;
                    if (d.life <= 0) {
                        dust.splice(i, 1);
                        continue;
                    }
                    d.vy += 90 * dt;
                    d.x += d.vx * dt;
                    d.y += d.vy * dt;
                }
            }

            function growPiles() {
                for (let k = 0; k < surfaces.length; k++) {
                    const h = surfaces[k].hgt;
                    const t = surfaces[k].tgt;
                    for (let i = 0; i < h.length; i++) {
                        if (h[i] < t[i]) h[i] = Math.min(t[i], h[i] + 0.05 + Math.random() * 0.1);
                    }
                }
            }

            function modalOpen() {
                const overlays = document.querySelectorAll('.modal-overlay');
                for (let i = 0; i < overlays.length; i++) {
                    const style = getComputedStyle(overlays[i]);
                    if (style.display === 'none' || style.visibility === 'hidden' || parseFloat(style.opacity) <= 0.05) {
                        continue;
                    }
                    const rect = overlays[i].getBoundingClientRect();
                    if (rect.width >= W * 0.5 && rect.height >= H * 0.5 && rect.bottom > 0 && rect.top < H
                        && rect.right > 0 && rect.left < W) {
                        return true;
                    }
                }
                return false;
            }

            /* ---------- drawing ---------- */

            function tracePile(a, b) {
                const top = new Path2D();
                top.moveTo(PX[a], PT[a]);
                for (let k = a + 1; k < b; k++) {
                    top.quadraticCurveTo(PX[k], PT[k], (PX[k] + PX[k + 1]) / 2, (PT[k] + PT[k + 1]) / 2);
                }
                top.lineTo(PX[b], PT[b]);
                const full = new Path2D(top);
                for (let k = b; k >= a; k--) full.lineTo(PX[k], PB[k]);
                full.closePath();
                ctx.fill(full);
                ctx.stroke(top);
            }

            function drawPile(s) {
                const n = s.n;
                const m = n + 2;
                // letter gaps report a huge depth, so cap how far the outline can drop
                const cap = s.maxH * 1.7 + 2;
                for (let k = 0; k < m; k++) {
                    const edge = k === 0 || k === m - 1;
                    const u = k === 0 ? 0 : edge ? s.w : (k - 0.5) * s.sw;
                    const d = dropAt(s, u);
                    const h = edge ? 0 : s.hgt[k - 1] * coverAt(s, u, d);
                    const dd = s.prof ? Math.min(d, cap) : d;
                    PX[k] = s.x + u;
                    PH[k] = h;
                    PB[k] = s.y + dd + 1.2;
                    PT[k] = s.y + dd - h;
                }

                let start = -1;
                for (let k = 0; k < m; k++) {
                    const has = PH[k] >= 0.35;
                    if (has && start < 0) start = Math.max(0, k - 1);
                    if (start >= 0 && !has) {
                        tracePile(start, k);
                        start = -1;
                    }
                }
                if (start >= 0) tracePile(start, m - 1);
            }

            function draw() {
                const light = document.documentElement.dataset.theme === 'light';
                ctx.setTransform(dpr, 0, 0, dpr, 0, 0);
                ctx.clearRect(0, 0, W, H);
                ctx.globalAlpha = 1;

                ctx.fillStyle = light ? 'rgba(177, 129, 40, 0.34)' : 'rgba(255, 255, 255, 0.78)';
                ctx.beginPath();
                for (let i = 0; i < flakes.length; i++) {
                    const f = flakes[i];
                    ctx.moveTo(f.x + f.r, f.y);
                    ctx.arc(f.x, f.y, f.r, 0, 6.2832);
                }
                ctx.fill();

                ctx.lineJoin = 'round';
                ctx.lineWidth = light ? 1 : 0.8;
                ctx.fillStyle = light ? '#ffffff' : '#f6fafe';
                ctx.strokeStyle = light ? 'rgba(110, 138, 163, 0.85)' : 'rgba(165, 188, 206, 0.55)';

                // Piles on scrolling content are hidden behind the fixed navigation,
                // and fade out while the page is being scrolled fast.
                ctx.save();
                ctx.beginPath();
                ctx.rect(0, 0, W, H);
                clipElements.forEach(element => {
                    const rect = element.getBoundingClientRect();
                    if (rect.width && rect.height) ctx.rect(rect.left, rect.top, rect.width, rect.height);
                });
                ctx.clip('evenodd');
                for (let k = 0; k < active.length; k++) {
                    if (active[k].fixed) continue;
                    const a = active[k].alpha * scrollFade;
                    if (a < 0.02) continue;
                    ctx.globalAlpha = a;
                    drawPile(active[k]);
                }
                ctx.restore();

                // Piles on the fixed navigation never lag, so they stay visible.
                for (let k = 0; k < active.length; k++) {
                    if (!active[k].fixed) continue;
                    ctx.globalAlpha = active[k].alpha;
                    drawPile(active[k]);
                }
                ctx.globalAlpha = 1;

                if (chunks.length) {
                    ctx.fillStyle = '#ffffff';
                    ctx.strokeStyle = light ? 'rgba(110, 138, 163, 0.9)' : 'rgba(165, 188, 206, 0.6)';
                    ctx.lineWidth = 0.7;
                    for (let i = 0; i < chunks.length; i++) {
                        const c = chunks[i];
                        ctx.beginPath();
                        ctx.arc(c.x, c.y, c.r, 0, 6.2832);
                        ctx.fill();
                        ctx.stroke();
                    }
                }

                if (dust.length) {
                    ctx.fillStyle = light ? 'rgba(120, 146, 170, 0.8)' : '#ffffff';
                    for (let i = 0; i < dust.length; i++) {
                        const d = dust[i];
                        ctx.globalAlpha = Math.max(0, d.life / d.total) * 0.85;
                        ctx.beginPath();
                        ctx.arc(d.x, d.y, d.r, 0, 6.2832);
                        ctx.fill();
                    }
                    ctx.globalAlpha = 1;
                }
            }

            function frame(time) {
                rafId = 0;
                if (!running || document.hidden) return;

                const dt = lastTime ? Math.min((time - lastTime) / 1000, 0.05) : 0.016;
                lastTime = time;

                const fadeTarget = time < scrollingUntil ? 0 : 1;
                scrollFade += (fadeTarget - scrollFade) * Math.min(1, dt * (fadeTarget ? 6 : 30));

                modalClock += dt;
                if (modalClock > 0.25) {
                    modalClock = 0;
                    modalBlocked = modalOpen();
                }
                if (modalBlocked) {
                    ctx.setTransform(1, 0, 0, 1, 0, 0);
                    ctx.clearRect(0, 0, canvas.width, canvas.height);
                    rafId = requestAnimationFrame(frame);
                    return;
                }

                computeActive();

                checkClock += dt;
                if (checkClock > 0.5) {
                    checkClock = 0;
                    if (hosts.some(host => textSig(host.el) !== host.sig)) scheduleRebuild();
                }
                stepFlakes(dt, time);
                stepChunks(dt);
                stepDust(dt);
                growClock += dt;
                if (growClock >= 0.5) {
                    growClock = 0;
                    growPiles();
                }
                draw();
                rafId = requestAnimationFrame(frame);
            }

            function start() {
                if (running) return;
                running = true;
                window.addEventListener('scroll', onScroll, { passive: true });
                lastTime = 0;
                resize();
                build();
                if (document.fonts) {
                    document.fonts.ready.then(scheduleRebuild);
                    document.fonts.addEventListener?.('loadingdone', scheduleRebuild);
                }
                window.addEventListener('load', scheduleRebuild);
                if (!rafId && !document.hidden) rafId = requestAnimationFrame(frame);
            }

            function pause() {
                cancelAnimationFrame(rafId);
                rafId = 0;
                lastTime = 0;
            }

            function resume() {
                if (running && !rafId) rafId = requestAnimationFrame(frame);
            }

            function stop() {
                running = false;
                window.removeEventListener('scroll', onScroll);
                pause();
                window.clearTimeout(rebuildTimer);
                rebuildTimer = 0;
                chunks.length = 0;
                dust.length = 0;
                ctx.setTransform(1, 0, 0, 1, 0, 0);
                ctx.clearRect(0, 0, canvas.width, canvas.height);
            }

            function destroy() {
                stop();
                surfaceObserver?.disconnect();
                canvas.remove();
            }

            return { start, pause, resume, stop, destroy, scheduleRebuild, sweepSample };
        }
    }
})();