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

        let boxRefreshFrame = 0;
        let pointerFrame = 0;
        let swayFrame = 0;
        let snowFrame = 0;
        let lastSwayTime = 0;
        let previousPoint = null;
        let pendingSamples = [];
        let motionListenersInstalled = false;
        let mutationObserver = null;
        let width = 0;
        let height = 0;
        let flakes = [];

        renderGarland();
        refreshBoxes();
        resizeSnow();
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
            previousPoint = { x, y };
            pendingSamples.push({ x, y, dx, tap });
            if (pendingSamples.length > 64) pendingSamples.shift();
            if (!pointerFrame) pointerFrame = requestAnimationFrame(processPointerSamples);
        }

        function processPointerSamples() {
            pointerFrame = 0;
            const samples = pendingSamples;
            pendingSamples = [];

            samples.forEach(sample => {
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
            const maximum = mobile ? 22 : 64;
            const minimum = mobile ? 12 : 24;
            const count = Math.max(minimum, Math.min(maximum, Math.ceil(width * height / 42000)));
            flakes = Array.from({ length: count }, () => makeFlake(true));
        }

        function makeFlake(randomY) {
            return {
                x: Math.random() * width,
                y: randomY ? Math.random() * height : -4,
                radius: 0.8 + Math.random() * 1.5,
                speed: 18 + Math.random() * 34,
                drift: -7 + Math.random() * 14,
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
                cancelAnimationFrame(boxRefreshFrame);
                snowFrame = 0;
                swayFrame = 0;
                pointerFrame = 0;
                boxRefreshFrame = 0;
                pendingSamples = [];
                return;
            }

            scheduleBoxRefresh();
            startSnow();
            if (items.some(item => item.angle !== 0 || item.velocity !== 0)) requestSway();
        }

        function onMotionChange() {
            if (motionPreference.matches) {
                cancelAnimationFrame(snowFrame);
                cancelAnimationFrame(swayFrame);
                cancelAnimationFrame(pointerFrame);
                snowFrame = 0;
                swayFrame = 0;
                pointerFrame = 0;
                pendingSamples = [];
                items.forEach(item => {
                    item.angle = 0;
                    item.velocity = 0;
                    item.element.style.transform = 'rotate(0deg)';
                });
                context?.clearRect(0, 0, width, height);
                return;
            }

            refreshBoxes();
            enableMotion();
            startSnow();
        }
    }
})();
