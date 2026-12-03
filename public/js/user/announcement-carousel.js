document.addEventListener('DOMContentLoaded', () => {
    const carousel = document.querySelector('[data-announcement-carousel]');
    if (!carousel) return;

    const slides = Array.from(carousel.querySelectorAll('[data-announcement-slide]'));
    if (slides.length < 2) return;

    const previousButton = carousel.querySelector('[data-announcement-previous]');
    const nextButton = carousel.querySelector('[data-announcement-next]');
    const pauseButton = carousel.querySelector('[data-announcement-pause]');
    const counter = carousel.querySelector('[data-announcement-count]');
    const reducedMotion = window.matchMedia('(prefers-reduced-motion: reduce)');
    let activeIndex = 0;
    let timer = null;
    let manuallyPaused = false;
    let hovered = false;
    let focused = false;

    function updatePauseButton() {
        if (reducedMotion.matches) {
            pauseButton.disabled = true;
            pauseButton.textContent = 'Paused';
            pauseButton.setAttribute('aria-pressed', 'true');
            pauseButton.setAttribute('aria-label', 'Automatic rotation is off because reduced motion is enabled');
            return;
        }

        pauseButton.disabled = false;
        pauseButton.textContent = manuallyPaused ? 'Resume' : 'Pause';
        pauseButton.setAttribute('aria-pressed', manuallyPaused ? 'true' : 'false');
        pauseButton.setAttribute('aria-label', manuallyPaused ? 'Resume automatic rotation' : 'Pause automatic rotation');
    }

    function showSlide(index, announce = false) {
        activeIndex = (index + slides.length) % slides.length;
        slides.forEach((slide, slideIndex) => {
            const isActive = slideIndex === activeIndex;
            slide.hidden = !isActive;
            slide.setAttribute('aria-hidden', isActive ? 'false' : 'true');
        });
        counter.setAttribute('aria-live', announce ? 'polite' : 'off');
        counter.textContent = `${activeIndex + 1} / ${slides.length}`;
    }

    function canAdvanceAutomatically() {
        return !manuallyPaused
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
            showSlide(activeIndex + 1);
            scheduleNext();
        }, 5000);
    }

    previousButton.addEventListener('click', () => {
        showSlide(activeIndex - 1, true);
        scheduleNext();
    });

    nextButton.addEventListener('click', () => {
        showSlide(activeIndex + 1, true);
        scheduleNext();
    });

    pauseButton.addEventListener('click', () => {
        manuallyPaused = !manuallyPaused;
        updatePauseButton();
        scheduleNext();
    });

    carousel.addEventListener('mouseenter', () => {
        hovered = true;
        scheduleNext();
    });

    carousel.addEventListener('mouseleave', () => {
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

    document.addEventListener('visibilitychange', scheduleNext);
    reducedMotion.addEventListener('change', () => {
        updatePauseButton();
        scheduleNext();
    });

    showSlide(0);
    updatePauseButton();
    scheduleNext();
});
