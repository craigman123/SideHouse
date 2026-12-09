const test = require('node:test');
const assert = require('node:assert/strict');
const fs = require('node:fs');
const path = require('node:path');
const { JSDOM } = require('jsdom');

const cssPath = path.resolve(__dirname, '../../public/css/shared/dashboard-shell.css');
const jsPath = path.resolve(__dirname, '../../public/js/shared/dashboard-shell.js');
const cssSource = fs.readFileSync(cssPath, 'utf8');
const jsSource = fs.readFileSync(jsPath, 'utf8');

function extractCssVarBreakpoint(css) {
    const varMatch = css.match(/--dashboard-mobile-breakpoint:\s*(\d+)px\s*;/);
    return varMatch ? Number(varMatch[1]) : null;
}

function createShellDom(initialWidth) {
    let viewportWidth = initialWidth;
    const breakpoint = extractCssVarBreakpoint(cssSource);
    assert.ok(breakpoint, 'Expected --dashboard-mobile-breakpoint in dashboard-shell.css');

    const dom = new JSDOM(`
        <!doctype html>
        <html class="admin-layout-shell" data-shell-area="admin">
        <head><style>${cssSource}</style></head>
        <body>
            <aside class="sidebar" id="adminSidebar">
                <nav class="sidebar-nav"><a href="/admin">Overview</a></nav>
                <button type="button" id="adminSidebarCollapseToggle" class="admin-sidebar-collapse-toggle" aria-label="Collapse sidebar" aria-expanded="true" aria-controls="adminSidebar">
                    <svg data-admin-sidebar-icon="collapse"></svg>
                    <svg data-admin-sidebar-icon="expand" hidden></svg>
                </button>
            </aside>
            <button type="button" id="adminSidebarBackdrop" class="admin-sidebar-backdrop" hidden></button>
            <div class="main">
                <button type="button" class="admin-mobile-menu-toggle" data-admin-mobile-menu-toggle aria-label="Open navigation" aria-expanded="false" aria-controls="adminSidebar">
                    <svg data-admin-menu-icon="open"></svg>
                    <svg data-admin-menu-icon="close" hidden></svg>
                </button>
                <div id="outsideArea">Main Content</div>
            </div>
        </body>
        </html>
    `, {
        url: 'http://localhost/admin',
        runScripts: 'outside-only',
    });

    const { window } = dom;

    window.matchMedia = (query) => {
        let matches = false;
        const maxMatch = query.match(/\(max-width:\s*(\d+(?:\.\d+)?)px\)/);
        const minMatch = query.match(/\(min-width:\s*(\d+(?:\.\d+)?)px\)/);
        if (maxMatch) matches = viewportWidth <= Number(maxMatch[1]);
        else if (minMatch) matches = viewportWidth >= Number(minMatch[1]);
        return {
            media: query,
            matches,
            addEventListener() {},
            removeEventListener() {},
        };
    };

    window.eval(jsSource);
    window.document.dispatchEvent(new window.Event('DOMContentLoaded'));

    return {
        dom,
        window,
        setWidth(nextWidth) {
            viewportWidth = nextWidth;
            window.dispatchEvent(new window.Event('resize'));
        },
    };
}

test('CSS and JS share the exact single mobile drawer breakpoint with no 801px copy', () => {
    const varBp = extractCssVarBreakpoint(cssSource);
    const mediaMatches = [...cssSource.matchAll(/@media\s*\(max-width:\s*(\d+)px\)[\s\S]*?is-admin-mobile-drawer-open/g)];

    assert.equal(varBp, 950);
    assert.ok(mediaMatches.some((m) => Number(m[1]) === varBp));
    assert.ok(jsSource.includes('--dashboard-mobile-breakpoint'));
    assert.ok(!jsSource.includes('801px'));
    assert.ok(!jsSource.includes('950'));
});

for (const width of [799, 800, 900, 950]) {
    test(`mobile toggle, backdrop, outside click, and Escape work at ${width}px`, () => {
        const { dom, window } = createShellDom(width);
        const root = window.document.documentElement;
        const toggle = window.document.querySelector('[data-admin-mobile-menu-toggle]');
        const backdrop = window.document.getElementById('adminSidebarBackdrop');
        const outsideArea = window.document.getElementById('outsideArea');

        toggle.click();
        assert.equal(root.classList.contains('is-admin-mobile-drawer-open'), true);
        assert.equal(backdrop.hidden, false);
        assert.equal(toggle.getAttribute('aria-expanded'), 'true');

        backdrop.click();
        assert.equal(root.classList.contains('is-admin-mobile-drawer-open'), false);
        assert.equal(backdrop.hidden, true);

        toggle.click();
        assert.equal(root.classList.contains('is-admin-mobile-drawer-open'), true);
        outsideArea.dispatchEvent(new window.MouseEvent('click', { bubbles: true }));
        assert.equal(root.classList.contains('is-admin-mobile-drawer-open'), false);
        assert.equal(backdrop.hidden, true);

        toggle.click();
        assert.equal(root.classList.contains('is-admin-mobile-drawer-open'), true);
        window.document.dispatchEvent(new window.KeyboardEvent('keydown', { key: 'Escape', bubbles: true }));
        assert.equal(root.classList.contains('is-admin-mobile-drawer-open'), false);
        assert.equal(backdrop.hidden, true);

        dom.window.close();
    });
}

for (const width of [951, 1200]) {
    test(`desktop collapse works and mobile drawer stays closed at ${width}px`, () => {
        const { dom, window } = createShellDom(width);
        const root = window.document.documentElement;
        const mobileToggle = window.document.querySelector('[data-admin-mobile-menu-toggle]');
        const collapseToggle = window.document.getElementById('adminSidebarCollapseToggle');

        mobileToggle.click();
        assert.equal(root.classList.contains('is-admin-mobile-drawer-open'), false);

        collapseToggle.click();
        assert.equal(root.classList.contains('is-admin-sidebar-collapsed'), true);
        collapseToggle.click();
        assert.equal(root.classList.contains('is-admin-sidebar-collapsed'), false);

        dom.window.close();
    });
}

test('resizing from open mobile drawer at 900px to 951px and 1200px clears stuck drawer state', () => {
    const { dom, window, setWidth } = createShellDom(900);
    const root = window.document.documentElement;
    const toggle = window.document.querySelector('[data-admin-mobile-menu-toggle]');
    const backdrop = window.document.getElementById('adminSidebarBackdrop');
    const sidebar = window.document.getElementById('adminSidebar');

    toggle.click();
    assert.equal(root.classList.contains('is-admin-mobile-drawer-open'), true);
    assert.equal(window.document.body.style.overflow, 'hidden');

    setWidth(951);
    assert.equal(root.classList.contains('is-admin-mobile-drawer-open'), false);
    assert.equal(backdrop.hidden, true);
    assert.equal(window.document.body.style.overflow, '');
    assert.equal(sidebar.hasAttribute('aria-hidden'), false);
    assert.equal(toggle.getAttribute('aria-expanded'), 'false');

    setWidth(1200);
    assert.equal(root.classList.contains('is-admin-mobile-drawer-open'), false);
    assert.equal(backdrop.hidden, true);

    dom.window.close();
});
