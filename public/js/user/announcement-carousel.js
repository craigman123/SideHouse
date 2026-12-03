document.addEventListener('DOMContentLoaded', () => {
    const carousel = document.querySelector('[data-announcement-carousel]');
    if (!carousel) return;

    const viewport = carousel.querySelector('[data-announcement-viewport]');
    const track = carousel.querySelector('[data-announcement-track]');
    const slides = Array.from(track?.querySelectorAll('[data-announcement-slide]') || []);
    const dots = Array.from(carousel.querySelectorAll('[data-announcement-dot]'));
    if (!viewport || !track || slides.length < 2 || dots.length !== slides.length) return;

    const reducedMotion = window.matchMedia('(prefers-reduced-motion: reduce)');
    const hoverCapability = window.matchMedia('(hover: hover)');
    const interval = Number(carousel.dataset.announcementAutoplay) || 5000;
    let activeIndex = 0;
    let physicalIndex = 1;
    let pendingNormalize = null;
    let timer = null;
    let wheelTimer = null;
    let wheelDistance = 0;
    let wheelActive = false;
    let wheelHandled = false;
    let dragging = false;
    let hovered = false;
    let focused = false;
    let pointerState = null;

    function width() {
        return viewport.getBoundingClientRect().width;
    }

    function setTrackPosition(index, offset = 0) {
        physicalIndex = index;
        track.style.transform = `translate3d(${(-index * width()) + offset}px, 0, 0)`;
    }

    function updateSlideState() {
        slides.forEach((slide, index) => {
            slide.setAttribute('aria-hidden', index === activeIndex ? 'false' : 'true');
        });
        dots.forEach((dot, index) => {
            if (index === activeIndex) {
                dot.setAttribute('aria-current', 'true');
            } else {
                dot.removeAttribute('aria-current');
            }
        });
    }

    function normalizeClone() {
        if (pendingNormalize === null) return;

        const index = pendingNormalize;
        pendingNormalize = null;
        track.style.transition = 'none';
        setTrackPosition(index);
        track.offsetWidth;
        track.style.transition = '';
    }

    function cloneSlide(slide) {
        const clone = slide.cloneNode(true);
        clone.removeAttribute('data-announcement-slide');
        clone.removeAttribute('aria-label');
        clone.setAttribute('aria-hidden', 'true');
        clone.setAttribute('inert', '');
        return clone;
    }

    track.style.transition = 'none';
    track.insertBefore(cloneSlide(slides[slides.length - 1]), slides[0]);
    track.appendChild(cloneSlide(slides[0]));
    setTrackPosition(physicalIndex);
    track.offsetWidth;
    track.style.transition = '';
    updateSlideState();

    function canAdvanceAutomatically() {
        return !dragging
            && !pointerState
            && !wheelActive
            && !hovered
            && !focused
            && !document.hidden
            && !reducedMotion.matches;
    }

    function scheduleNext() {
        window.clearTimeout(timer);
        timer = null;
        if (!canAdvanceAutomatically()) return;

        timer = window.setTimeout(() => {
            moveBy(1);
            scheduleNext();
        }, interval);
    }

    function goTo(index, direction = 0) {
        const previousIndex = activeIndex;
        activeIndex = (index + slides.length) % slides.length;
        updateSlideState();

        let destination = activeIndex + 1;
        if (direction > 0 && previousIndex === slides.length - 1 && activeIndex === 0) {
            destination = slides.length + 1;
        } else if (direction < 0 && previousIndex === 0 && activeIndex === slides.length - 1) {
            destination = 0;
        }

        track.style.transition = reducedMotion.matches ? 'none' : '';
        pendingNormalize = destination === 0
            ? slides.length
            : destination === slides.length + 1 ? 1 : null;
        setTrackPosition(destination);

        if (reducedMotion.matches) normalizeClone();
    }

    function moveBy(direction, manual = false) {
        goTo(activeIndex + direction, direction);
        if (manual) scheduleNext();
    }

    function selectDot(index) {
        const destination = Number(index);
        if (!Number.isInteger(destination) || destination < 0 || destination >= slides.length) return;

        if (destination !== activeIndex) {
            const forward = (destination - activeIndex + slides.length) % slides.length;
            const backward = (activeIndex - destination + slides.length) % slides.length;
            if (forward === 1) {
                moveBy(1, true);
                return;
            }
            if (backward === 1) {
                moveBy(-1, true);
                return;
            }
            goTo(destination);
        }
        scheduleNext();
    }

    function currentOffset() {
        return track.getBoundingClientRect().left - viewport.getBoundingClientRect().left;
    }

    function swipeThreshold() {
        return Math.max(48, width() * 0.15);
    }

    function clearPointerState(event, cancelled = false) {
        if (!pointerState || (event && event.pointerId !== pointerState.pointerId)) return;

        const state = pointerState;
        pointerState = null;
        if (state.dragging) {
            dragging = false;
            carousel.classList.remove('is-dragging');
            track.style.transition = '';
            if (!cancelled && Math.abs(state.distanceX) >= swipeThreshold() && Math.abs(state.distanceX) > Math.abs(state.distanceY)) {
                moveBy(state.distanceX < 0 ? 1 : -1, true);
            } else {
                goTo(activeIndex);
                scheduleNext();
            }
        } else {
            scheduleNext();
        }

        if (viewport.hasPointerCapture?.(state.pointerId)) {
            viewport.releasePointerCapture(state.pointerId);
        }
    }

    viewport.addEventListener('pointerdown', (event) => {
        if (!event.isPrimary || (event.pointerType === 'mouse' && event.button !== 0)) return;

        pointerState = {
            pointerId: event.pointerId,
            startX: event.clientX,
            startY: event.clientY,
            distanceX: 0,
            distanceY: 0,
            baseOffset: 0,
            dragging: false,
            rejected: false,
        };
        scheduleNext();
    });

    viewport.addEventListener('pointermove', (event) => {
        if (!pointerState || event.pointerId !== pointerState.pointerId || pointerState.rejected) return;

        const state = pointerState;
        state.distanceX = event.clientX - state.startX;
        state.distanceY = event.clientY - state.startY;
        if (!state.dragging) {
            if (Math.max(Math.abs(state.distanceX), Math.abs(state.distanceY)) < 8) return;
            if (Math.abs(state.distanceY) >= Math.abs(state.distanceX)) {
                state.rejected = true;
                return;
            }

            state.dragging = true;
            dragging = true;
            state.baseOffset = currentOffset();
            pendingNormalize = null;
            track.style.transition = 'none';
            carousel.classList.add('is-dragging');
            viewport.setPointerCapture?.(state.pointerId);
        }

        track.style.transform = `translate3d(${state.baseOffset + state.distanceX}px, 0, 0)`;
        event.preventDefault();
    });

    viewport.addEventListener('pointerup', (event) => clearPointerState(event));
    viewport.addEventListener('pointercancel', (event) => clearPointerState(event, true));

    dots.forEach((dot) => {
        dot.addEventListener('click', () => selectDot(dot.dataset.announcementIndex));
    });

    carousel.addEventListener('keydown', (event) => {
        if (event.key === 'ArrowLeft') {
            event.preventDefault();
            moveBy(-1, true);
        } else if (event.key === 'ArrowRight') {
            event.preventDefault();
            moveBy(1, true);
        }
    });

    carousel.addEventListener('wheel', (event) => {
        if (Math.abs(event.deltaX) <= Math.abs(event.deltaY) || Math.abs(event.deltaX) < 1) return;

        wheelActive = true;
        scheduleNext();
        wheelDistance += event.deltaX;
        window.clearTimeout(wheelTimer);
        wheelTimer = window.setTimeout(() => {
            wheelDistance = 0;
            wheelActive = false;
            wheelHandled = false;
            scheduleNext();
        }, 180);

        if (!wheelHandled && Math.abs(wheelDistance) >= swipeThreshold()) {
            wheelHandled = true;
            event.preventDefault();
            moveBy(wheelDistance > 0 ? 1 : -1, true);
        }
    }, { passive: false });

    carousel.addEventListener('mouseenter', () => {
        if (!hoverCapability.matches) return;
        hovered = true;
        scheduleNext();
    });

    carousel.addEventListener('mouseleave', () => {
        if (!hoverCapability.matches) return;
        hovered = false;
        scheduleNext();
    });

    carousel.addEventListener('focusin', () => {
        focused = true;
        scheduleNext();
    });

    carousel.addEventListener('focusout', () => {
        window.setTimeout(() => {
            focused = carousel.contains(document.activeElement);
            scheduleNext();
        }, 0);
    });

    track.addEventListener('transitionend', (event) => {
        if (event.target === track && event.propertyName === 'transform') normalizeClone();
    });

    document.addEventListener('visibilitychange', scheduleNext);
    reducedMotion.addEventListener('change', () => {
        if (reducedMotion.matches) normalizeClone();
        scheduleNext();
    });
    hoverCapability.addEventListener('change', () => {
        hovered = false;
        scheduleNext();
    });

    window.addEventListener('resize', () => {
        if (dragging && pointerState) {
            pointerState.baseOffset = (-physicalIndex * width());
            track.style.transition = 'none';
            track.style.transform = `translate3d(${pointerState.baseOffset + pointerState.distanceX}px, 0, 0)`;
            return;
        }

        pendingNormalize = null;
        track.style.transition = 'none';
        setTrackPosition(activeIndex + 1);
        track.offsetWidth;
        track.style.transition = '';
    });

    scheduleNext();
});
