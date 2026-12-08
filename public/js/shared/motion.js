const formatMotionValue = (targetValue, progress) => {
    const target = String(targetValue ?? '');
    const match = target.match(/[-+]?(?:\d{1,3}(?:,\d{3})+|\d+)(?:\.\d+)?/);
    if (!match) return target;
    if (progress >= 1) return target;

    const rawNumber = match[0];
    const numericValue = Number(rawNumber.replace(/,/g, ''));
    if (!Number.isFinite(numericValue)) return target;

    const decimalPlaces = rawNumber.includes('.') ? rawNumber.split('.')[1].length : 0;
    const hasGrouping = rawNumber.includes(',');
    const prefix = target.slice(0, match.index);
    const suffix = target.slice(match.index + rawNumber.length);
    const amount = numericValue * Math.max(0, Math.min(1, progress));
    const fixedAmount = Math.abs(amount).toFixed(decimalPlaces);
    const [whole, fraction] = fixedAmount.split('.');
    const groupedWhole = hasGrouping
        ? whole.replace(/\B(?=(\d{3})+(?!\d))/g, ',')
        : whole;
    const sign = amount < 0 ? '-' : rawNumber.startsWith('+') ? '+' : '';

    return `${prefix}${sign}${groupedWhole}${fraction === undefined ? '' : `.${fraction}`}${suffix}`;
};

if (typeof module !== 'undefined' && module.exports) {
    module.exports = { formatMotionValue };
}

(() => {
    if (typeof window === 'undefined' || typeof document === 'undefined') return;

    const duration = 1000;
    const countStates = new WeakMap();
    const chartStates = new WeakMap();
    const growStates = new WeakMap();
    const reducedMotion = () => window.matchMedia('(prefers-reduced-motion: reduce)').matches;

    function measureTextWidth(element, text) {
        const canvas = document.createElement('canvas');
        const context = canvas.getContext('2d');
        if (!context) return 0;

        context.font = window.getComputedStyle(element).font;
        return context.measureText(text).width;
    }

    function prepareCountValue(element, finalText) {
        const animated = document.createElement('span');
        animated.className = 'motion-count-value';
        animated.setAttribute('aria-hidden', 'true');
        const accessible = document.createElement('span');
        accessible.className = 'motion-visually-hidden';
        accessible.textContent = finalText;
        element.setAttribute('aria-label', finalText);
        element.replaceChildren(animated, accessible);

        const measuredWidth = measureTextWidth(element, finalText);
        if (measuredWidth > 0) {
            const existingWidth = Number.parseFloat(element.style.minWidth) || 0;
            element.style.minWidth = `${Math.max(existingWidth, measuredWidth)}px`;
        }

        return { animated, accessible };
    }

    function countUp(element, value) {
        if (!(element instanceof Element)) return;

        const finalText = String(value ?? '');
        const currentState = countStates.get(element);
        if (currentState) {
            if (currentState.finalText === finalText) return;

            if (currentState.frame) window.cancelAnimationFrame(currentState.frame);
            currentState.finalText = finalText;
            currentState.complete = true;
            currentState.animated.textContent = finalText;
            currentState.accessible.textContent = finalText;
            element.setAttribute('aria-label', finalText);
            const measuredWidth = measureTextWidth(element, finalText);
            if (measuredWidth > Number.parseFloat(element.style.minWidth || '0')) {
                element.style.minWidth = `${measuredWidth}px`;
            }
            return;
        }

        const match = finalText.match(/[-+]?(?:\d{1,3}(?:,\d{3})+|\d+)(?:\.\d+)?/);
        const numericValue = match ? Number(match[0].replace(/,/g, '')) : null;
        const { animated, accessible } = prepareCountValue(element, finalText);
        const state = { finalText, animated, accessible, frame: 0, complete: false };
        countStates.set(element, state);

        if (!match || !Number.isFinite(numericValue) || numericValue === 0 || reducedMotion()) {
            animated.textContent = finalText;
            state.complete = true;
            return;
        }

        const startedAt = performance.now();
        const tick = (now) => {
            const progress = Math.min(1, (now - startedAt) / duration);
            const eased = 1 - ((1 - progress) ** 3);
            animated.textContent = formatMotionValue(finalText, eased);

            if (progress < 1) {
                state.frame = window.requestAnimationFrame(tick);
            } else {
                animated.textContent = finalText;
                state.complete = true;
                state.frame = 0;
            }
        };

        state.frame = window.requestAnimationFrame(tick);
    }

    function observeOnce(element, onEnter) {
        if (reducedMotion() || !('IntersectionObserver' in window)) {
            onEnter();
            return null;
        }

        const observer = new IntersectionObserver((entries) => {
            if (!entries.some((entry) => entry.isIntersecting)) return;
            observer.disconnect();
            onEnter();
        }, { threshold: 0.1 });
        observer.observe(element);
        return observer;
    }

    function chartGrowIn(element, render) {
        if (!(element instanceof Element) || typeof render !== 'function') return;

        const state = chartStates.get(element);
        if (state?.complete) {
            render(false);
            return;
        }
        if (state) {
            state.render = render;
            return;
        }

        const nextState = { complete: false, render, observer: null };
        chartStates.set(element, nextState);
        nextState.observer = observeOnce(element, () => {
            nextState.complete = true;
            nextState.render(!reducedMotion());
        });
    }

    function growIn(element, type = 'fade') {
        if (!(element instanceof Element)) return;

        const state = growStates.get(element);
        if (state?.complete) return;
        if (state) return;

        const nextState = { complete: false, observer: null };
        growStates.set(element, nextState);
        if (type === 'heatmap') {
            element.setAttribute('data-motion-heatmap', '');
        } else if (type === 'line' && typeof element.getTotalLength === 'function') {
            const lineLength = element.getTotalLength();
            element.style.strokeDasharray = String(lineLength);
            element.style.strokeDashoffset = String(lineLength);
            element.setAttribute('data-motion-line', '');
        }

        nextState.observer = observeOnce(element, () => {
            nextState.complete = true;
            element.classList.add('is-motion-grown');
            if (type === 'line') element.style.strokeDashoffset = '0';
        });
    }

    function growProgress(element, width) {
        if (!(element instanceof Element)) return;

        const state = growStates.get(element);
        if (state?.complete) {
            element.style.width = width;
            return;
        }
        if (state) {
            state.width = width;
            return;
        }

        const nextState = { complete: false, width, observer: null };
        growStates.set(element, nextState);
        element.setAttribute('data-motion-progress', '');
        if (reducedMotion()) {
            nextState.complete = true;
            element.style.width = width;
            return;
        }

        element.style.width = '0%';
        nextState.observer = observeOnce(element.parentElement || element, () => {
            nextState.complete = true;
            element.style.width = nextState.width;
        });
    }

    window.SideHouseMotion = {
        countUp,
        chartGrowIn,
        growIn,
        growProgress,
    };

    document.addEventListener('DOMContentLoaded', () => {
        document.querySelectorAll('[data-count-up]').forEach((element) => {
            countUp(element, element.textContent.trim());
        });
        document.querySelectorAll('[data-motion-line]').forEach((element) => growIn(element, 'line'));
    }, { once: true });
})();
