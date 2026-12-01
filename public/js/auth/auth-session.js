(function () {
    const expiredMessage = 'Your page expired. Please reload and try again.';
    let reloadScheduled = false;

    async function readJson(response) {
        const contentType = response.headers.get('content-type') || '';

        if (response.status === 419 || response.redirected) {
            let payload = {};
            if (contentType.includes('application/json')) {
                payload = await response.json().catch(() => ({}));
            }

            const error = new Error(payload.message || expiredMessage);
            error.code = 'AUTH_PAGE_EXPIRED';
            throw error;
        }

        if (!contentType.includes('application/json')) {
            throw new Error('The server returned an unexpected response. Please reload and try again.');
        }

        return response.json();
    }

    function handleExpired(error) {
        if (!error || error.code !== 'AUTH_PAGE_EXPIRED') {
            return false;
        }

        if (typeof window.showToast === 'function') {
            window.showToast(error.message, 'error');
        } else {
            window.alert(error.message);
        }

        if (!reloadScheduled) {
            reloadScheduled = true;
            window.setTimeout(() => window.location.reload(), 1800);
        }

        return true;
    }

    window.SideHouseAuthSession = { readJson, handleExpired };

    window.addEventListener('pageshow', (event) => {
        if (event.persisted) {
            window.location.reload();
        }
    });
})();
