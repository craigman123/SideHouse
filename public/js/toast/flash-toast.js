document.addEventListener('DOMContentLoaded', function () {
    var box = document.getElementById('flashData');
    if (!box) return;

    var notice = box.dataset.notice;
    var errorMsg = box.dataset.error;
    var successMsg = box.dataset.success;

    if (notice) showToast(notice, 'success');
    if (errorMsg) showToast(errorMsg, 'error');
    if (successMsg && !notice) showToast(successMsg, 'success');
});