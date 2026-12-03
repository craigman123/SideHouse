import assert from 'node:assert/strict';
import fs from 'node:fs';
import vm from 'node:vm';

class Element {
    constructor() {
        this.listeners = new Map();
        this.attributes = new Map();
        this.hidden = false;
        this.textContent = '';
        this.disabled = false;
    }

    addEventListener(type, callback) {
        const listeners = this.listeners.get(type) || [];
        listeners.push(callback);
        this.listeners.set(type, listeners);
    }

    dispatch(type) {
        for (const callback of this.listeners.get(type) || []) callback({ target: this });
    }

    setAttribute(name, value) {
        this.attributes.set(name, value);
    }

    getAttribute(name) {
        return this.attributes.get(name);
    }
}

function createHarness(reducedMotion = false) {
    const slides = [new Element(), new Element()];
    const previous = new Element();
    const next = new Element();
    const pause = new Element();
    const counter = new Element();
    const carousel = new Element();
    const documentListeners = new Map();
    const timers = new Map();
    let timerId = 0;
    let ready;
    const mediaListeners = new Map();
    const media = {
        matches: reducedMotion,
        addEventListener(type, callback) {
            mediaListeners.set(type, callback);
        },
        dispatchChange() {
            mediaListeners.get('change')?.();
        },
    };

    carousel.querySelectorAll = () => slides;
    carousel.querySelector = (selector) => ({
        '[data-announcement-previous]': previous,
        '[data-announcement-next]': next,
        '[data-announcement-pause]': pause,
        '[data-announcement-count]': counter,
    })[selector] || null;
    carousel.contains = (element) => [previous, next, pause].includes(element);
    carousel.addEventListener = Element.prototype.addEventListener;
    carousel.dispatch = Element.prototype.dispatch;

    const document = {
        hidden: false,
        activeElement: null,
        querySelector: () => carousel,
        addEventListener(type, callback) {
            if (type === 'DOMContentLoaded') {
                ready = callback;
                return;
            }
            documentListeners.set(type, callback);
        },
    };
    const window = {
        matchMedia: () => media,
        setTimeout(callback, delay) {
            timerId += 1;
            timers.set(timerId, { callback, delay, cleared: false });
            return timerId;
        },
        clearTimeout(id) {
            const timer = timers.get(id);
            if (timer) timer.cleared = true;
        },
    };

    const source = fs.readFileSync('public/js/user/announcement-carousel.js', 'utf8');
    vm.runInNewContext(source, { document, window, Array });
    ready();

    function activeTimers(delay) {
        return Array.from(timers.values()).filter((timer) => !timer.cleared && (delay === undefined || timer.delay === delay));
    }

    function runTimer(delay) {
        const [id, timer] = Array.from(timers.entries()).find(([, value]) => !value.cleared && value.delay === delay) || [];
        assert.ok(timer, `expected active timer with delay ${delay}`);
        timers.delete(id);
        timer.callback();
    }

    return {
        carousel,
        counter,
        document,
        documentListeners,
        media,
        next,
        pause,
        previous,
        slides,
        activeTimers,
        runTimer,
    };
}

{
    const harness = createHarness();
    assert.equal(harness.activeTimers(5000).length, 1);
    harness.runTimer(5000);
    assert.equal(harness.slides[0].hidden, true);
    assert.equal(harness.slides[1].hidden, false);
    assert.equal(harness.counter.textContent, '2 / 2');
    assert.equal(harness.counter.getAttribute('aria-live'), 'off');

    harness.carousel.dispatch('mouseenter');
    assert.equal(harness.activeTimers().length, 0);
    harness.carousel.dispatch('mouseleave');
    assert.equal(harness.activeTimers(5000).length, 1);

    harness.carousel.dispatch('focusin');
    assert.equal(harness.activeTimers().length, 0);
    harness.document.activeElement = null;
    harness.carousel.dispatch('focusout');
    harness.runTimer(0);
    assert.equal(harness.activeTimers(5000).length, 1);

    harness.document.hidden = true;
    harness.documentListeners.get('visibilitychange')();
    assert.equal(harness.activeTimers().length, 0);
    harness.document.hidden = false;
    harness.documentListeners.get('visibilitychange')();
    assert.equal(harness.activeTimers(5000).length, 1);

    harness.next.dispatch('click');
    assert.equal(harness.counter.textContent, '1 / 2');
    assert.equal(harness.counter.getAttribute('aria-live'), 'polite');
    harness.pause.dispatch('click');
    assert.equal(harness.pause.textContent, 'Resume');
    assert.equal(harness.activeTimers().length, 0);
    harness.pause.dispatch('click');
    assert.equal(harness.pause.textContent, 'Pause');
    assert.equal(harness.activeTimers(5000).length, 1);
}

{
    const harness = createHarness(true);
    assert.equal(harness.activeTimers().length, 0);
    assert.equal(harness.pause.disabled, true);
    assert.equal(harness.pause.textContent, 'Paused');
    harness.media.matches = false;
    harness.media.dispatchChange();
    assert.equal(harness.pause.disabled, false);
    assert.equal(harness.activeTimers(5000).length, 1);
}
