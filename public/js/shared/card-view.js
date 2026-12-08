(function () {
    const KEY = 'sidehouse_card_view';
    const root = document.documentElement;
    let enabled = false;

    try {
        enabled = localStorage.getItem(KEY) === 'on';
    } catch (_) {}

    if (enabled) {
        root.dataset.cardView = 'on';
    } else {
        delete root.dataset.cardView;
    }

    const managedRoles = new WeakMap();
    const pendingTables = new Set();
    let flushQueued = false;

    function isCardViewOn() {
        return root.dataset.cardView === 'on';
    }

    function isOptedOut(table) {
        if (!table || table.nodeName !== 'TABLE') return true;
        if (table.closest('[data-card-view="off"]')) return true;
        const role = table.getAttribute('role');
        if ((role === 'presentation' || role === 'none') && !managedRoles.has(table)) {
            return true;
        }
        return false;
    }

    function setManagedRole(element, role) {
        if (!element) return;
        const current = element.getAttribute('role');
        if (managedRoles.has(element)) {
            if (current !== role) element.setAttribute('role', role);
            return;
        }
        if (current !== null) return;
        managedRoles.set(element, true);
        element.setAttribute('role', role);
    }

    function clearManagedRole(element) {
        if (!element || !managedRoles.has(element)) return;
        element.removeAttribute('role');
        managedRoles.delete(element);
    }

    function getHeaderLabels(table) {
        let headerRow = null;
        const head = table.tHead;
        if (head && head.rows.length > 0) {
            headerRow = head.rows[head.rows.length - 1];
        } else if (table.rows.length > 0) {
            const firstRow = table.rows[0];
            const cells = Array.from(firstRow.cells);
            if (cells.length > 0 && cells.every((cell) => cell.nodeName === 'TH')) {
                headerRow = firstRow;
            }
        }

        if (!headerRow) return [];

        const labels = [];
        Array.from(headerRow.cells).forEach((cell) => {
            const text = (cell.textContent || '').replace(/\s+/g, ' ').trim();
            const span = Math.max(1, cell.colSpan || 1);
            for (let i = 0; i < span; i += 1) {
                labels.push(text);
            }
        });
        return labels;
    }

    function isEmptyOrSpanningRow(row) {
        if (row.classList.contains('empty-row')) return true;
        if (row.querySelector('.skeleton')) return true;
        const cells = Array.from(row.cells);
        if (cells.length === 1) {
            const onlyCell = cells[0];
            if (onlyCell.classList.contains('empty-row')) return true;
            if (onlyCell.hasAttribute('colspan') && (onlyCell.colSpan || 1) > 1) return true;
        }
        if (cells.length > 1) {
            const trailingEmpty = cells.slice(1).every((cell) => (
                !(cell.textContent || '').trim()
                && !cell.querySelector('button, a, input, select, textarea, svg, img, span')
            ));
            if (trailingEmpty) return true;
        }
        return false;
    }

    function applyAriaRoles(table, active) {
        if (!active) {
            clearManagedRole(table);
            table.querySelectorAll('thead, tbody, tfoot, tr, th, td').forEach(clearManagedRole);
            return;
        }

        setManagedRole(table, 'table');
        if (table.tHead) setManagedRole(table.tHead, 'rowgroup');
        Array.from(table.tBodies).forEach((tbody) => setManagedRole(tbody, 'rowgroup'));
        if (table.tFoot) setManagedRole(table.tFoot, 'rowgroup');

        Array.from(table.rows).forEach((row) => {
            setManagedRole(row, 'row');
            Array.from(row.cells).forEach((cell) => {
                if (cell.nodeName === 'TH') {
                    const scope = cell.getAttribute('scope');
                    setManagedRole(cell, scope === 'row' ? 'rowheader' : 'columnheader');
                } else if (cell.nodeName === 'TD') {
                    setManagedRole(cell, 'cell');
                }
            });
        });
    }

    function processTable(table) {
        if (!table || !table.isConnected) return;

        if (!isCardViewOn() || isOptedOut(table)) {
            applyAriaRoles(table, false);
            return;
        }

        const labels = getHeaderLabels(table);
        Array.from(table.tBodies).forEach((tbody) => {
            Array.from(tbody.rows).forEach((row) => {
                if (isEmptyOrSpanningRow(row)) return;
                let colIndex = 0;
                Array.from(row.cells).forEach((cell) => {
                    const span = Math.max(1, cell.colSpan || 1);
                    if (cell.nodeName === 'TD' && !cell.hasAttribute('data-label')) {
                        const label = labels[colIndex] || '';
                        if (label) {
                            cell.setAttribute('data-label', label);
                        }
                    }
                    colIndex += span;
                });
            });
        });

        applyAriaRoles(table, true);
    }

    function processAllTables() {
        document.querySelectorAll('table').forEach(processTable);
    }

    function queueTable(table) {
        if (!table || table.nodeName !== 'TABLE') return;
        pendingTables.add(table);
        if (flushQueued) return;
        flushQueued = true;
        queueMicrotask(() => {
            flushQueued = false;
            const tables = Array.from(pendingTables);
            pendingTables.clear();
            tables.forEach(processTable);
        });
    }

    function collectTablesFromNode(node) {
        if (!node || node.nodeType !== 1) return;
        if (node.nodeName === 'TABLE') {
            queueTable(node);
            return;
        }
        const ancestorTable = node.closest?.('table');
        if (ancestorTable) {
            queueTable(ancestorTable);
            return;
        }
        node.querySelectorAll?.('table').forEach(queueTable);
    }

    document.addEventListener('DOMContentLoaded', () => {
        processAllTables();

        if (document.body) {
            const bodyObserver = new MutationObserver((mutations) => {
                if (!isCardViewOn()) return;
                mutations.forEach((mutation) => {
                    if (mutation.type !== 'childList') return;
                    const targetTable = mutation.target.nodeType === 1
                        ? mutation.target.closest?.('table')
                        : mutation.target.parentElement?.closest?.('table');
                    if (targetTable) {
                        queueTable(targetTable);
                        return;
                    }
                    mutation.addedNodes.forEach(collectTablesFromNode);
                });
            });
            bodyObserver.observe(document.body, { childList: true, subtree: true });
        }

        const rootObserver = new MutationObserver(() => {
            processAllTables();
        });
        rootObserver.observe(root, { attributes: true, attributeFilter: ['data-card-view'] });
    });
})();
