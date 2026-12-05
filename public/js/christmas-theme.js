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
        const canvas = layer.querySelector('.christmas-snowfall');
        const context = canvas?.getContext('2d');
        const items = hangers.map(element => ({
            element,
            box: null,
            angle: 0,
            velocity: 0,
        }));
        const snowPanels = Array.from(layoutRoot.querySelectorAll('[data-christmas-snow-panel]')).map(element => ({
            element,
            kind: element.dataset.christmasSnowPanel,
            box: null,
            canvas: null,
            context: null,
            active: false,
            width: 0,
            pixelRatio: 1,
            maxHeight: element.dataset.christmasSnowPanel === 'nav' ? 8 : 12,
            segments: [],
            particles: [],
        }));

        let boxRefreshFrame = 0;
        let pointerFrame = 0;
        let swayFrame = 0;
        let snowFrame = 0;
        let panelEffectFrame = 0;
        let panelGrowthTimer = 0;
        let lastSwayTime = 0;
        let lastPanelEffectTime = 0;
        let previousPoint = null;
        let lastSweepDirection = 1;
        let pendingSamples = [];
        let motionListenersInstalled = false;
        let mutationObserver = null;
        let width = 0;
        let height = 0;
        let flakes = [];

        renderGarland();
        syncPanelSnow();
        refreshBoxes();
        resizeSnow();
        window.addEventListener('resize', onResize, { passive: true });

        const resizeObserver = typeof ResizeObserver === 'undefined'
            ? null
            : new ResizeObserver(scheduleBoxRefresh);
        resizeObserver?.observe(layoutRoot);
        resizeObserver?.observe(layer);
        hangers.forEach(hanger => resizeObserver?.observe(hanger));
        snowPanels.forEach(panel => resizeObserver?.observe(panel.element));

        if (typeof motionPreference.addEventListener === 'function') {
            motionPreference.addEventListener('change', onMotionChange);
        } else if (typeof motionPreference.addListener === 'function') {
            motionPreference.addListener(onMotionChange);
        }

        if (!motionPreference.matches) enableMotion();

        function enableMotion() {
            if (motionListenersInstalled) return;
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
            startSnow();
            startPanelGrowth();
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
            refreshPanelBoxes();
        }

        function refreshPanelBoxes() {
            snowPanels.forEach(panel => {
                const rect = panel.element.getBoundingClientRect();
                panel.box = rect.width && rect.height
                    ? { left: rect.left, right: rect.right, top: rect.top, width: rect.width }
                    : null;
            });
        }

        function scheduleBoxRefresh() {
            if (boxRefreshFrame || document.hidden) return;
            boxRefreshFrame = requestAnimationFrame(() => {
                boxRefreshFrame = 0;
                renderGarland();
                syncPanelSnow();
                refreshBoxes();
                resizeSnow();
            });
        }

        function onResize() {
            scheduleBoxRefresh();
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
            const dx = previousPoint ? x - previousPoint.x : 0;
            const dy = previousPoint ? y - previousPoint.y : 0;
            previousPoint = { x, y };
            pendingSamples.push({ x, y, dx, dy, tap });
            if (pendingSamples.length > 64) pendingSamples.shift();
            if (!pointerFrame) pointerFrame = requestAnimationFrame(processPointerSamples);
        }

        function processPointerSamples() {
            pointerFrame = 0;
            const samples = pendingSamples;
            pendingSamples = [];
            refreshPanelBoxes();

            samples.forEach(sample => {
                sweepSnowAlongPath(sample);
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
                        : Math.max(-1.25, Math.min(1.25, sample.dx * 0.009));
                    item.velocity = Math.max(-1.8, Math.min(1.8, item.velocity + impulse));
                    requestSway();
                });
            });
        }

        function syncPanelSnow() {
            const mobile = window.matchMedia && window.matchMedia('(max-width: 600px)').matches;

            snowPanels.forEach(panel => {
                const active = !motionPreference.matches
                    && (!mobile || ['nav', 'booking', 'auth'].includes(panel.kind));

                if (!active) {
                    panel.active = false;
                    panel.particles = [];
                    if (panel.canvas) panel.canvas.remove();
                    panel.canvas = null;
                    panel.context = null;
                    return;
                }

                panel.active = true;
                if (!panel.canvas) {
                    panel.canvas = document.createElement('canvas');
                    panel.canvas.className = 'christmas-panel-snow';
                    panel.canvas.setAttribute('aria-hidden', 'true');
                    panel.element.appendChild(panel.canvas);
                    panel.context = panel.canvas.getContext('2d');
                    if (!panel.context) {
                        panel.canvas.remove();
                        panel.canvas = null;
                        throw new Error('Unable to create the Christmas panel snow canvas.');
                    }
                }
                resizePanelSnow(panel);
            });

            if (!document.hidden && !motionPreference.matches) startPanelGrowth();
        }

        function resizePanelSnow(panel) {
            if (!panel.canvas || !panel.context) return;

            const width = Math.max(1, panel.element.clientWidth);
            const pixelRatio = Math.min(window.devicePixelRatio || 1, 1.5);
            const segmentCount = Math.max(1, Math.min(120, Math.ceil(width / 12)));
            if (
                panel.width === width
                && panel.pixelRatio === pixelRatio
                && panel.segments.length === segmentCount
            ) {
                return;
            }

            const previousSegments = panel.segments;
            panel.segments = Array.from({ length: segmentCount }, (_, index) => {
                if (!previousSegments.length) return 1.6 + Math.random() * 1.6;

                const position = (index + 0.5) * previousSegments.length / segmentCount - 0.5;
                const lower = Math.max(0, Math.floor(position));
                const upper = Math.min(previousSegments.length - 1, lower + 1);
                const fraction = Math.max(0, position - lower);
                return Math.min(
                    panel.maxHeight,
                    previousSegments[lower] * (1 - fraction) + previousSegments[upper] * fraction,
                );
            });

            panel.width = width;
            panel.pixelRatio = pixelRatio;
            panel.particles = [];
            panel.canvas.width = Math.ceil(width * pixelRatio);
            panel.canvas.height = Math.ceil((panel.maxHeight + 9) * pixelRatio);
            panel.canvas.style.width = `${width}px`;
            panel.canvas.style.height = `${panel.maxHeight + 9}px`;
            panel.context.setTransform(pixelRatio, 0, 0, pixelRatio, 0, 0);
            drawPanelSnow(panel);
        }

        function startPanelGrowth() {
            if (
                panelGrowthTimer
                || document.hidden
                || motionPreference.matches
                || !snowPanels.some(panel => panel.active && panel.segments.some(height => height < panel.maxHeight))
            ) {
                return;
            }

            panelGrowthTimer = window.setInterval(growPanelSnow, 400);
        }

        function stopPanelGrowth() {
            if (!panelGrowthTimer) return;
            window.clearInterval(panelGrowthTimer);
            panelGrowthTimer = 0;
        }

        function growPanelSnow() {
            if (document.hidden || motionPreference.matches) {
                stopPanelGrowth();
                return;
            }

            snowPanels.forEach(panel => {
                if (!panel.active) return;

                panel.segments = panel.segments.map(height => Math.min(
                    panel.maxHeight,
                    height + 0.18 + Math.random() * 0.18,
                ));
                drawPanelSnow(panel);
            });

            if (!snowPanels.some(panel => panel.active && panel.segments.some(height => height < panel.maxHeight))) {
                stopPanelGrowth();
            }
        }

        function sweepSnowAlongPath(sample) {
            if (sample.tap && sample.dx === 0 && sample.dy === 0) return;
            if (sample.dx) lastSweepDirection = sample.dx < 0 ? -1 : 1;

            const steps = Math.max(1, Math.ceil(Math.max(Math.abs(sample.dx), Math.abs(sample.dy)) / 6));
            for (let step = 1; step <= steps; step++) {
                const progress = step / steps;
                const x = sample.x - sample.dx * (1 - progress);
                const y = sample.y - sample.dy * (1 - progress);
                snowPanels.forEach(panel => sweepSnowAt(panel, x, y, lastSweepDirection));
            }
        }

        function sweepSnowAt(panel, x, y, direction) {
            const box = panel.box;
            if (!panel.active || !box || x < box.left || x > box.right || !panel.segments.length) return;

            const segmentWidth = box.width / panel.segments.length;
            const index = Math.min(
                panel.segments.length - 1,
                Math.floor((x - box.left) / segmentWidth),
            );
            const originalHeight = panel.segments[index];
            const surfaceY = box.top - originalHeight;
            if (originalHeight < 0.25 || y < surfaceY - 2 || y > box.top + 2) return;

            const swept = Math.min(originalHeight, 2.4);
            panel.segments[index] -= swept;
            const neighbor = index + direction;
            let overflow = swept;
            if (neighbor >= 0 && neighbor < panel.segments.length) {
                const added = Math.min(overflow, panel.maxHeight - panel.segments[neighbor]);
                panel.segments[neighbor] += added;
                overflow -= added;
            }

            addSweepParticles(panel, (x - box.left), panel.maxHeight + 1 - originalHeight, direction, overflow);
            drawPanelSnow(panel);
            requestPanelEffectFrame();
            startPanelGrowth();
        }

        function addSweepParticles(panel, x, y, direction, overflow) {
            const addParticle = (kind, vx, vy, radius, life) => {
                if (panel.particles.length >= 14) return;
                panel.particles.push({ kind, x, y, vx, vy, radius, life, totalLife: life });
            };

            addParticle('puff', direction * (-5 + Math.random() * 10), -10 - Math.random() * 12, 1.4 + Math.random(), 0.28 + Math.random() * 0.12);
            addParticle('puff', direction * (-5 + Math.random() * 10), -8 - Math.random() * 12, 1.2 + Math.random(), 0.26 + Math.random() * 0.12);

            const flakes = Math.min(3, Math.ceil(overflow / 0.8));
            for (let index = 0; index < flakes; index++) {
                addParticle('flake', direction * (8 + Math.random() * 14), 16 + Math.random() * 14, 0.8 + Math.random() * 0.8, 0.32 + Math.random() * 0.18);
            }
        }

        function drawPanelSnow(panel) {
            if (!panel.active || !panel.context || !panel.width) return;

            const context = panel.context;
            const width = panel.width;
            const baseY = panel.maxHeight + 1;
            const segmentWidth = width / panel.segments.length;
            context.clearRect(0, 0, width, panel.maxHeight + 9);

            const snow = context.createLinearGradient(0, 0, 0, baseY);
            snow.addColorStop(0, 'rgba(255, 255, 255, 0.98)');
            snow.addColorStop(0.7, 'rgba(247, 250, 252, 0.96)');
            snow.addColorStop(1, 'rgba(211, 224, 233, 0.94)');

            const topAt = index => baseY - Math.min(panel.maxHeight, panel.segments[index]);
            context.beginPath();
            context.moveTo(0, baseY);
            context.lineTo(0, topAt(0));
            for (let index = 0; index < panel.segments.length; index++) {
                const endX = Math.min(width, (index + 1) * segmentWidth);
                const currentY = topAt(index);
                const nextY = topAt(Math.min(index + 1, panel.segments.length - 1));
                context.quadraticCurveTo((index * segmentWidth + endX) / 2, currentY, endX, nextY);
            }
            context.lineTo(width, baseY);
            context.closePath();
            context.fillStyle = snow;
            context.fill();
            context.strokeStyle = 'rgba(164, 183, 195, 0.48)';
            context.lineWidth = 0.7;
            context.stroke();

            panel.particles.forEach(particle => {
                context.globalAlpha = Math.max(0, particle.life / particle.totalLife);
                context.beginPath();
                context.arc(particle.x, particle.y, particle.radius, 0, Math.PI * 2);
                context.fillStyle = particle.kind === 'puff'
                    ? 'rgba(255, 255, 255, 0.9)'
                    : 'rgba(226, 236, 243, 0.95)';
                context.fill();
            });
            context.globalAlpha = 1;
        }

        function requestPanelEffectFrame() {
            if (panelEffectFrame || document.hidden || motionPreference.matches) return;
            lastPanelEffectTime = 0;
            panelEffectFrame = requestAnimationFrame(animatePanelEffects);
        }

        function animatePanelEffects(time) {
            panelEffectFrame = 0;
            if (document.hidden || motionPreference.matches) return;

            const delta = lastPanelEffectTime
                ? Math.min((time - lastPanelEffectTime) / 1000, 0.04)
                : 0;
            lastPanelEffectTime = time;
            let falling = false;

            snowPanels.forEach(panel => {
                if (!panel.active || !panel.particles.length) return;

                panel.particles = panel.particles.filter(particle => {
                    particle.life -= delta;
                    particle.x += particle.vx * delta;
                    particle.y += particle.vy * delta;
                    if (particle.kind === 'flake') particle.vy += 38 * delta;
                    return particle.life > 0 && particle.x >= 0 && particle.x <= panel.width;
                });
                drawPanelSnow(panel);
                if (panel.particles.length) falling = true;
            });

            if (falling) {
                panelEffectFrame = requestAnimationFrame(animatePanelEffects);
            } else {
                lastPanelEffectTime = 0;
            }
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

        function resizeSnow() {
            if (!canvas || !context) return;
            const bounds = layoutRoot.getBoundingClientRect();
            width = Math.max(1, layoutRoot.clientWidth);
            height = Math.max(1, layoutRoot.scrollHeight, bounds.height);
            const pixelRatio = Math.min(window.devicePixelRatio || 1, 1.5);
            canvas.width = Math.ceil(width * pixelRatio);
            canvas.height = Math.ceil(height * pixelRatio);
            canvas.style.width = `${width}px`;
            canvas.style.height = `${height}px`;
            context.setTransform(pixelRatio, 0, 0, pixelRatio, 0, 0);

            const mobile = window.matchMedia && window.matchMedia('(max-width: 600px)').matches;
            const maximum = mobile ? 40 : 128;
            const minimum = mobile ? 24 : 48;
            const count = Math.max(minimum, Math.min(maximum, Math.ceil(width * height / 21000)));
            flakes = Array.from({ length: count }, () => makeFlake(true));
        }

        function makeFlake(randomY) {
            return {
                x: Math.random() * width,
                y: randomY ? Math.random() * height : -4,
                radius: 0.8 + Math.random() * 1.8,
                speed: 20 + Math.random() * 44,
                drift: -9 + Math.random() * 18,
            };
        }

        function startSnow() {
            if (!context || snowFrame || document.hidden || motionPreference.matches) return;
            let previousTime = 0;
            const draw = time => {
                snowFrame = 0;
                if (document.hidden || motionPreference.matches) return;

                const delta = previousTime ? Math.min((time - previousTime) / 1000, 0.05) : 0;
                previousTime = time;
                context.clearRect(0, 0, width, height);
                context.fillStyle = document.documentElement.dataset.theme === 'light'
                    ? 'rgba(177, 129, 40, 0.34)'
                    : 'rgba(255, 255, 255, 0.74)';

                flakes.forEach((flake, index) => {
                    flake.y += flake.speed * delta;
                    flake.x += flake.drift * delta;
                    if (flake.y > height + 4) flakes[index] = makeFlake(false);
                    if (flake.x < -4) flake.x = width + 4;
                    if (flake.x > width + 4) flake.x = -4;
                    context.beginPath();
                    context.arc(flake.x, flake.y, flake.radius, 0, Math.PI * 2);
                    context.fill();
                });

                snowFrame = requestAnimationFrame(draw);
            };
            snowFrame = requestAnimationFrame(draw);
        }

        function onVisibilityChange() {
            if (document.hidden) {
                cancelAnimationFrame(snowFrame);
                cancelAnimationFrame(swayFrame);
                cancelAnimationFrame(pointerFrame);
                cancelAnimationFrame(panelEffectFrame);
                cancelAnimationFrame(boxRefreshFrame);
                stopPanelGrowth();
                snowFrame = 0;
                swayFrame = 0;
                pointerFrame = 0;
                panelEffectFrame = 0;
                lastPanelEffectTime = 0;
                boxRefreshFrame = 0;
                previousPoint = null;
                pendingSamples = [];
                return;
            }

            scheduleBoxRefresh();
            startSnow();
            startPanelGrowth();
            if (snowPanels.some(panel => panel.active && panel.particles.length)) requestPanelEffectFrame();
            if (items.some(item => item.angle !== 0 || item.velocity !== 0)) requestSway();
        }

        function onMotionChange() {
            if (motionPreference.matches) {
                cancelAnimationFrame(snowFrame);
                cancelAnimationFrame(swayFrame);
                cancelAnimationFrame(pointerFrame);
                cancelAnimationFrame(panelEffectFrame);
                stopPanelGrowth();
                snowFrame = 0;
                swayFrame = 0;
                pointerFrame = 0;
                panelEffectFrame = 0;
                lastPanelEffectTime = 0;
                previousPoint = null;
                pendingSamples = [];
                items.forEach(item => {
                    item.angle = 0;
                    item.velocity = 0;
                    item.element.style.transform = 'rotate(0deg)';
                });
                syncPanelSnow();
                context?.clearRect(0, 0, width, height);
                return;
            }

            syncPanelSnow();
            refreshBoxes();
            enableMotion();
            startSnow();
            startPanelGrowth();
            if (snowPanels.some(panel => panel.active && panel.particles.length)) requestPanelEffectFrame();
        }
    }
})();
