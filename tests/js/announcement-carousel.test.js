import assert from 'node:assert/strict';
import fs from 'node:fs';
import vm from 'node:vm';

class Element {
    constructor(dataset = {}) {
        this.listeners = new Map();
        this.attributes = new Map();
        this.dataset = dataset;
        this.style = { transform: '', transition: '' };
        this.classNames = new Set();
        this.classList = {
            add: (name) => this.classNames.add(name),
            remove: (name) => this.classNames.delete(name),
            contains: (name) => this.classNames.has(name),
        };
        this.hidden = false;
        this.textContent = '';
        this.children = [];
    }

    addEventListener(type, callback) {
        const listeners = this.listeners.get(type) || [];
        listeners.push(callback);
        this.listeners.set(type, listeners);
    }

    dispatch(type, values = {}) {
        const event = {
            target: this,
            preventDefault() {
                this.defaultPrevented = true;
            },
            ...values,
        };
        for (const callback of this.listeners.get(type) || []) callback(event);
        return event;
    }

    setAttribute(name, value) {
        this.attributes.set(name, value);
    }

    removeAttribute(name) {
        this.attributes.delete(name);
    }

    getAttribute(name) {
        return this.attributes.get(name);
    }

    cloneNode() {
        const clone = new Element({ ...this.dataset });
        clone.attributes = new Map(this.attributes);
        clone.hidden = this.hidden;
        return clone;
    }

    getBoundingClientRect() {
        const translate = this.style.transform.match(/translate3d\((-?[\d.]+)px/);
        return {
            left: translate ? Number(translate[1]) : 0,
            width: 320,
        };
    }
}

function createHarness({ reducedMotion = false, slideCount = 3, hover = true } = {}) {
    const slides = Array.from({ length: slideCount }, () => new Element());
    const dots = slides.map((_, index) => new Element({ announcementIndex: String(index) }));
    const viewport = new Element();
    const track = new Element();
    const carousel = new Element({ announcementAutoplay: '5000' });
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
    const hoverMedia = {
        matches: hover,
        addEventListener() {},
    };

    viewport.getBoundingClientRect = () => ({ left: 0, width: 320 });
    viewport.setPointerCapture = () => {};
    viewport.hasPointerCapture = () => false;
    viewport.releasePointerCapture = () => {};
    track.querySelectorAll = () => slides;
    track.insertBefore = (element) => {
        track.children.unshift(element);
    };
    track.appendChild = (element) => {
        track.children.push(element);
    };
    track.getBoundingClientRect = Element.prototype.getBoundingClientRect;
    Object.defineProperty(track, 'offsetWidth', { get: () => 320 * (slideCount + 2) });

    carousel.querySelector = (selector) => ({
        '[data-announcement-viewport]': viewport,
        '[data-announcement-track]': track,
    })[selector] || null;
    carousel.querySelectorAll = (selector) => selector === '[data-announcement-dot]' ? dots : [];
    carousel.contains = (element) => [carousel, viewport, track, ...dots].includes(element);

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
        matchMedia: (query) => query.includes('prefers-reduced-motion') ? media : hoverMedia,
        addEventListener() {},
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

    function activeDotIndex() {
        return dots.findIndex((dot) => dot.getAttribute('aria-current') === 'true');
    }

    function swipe(startX, endX, startY = 100, endY = startY, pointerType = 'touch') {
        const pointer = { pointerId: 1, pointerType, isPrimary: true, button: 0 };
        viewport.dispatch('pointerdown', { ...pointer, clientX: startX, clientY: startY });
        const moveEvent = viewport.dispatch('pointermove', { ...pointer, clientX: endX, clientY: endY });
        viewport.dispatch('pointerup', { ...pointer, clientX: endX, clientY: endY });
        return moveEvent;
    }

    return {
        carousel,
        document,
        documentListeners,
        dots,
        media,
        hoverMedia,
        slides,
        track,
        viewport,
        activeDotIndex,
        activeTimers,
        runTimer,
        swipe,
    };
}

const source = fs.readFileSync('public/js/user/announcement-carousel.js', 'utf8');
const stylesheet = fs.readFileSync('public/css/user/user-dashboard.css', 'utf8');
assert.match(source, /matchMedia\('\(prefers-reduced-motion: reduce\)'\)/);
assert.doesNotMatch(source, /aria-live/);
assert.match(stylesheet, /touch-action:\s*pan-y/);
assert.match(stylesheet, /transition:\s*transform 450ms/);
assert.match(stylesheet, /@media \(prefers-reduced-motion: reduce\)/);

{
    const harness = createHarness();
    assert.equal(harness.activeTimers(5000).length, 1);
    harness.runTimer(5000);
    assert.equal(harness.slides[0].getAttribute('aria-hidden'), 'true');
    assert.equal(harness.slides[1].getAttribute('aria-hidden'), 'false');
    assert.equal(harness.activeDotIndex(), 1);

    harness.runTimer(5000);
    assert.equal(harness.activeDotIndex(), 2);
    harness.runTimer(5000);
    assert.equal(harness.activeDotIndex(), 0);
    assert.equal(harness.track.style.transform, 'translate3d(-1280px, 0, 0)');
    harness.track.dispatch('transitionend', { propertyName: 'transform' });
    assert.equal(harness.track.style.transform, 'translate3d(-320px, 0, 0)');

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

    harness.dots[2].dispatch('click');
    assert.equal(harness.activeDotIndex(), 2);
    assert.equal(harness.track.style.transform, 'translate3d(0px, 0, 0)');
    harness.track.dispatch('transitionend', { propertyName: 'transform' });
    assert.equal(harness.track.style.transform, 'translate3d(-960px, 0, 0)');
    assert.equal(harness.activeTimers(5000).length, 1);

    const keyEvent = harness.carousel.dispatch('keydown', { key: 'ArrowRight' });
    assert.equal(keyEvent.defaultPrevented, true);
    assert.equal(harness.activeDotIndex(), 0);
}

{
    const harness = createHarness();
    const pointer = { pointerId: 1, pointerType: 'touch', isPrimary: true, button: 0 };
    harness.viewport.dispatch('pointerdown', { ...pointer, clientX: 200, clientY: 100 });
    assert.equal(harness.activeTimers().length, 0);
    harness.viewport.dispatch('pointermove', { ...pointer, clientX: 160, clientY: 100 });
    assert.equal(harness.activeTimers().length, 0);
    harness.viewport.dispatch('pointerup', { ...pointer, clientX: 160, clientY: 100 });
    assert.equal(harness.activeDotIndex(), 0);
    assert.equal(harness.track.style.transform, 'translate3d(-320px, 0, 0)');

    harness.swipe(200, 120, 100, 100, 'mouse');
    assert.equal(harness.activeDotIndex(), 1);

    harness.swipe(200, 120);
    assert.equal(harness.activeDotIndex(), 2);

    harness.swipe(200, 120);
    assert.equal(harness.activeDotIndex(), 0);
    assert.equal(harness.track.style.transform, 'translate3d(-1280px, 0, 0)');
    harness.track.dispatch('transitionend', { propertyName: 'transform' });
    assert.equal(harness.track.style.transform, 'translate3d(-320px, 0, 0)');

    harness.swipe(120, 200);
    assert.equal(harness.activeDotIndex(), 2);
    harness.track.dispatch('transitionend', { propertyName: 'transform' });
    assert.equal(harness.track.style.transform, 'translate3d(-960px, 0, 0)');
}

{
    const harness = createHarness();
    const verticalSwipe = harness.swipe(200, 198, 100, 145);
    assert.equal(harness.activeDotIndex(), 0);
    assert.equal(verticalSwipe.defaultPrevented, undefined);

    const wheel = { deltaX: 20, deltaY: 0 };
    harness.carousel.dispatch('wheel', wheel);
    harness.carousel.dispatch('wheel', wheel);
    const lastWheel = harness.carousel.dispatch('wheel', wheel);
    assert.equal(lastWheel.defaultPrevented, true);
    assert.equal(harness.activeDotIndex(), 1);
    assert.equal(harness.activeTimers(5000).length, 0);
    harness.runTimer(180);
    assert.equal(harness.activeTimers(5000).length, 1);
}

{
    const harness = createHarness({ reducedMotion: true });
    assert.equal(harness.activeTimers().length, 0);
    harness.carousel.dispatch('keydown', { key: 'ArrowRight' });
    assert.equal(harness.activeDotIndex(), 1);
    assert.equal(harness.track.style.transition, 'none');

    harness.media.matches = false;
    harness.media.dispatchChange();
    assert.equal(harness.activeTimers(5000).length, 1);
}

{
    const harness = createHarness({ hover: false });
    harness.carousel.dispatch('mouseenter');
    assert.equal(harness.activeTimers(5000).length, 1);
}

{
    const harness = createHarness({ slideCount: 1 });
    assert.equal(harness.track.children.length, 0);
    assert.equal(harness.activeTimers().length, 0);
}
