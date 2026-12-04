(() => {
    const root = document.querySelector('[data-staff-activity-logs]');
    if (!root) return;

    const form = root.querySelector('[data-activity-filters]');
    const body = root.querySelector('[data-activity-rows]');
    const error = root.querySelector('[data-activity-error]');
    const retry = root.querySelector('[data-activity-retry]');
    const pagination = root.querySelector('[data-activity-pagination]');
    const count = root.querySelector('[data-activity-count]');
    const total = root.querySelector('[data-activity-total]');
    let requestUrl = new URL(root.dataset.dataUrl, window.location.origin);

    const escapeText = (value) => String(value ?? '');
    const displayDate = (value) => {
        if (!value) return '—';
        const date = new Date(value);
        return Number.isNaN(date.getTime()) ? '—' : new Intl.DateTimeFormat(undefined, {
            day: '2-digit', month: 'short', year: 'numeric', hour: 'numeric', minute: '2-digit',
        }).format(date);
    };

    function renderRows(rows) {
        body.replaceChildren();
        if (!rows.length) {
            const tr = document.createElement('tr');
            const td = document.createElement('td');
            td.colSpan = 5;
            td.className = 'empty-row';
            td.textContent = 'No activity recorded yet.';
            tr.append(td);
            body.append(tr);
            return;
        }
        rows.forEach((row) => {
            const tr = document.createElement('tr');
            const values = [displayDate(row.created_at), escapeText(row.user_name || 'Guest'), escapeText(row.action), escapeText(row.description), row.subject_type ? `${escapeText(row.subject_type)}${row.subject_id ? ` #${escapeText(row.subject_id)}` : ''}` : '—'];
            values.forEach((value, index) => {
                const td = document.createElement('td');
                if (index === 0 || index === 4) td.className = 'cell-muted';
                if (index === 1) td.className = 'cell-name';
                if (index === 2) {
                    const code = document.createElement('code');
                    code.textContent = value;
                    td.append(code);
                } else td.textContent = value;
                tr.append(td);
            });
            body.append(tr);
        });
    }

    function renderPagination(meta) {
        pagination.replaceChildren();
        if (meta.last_page <= 1) return;

        const nav = document.createElement('nav');
        nav.setAttribute('aria-label', 'Activity log pages');
        const list = document.createElement('ul');
        list.className = 'pagination';

        const add = (label, page, { disabled = false, current = false } = {}) => {
            const item = document.createElement('li');
            item.className = 'page-item';
            if (disabled) item.classList.add('disabled');
            if (current) item.classList.add('active');

            const element = document.createElement(disabled || current ? 'span' : 'a');
            element.className = 'page-link';
            element.textContent = label;
            if (current) element.setAttribute('aria-current', 'page');
            if (disabled) element.setAttribute('aria-disabled', 'true');
            if (!disabled && !current) {
                element.href = '#';
                element.dataset.page = String(page);
                element.addEventListener('click', (event) => {
                    event.preventDefault();
                    load(page);
                });
            }
            item.append(element);
            list.append(item);
        };

        add('« Previous', meta.current_page - 1, { disabled: meta.current_page <= 1 });
        const pages = [1];
        for (let page = Math.max(2, meta.current_page - 2); page <= Math.min(meta.last_page - 1, meta.current_page + 2); page += 1) {
            pages.push(page);
        }
        if (meta.last_page > 1) pages.push(meta.last_page);

        let previousPage = 0;
        pages.forEach((page) => {
            const missingPages = page - previousPage - 1;
            if (missingPages === 1) {
                add(String(previousPage + 1), previousPage + 1);
            } else if (missingPages > 1) {
                add('...', null, { disabled: true });
            }
            add(String(page), page, { current: page === meta.current_page });
            previousPage = page;
        });
        add('Next »', meta.current_page + 1, { disabled: meta.current_page >= meta.last_page });
        nav.append(list);
        pagination.append(nav);
    }

    async function load(page = 1) {
        const url = new URL(requestUrl);
        url.searchParams.set('page', String(page));
        error.hidden = true;
        try {
            const response = await fetch(url, { headers: { Accept: 'application/json' }, credentials: 'same-origin' });
            if (!response.ok) throw new Error('Unable to load activity logs');
            const payload = await response.json();
            renderRows(payload.data || []);
            renderPagination(payload.pagination);
            total.textContent = String(payload.pagination.total);
            count.textContent = `Showing ${payload.pagination.from ?? 0} to ${payload.pagination.to ?? 0} of ${payload.pagination.total} results`;
            window.history.replaceState({}, '', `${window.location.pathname}${url.search}`);
        } catch (_) {
            error.hidden = false;
        }
    }

    form.addEventListener('submit', (event) => {
        event.preventDefault();
        requestUrl = new URL(root.dataset.dataUrl, window.location.origin);
        new FormData(form).forEach((value, key) => {
            if (String(value).trim()) requestUrl.searchParams.set(key, String(value).trim());
        });
        load(1);
    });
    retry.addEventListener('click', () => load(Number(new URLSearchParams(window.location.search).get('page')) || 1));
    const params = new URLSearchParams(window.location.search);
    ['user', 'action'].forEach((key) => {
        if (params.has(key)) form.elements[key].value = params.get(key);
    });
    requestUrl = new URL(root.dataset.dataUrl, window.location.origin);
    ['user', 'action'].forEach((key) => {
        if (params.has(key)) requestUrl.searchParams.set(key, params.get(key));
    });
    load(Number(params.get('page')) || 1);
})();
