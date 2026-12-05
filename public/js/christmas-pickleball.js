(function () {
    const scenes = document.querySelectorAll('[data-pickleball]');
    if (!scenes.length) return;

    const motionPreference = window.matchMedia
        ? window.matchMedia('(prefers-reduced-motion: reduce)')
        : { matches: false };

    scenes.forEach(initScene);

    function initScene(root) {
        const ball = root.querySelector('.pb-ball');
        const shadow = root.querySelector('.pb-ball-shadow');
        const arms = {
            left: root.querySelector('.pb-player--left .pb-arm'),
            right: root.querySelector('.pb-player--right .pb-arm'),
        };
        if (!ball || !shadow || !arms.left || !arms.right) return;

        // Where the paddle meets the ball (SVG units) and the snow line.
        const HIT = { left: { x: 106, y: 112 }, right: { x: 234, y: 112 } };
        const GROUND = 155;

        let shooter = 'right';  // flips to 'left' on the first serve
        let startTime = 0;
        let duration = 1700;
        let apex = 36;
        let preSwung = false;
        let rafId = 0;
        let running = false;
        let inView = false;

        placeBall(HIT.left.x, HIT.left.y);

        function other(side) {
            return side === 'left' ? 'right' : 'left';
        }

        function swing(side) {
            const arm = arms[side];
            arm.classList.add('is-swinging');
            window.setTimeout(() => arm.classList.remove('is-swinging'), 170);
        }

        function placeBall(x, y) {
            ball.setAttribute('transform', 'translate(' + x.toFixed(1) + ' ' + y.toFixed(1) + ')');
            const height = Math.max(0, GROUND - y);
            const rx = Math.max(2.2, 5 - height / 40);
            shadow.setAttribute('cx', x.toFixed(1));
            shadow.setAttribute('rx', rx.toFixed(1));
            shadow.style.opacity = String(Math.max(0.25, 1 - height / 120));
        }

        function nextShot(now, withSwing) {
            shooter = other(shooter);
            startTime = now;
            duration = 1500 + Math.random() * 500;   // varied rally speed
            apex = 28 + Math.random() * 22;          // varied lob height
            preSwung = false;
            if (withSwing) swing(shooter);
        }

        function frame(now) {
            rafId = 0;
            if (!running) return;

            if (!startTime) nextShot(now, true);

            let t = (now - startTime) / duration;
            if (t >= 1) {
                nextShot(now, false); // the shooter already swung just before contact
                t = 0;
            }

            const from = HIT[shooter];
            const to = HIT[other(shooter)];
            const x = from.x + (to.x - from.x) * t;
            const y = from.y + (to.y - from.y) * t - 4 * apex * t * (1 - t);
            placeBall(x, y);

            // The receiver swings right as the ball arrives.
            if (!preSwung && t > 0.92) {
                preSwung = true;
                swing(other(shooter));
            }

            rafId = requestAnimationFrame(frame);
        }

        function start() {
            if (running || motionPreference.matches || document.hidden || !inView) return;
            running = true;
            startTime = 0;
            rafId = requestAnimationFrame(frame);
        }

        function stop() {
            running = false;
            cancelAnimationFrame(rafId);
            rafId = 0;
        }

        // Only animate while the footer scene is actually on screen.
        if (typeof IntersectionObserver === 'undefined') {
            inView = true;
        } else {
            new IntersectionObserver(entries => {
                inView = entries.some(entry => entry.isIntersecting);
                inView ? start() : stop();
            }, { threshold: 0.05 }).observe(root);
        }

        document.addEventListener('visibilitychange', () => (document.hidden ? stop() : start()));

        const onMotionChange = () => {
            if (motionPreference.matches) {
                stop();
                placeBall(HIT.left.x, HIT.left.y);
            } else {
                start();
            }
        };
        if (typeof motionPreference.addEventListener === 'function') {
            motionPreference.addEventListener('change', onMotionChange);
        } else if (typeof motionPreference.addListener === 'function') {
            motionPreference.addListener(onMotionChange);
        }

        start();
    }
})();