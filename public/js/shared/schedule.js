(function () {
    function initToasts() {
        document.querySelectorAll('.schedule-toast').forEach(toast => {
            const timer = setTimeout(() => dismissToast(toast), 5000);
            const closeBtn = toast.querySelector('.schedule-toast-close');
            if (closeBtn) {
                closeBtn.addEventListener('click', () => {
                    clearTimeout(timer);
                    dismissToast(toast);
                });
            }
        });
    }

    function dismissToast(toast) {
        toast.classList.add('schedule-toast-hide');
        toast.addEventListener('transitionend', () => toast.remove(), { once: true });
    }

    document.addEventListener('DOMContentLoaded', initToasts);
})();
