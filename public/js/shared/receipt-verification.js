(() => {
    const workspace = document.getElementById('bookingsWorkspace');
    const overlay = document.querySelector('[data-receipt-check-overlay]');
    const openButton = document.querySelector('[data-receipt-check-open]');
    if (!workspace || !overlay || !openButton) return;

    const dialog = overlay.querySelector('[role="dialog"]');
    const screens = Array.from(dialog.querySelectorAll('[data-receipt-screen]'));
    const scanForm = dialog.querySelector('[data-receipt-form="scan"]');
    const typeForm = dialog.querySelector('[data-receipt-form="type"]');
    const scanInput = scanForm.querySelector('input[name="code"]');
    const typeInput = typeForm.querySelector('input[name="code"]');
    const scanMessage = dialog.querySelector('[data-receipt-scan-message]');
    const cameraPanel = dialog.querySelector('[data-receipt-camera]');
    const cameraActions = dialog.querySelector('[data-receipt-camera-actions]');
    const video = dialog.querySelector('[data-receipt-video]');
    const resultPanel = dialog.querySelector('[data-receipt-result]');
    const detailsPanel = dialog.querySelector('[data-receipt-details]');
    const endpoint = workspace.dataset.receiptVerifyUrl;

    let activeScreen = 'choice';
    let requestInFlight = false;
    let cameraStream = null;
    let detector = null;
    let cameraTimer = null;
    let cameraAttempt = 0;
    let cameraStarting = false;
    let scanSubmitting = false;
    let lastScannedCode = '';
    let lastScannedAt = 0;
    let previousFocus = null;

    const allInputs = [scanInput, typeInput];
    const setScreen = (name) => {
        activeScreen = name;
        screens.forEach((screen) => {
            screen.hidden = screen.dataset.receiptScreen !== name;
        });
    };

    const clearFields = () => {
        allInputs.forEach((input) => {
            input.value = '';
            input.removeAttribute('aria-invalid');
        });
        dialog.querySelectorAll('[data-receipt-error]').forEach((error) => {
            error.textContent = '';
            error.hidden = true;
        });
    };

    const setBusy = (busy) => {
        requestInFlight = busy;
        dialog.setAttribute('aria-busy', busy ? 'true' : 'false');
        dialog.querySelectorAll('button, input').forEach((control) => {
            control.disabled = busy;
        });
        openButton.disabled = busy;
    };

    const focusCurrentScreen = () => {
        if (activeScreen === 'choice') {
            dialog.querySelector('[data-receipt-method="scan"]').focus();
        } else if (activeScreen === 'type') {
            typeInput.focus();
        } else if (activeScreen === 'scan' && !scanForm.hidden) {
            scanInput.focus();
        } else if (activeScreen === 'scan') {
            dialog.querySelector('[data-receipt-back]').focus();
        } else {
            dialog.querySelector('[data-receipt-another]').focus();
        }
    };

    const stopCamera = () => {
        cameraAttempt += 1;
        cameraStarting = false;
        if (cameraTimer !== null) {
            window.clearTimeout(cameraTimer);
            cameraTimer = null;
        }
        if (cameraStream) {
            cameraStream.getTracks().forEach((track) => track.stop());
            cameraStream = null;
        }
        detector = null;
        video.srcObject = null;
        cameraPanel.hidden = true;
        cameraActions.hidden = true;
    };

    const closeDialog = () => {
        if (requestInFlight) return;
        stopCamera();
        clearFields();
        overlay.hidden = true;
        openButton.disabled = false;
        previousFocus?.focus?.();
    };

    const showScannerFallback = (message) => {
        stopCamera();
        scanMessage.textContent = message;
        scanForm.hidden = false;
        cameraActions.hidden = true;
        if (!document.hidden && !requestInFlight) scanInput.focus();
    };

    const showToast = (message) => {
        if (typeof window.showToast === 'function') window.showToast(message, 'error');
    };

    const setFieldError = (method, message) => {
        const input = method === 'scan' ? scanInput : typeInput;
        const error = dialog.querySelector(`[data-receipt-error="${method}"]`);
        input.setAttribute('aria-invalid', 'true');
        error.textContent = message;
        error.hidden = false;
    };

    const appendDetail = (list, label, value) => {
        const term = document.createElement('dt');
        const description = document.createElement('dd');
        term.textContent = label;
        description.textContent = String(value ?? 'Not provided');
        list.append(term, description);
    };

    const renderResult = (payload) => {
        const labels = {
            valid: ['Valid', '✓'],
            not_found: ['Not found', '?'],
            not_valid: ['Not valid', '×'],
            already_past: ['Already past', '◷'],
        };
        const [label, icon] = labels[payload.state] || ['Not found', '?'];
        resultPanel.dataset.state = payload.state;
        resultPanel.replaceChildren();

        const iconElement = document.createElement('span');
        iconElement.className = 'receipt-check-result-icon';
        iconElement.setAttribute('aria-hidden', 'true');
        iconElement.textContent = icon;

        const copy = document.createElement('span');
        copy.className = 'receipt-check-result-copy';
        const title = document.createElement('strong');
        const message = document.createElement('span');
        title.textContent = label;
        message.textContent = String(payload.message || '');
        copy.append(title, message);
        resultPanel.append(iconElement, copy);

        detailsPanel.replaceChildren();
        if (!['valid', 'already_past'].includes(payload.state)) return;

        const paymentDetails = document.createElement('dl');
        paymentDetails.className = 'receipt-check-details-list';
        appendDetail(paymentDetails, 'Receipt number', payload.receipt_number);
        appendDetail(paymentDetails, 'Amount paid', `PHP ${payload.amount_paid}`);
        appendDetail(paymentDetails, 'Credits applied', `PHP ${payload.credits_applied}`);
        appendDetail(paymentDetails, 'Given credits', `PHP ${payload.given_credits}`);
        appendDetail(paymentDetails, 'Reserved credits', `PHP ${payload.reserved_credits}`);
        appendDetail(paymentDetails, 'Payment method', payload.payment_method);
        appendDetail(paymentDetails, 'Paid at (Asia/Manila)', payload.paid_at);
        appendDetail(paymentDetails, 'Customer', payload.customer_name);
        appendDetail(paymentDetails, 'Email', payload.customer_email);
        appendDetail(paymentDetails, 'Phone', payload.customer_phone);
        detailsPanel.append(paymentDetails);

        (Array.isArray(payload.bookings) ? payload.bookings : []).forEach((booking) => {
            const card = document.createElement('section');
            card.className = 'receipt-check-booking';
            const heading = document.createElement('h3');
            heading.textContent = `${booking.type_label || 'Court booking'} · ${booking.court || 'Court'}`;
            card.append(heading);

            (Array.isArray(booking.schedules) ? booking.schedules : []).forEach((schedule) => {
                const line = document.createElement('p');
                line.textContent = `${schedule.date || ''} · ${schedule.time || ''}`;
                card.append(line);
                if (schedule.open_play_title) {
                    const event = document.createElement('p');
                    event.textContent = `Open play: ${schedule.open_play_title}`;
                    card.append(event);
                }
                if (schedule.is_past) {
                    const past = document.createElement('p');
                    past.className = 'receipt-check-past-flag';
                    past.textContent = 'This booking date has passed.';
                    card.append(past);
                }
            });

            detailsPanel.append(card);
        });
    };

    const submitCode = async (rawCode, method) => {
        if (requestInFlight) return;

        const code = String(rawCode || '').trim().slice(0, 128);
        clearFields();
        if (!code) {
            setFieldError(method, 'Enter a receipt number or scan a receipt QR.');
            focusCurrentScreen();
            return;
        }

        stopCamera();
        setBusy(true);
        let showResultPanel = false;
        let fieldMessage = '';
        let toastMessage = '';

        try {
            const csrfToken = document.querySelector('meta[name="csrf-token"]')?.content || '';
            const response = await fetch(endpoint, {
                method: 'POST',
                credentials: 'same-origin',
                headers: {
                    Accept: 'application/json',
                    'Content-Type': 'application/json',
                    'X-CSRF-TOKEN': csrfToken,
                },
                body: JSON.stringify({ code }),
            });
            const payload = await response.json();
            if (!response.ok) {
                throw new Error(payload.message || 'Receipt check failed. Please try again.');
            }
            if (!['valid', 'not_found', 'not_valid', 'already_past'].includes(payload.state)) {
                throw new Error('Receipt check returned an unexpected response.');
            }

            renderResult(payload);
            setScreen('result');
            showResultPanel = true;
        } catch (error) {
            fieldMessage = error.message || 'Receipt check failed. Please try again.';
            toastMessage = fieldMessage;
        } finally {
            allInputs.forEach((input) => { input.value = ''; });
            setBusy(false);
        }

        if (showResultPanel) {
            focusCurrentScreen();
        } else {
            if (method === 'scan' && scanForm.hidden) {
                showScannerFallback('This scan could not be checked. Scan again or enter the code below.');
            }
            setFieldError(method, fieldMessage);
            showToast(toastMessage);
            focusCurrentScreen();
        }
    };

    const scanFrames = async () => {
        if (!cameraStream || !detector || activeScreen !== 'scan' || scanSubmitting) return;
        try {
            const detections = await detector.detect(video);
            const rawCode = String(detections[0]?.rawValue || '').trim();
            if (rawCode) {
                const now = Date.now();
                if (rawCode === lastScannedCode && now - lastScannedAt < 3000) {
                    cameraTimer = window.setTimeout(scanFrames, 200);
                    return;
                }
                lastScannedCode = rawCode;
                lastScannedAt = now;
                scanSubmitting = true;
                stopCamera();
                await submitCode(rawCode, 'scan');
                scanSubmitting = false;
                return;
            }
        } catch {
            showScannerFallback('The QR could not be read. Use your scanner to enter the code instead.');
            return;
        }

        if (cameraStream) cameraTimer = window.setTimeout(scanFrames, 200);
    };

    const startCamera = async () => {
        scanSubmitting = false;
        scanForm.hidden = true;
        cameraPanel.hidden = true;
        cameraActions.hidden = false;
        scanMessage.textContent = 'Point the camera at the receipt QR code.';

        if (!navigator.mediaDevices?.getUserMedia || typeof window.BarcodeDetector !== 'function') {
            showScannerFallback('Camera scanning is not available in this browser. Scan with your scanner below.');
            return;
        }

        const attempt = ++cameraAttempt;
        cameraStarting = true;
        try {
            if (typeof window.BarcodeDetector.getSupportedFormats === 'function') {
                const formats = await window.BarcodeDetector.getSupportedFormats();
                if (attempt !== cameraAttempt || overlay.hidden) return;
                if (!formats.includes('qr_code')) {
                    showScannerFallback('QR camera scanning is not supported here. Scan with your scanner below.');
                    return;
                }
            }

            if (attempt !== cameraAttempt || overlay.hidden) return;
            detector = new window.BarcodeDetector({ formats: ['qr_code'] });
            const stream = await navigator.mediaDevices.getUserMedia({
                video: { facingMode: { ideal: 'environment' } },
                audio: false,
            });
            if (attempt !== cameraAttempt || overlay.hidden) {
                stream.getTracks().forEach((track) => track.stop());
                return;
            }

            cameraStarting = false;
            cameraStream = stream;
            video.srcObject = stream;
            await video.play();
            cameraPanel.hidden = false;
            cameraActions.hidden = false;
            scanForm.hidden = true;
            scanFrames();
        } catch (error) {
            if (attempt !== cameraAttempt) return;
            const denied = ['NotAllowedError', 'SecurityError'].includes(error?.name);
            showScannerFallback(denied
                ? 'Camera permission was denied. Scan with your scanner below.'
                : 'The camera could not be started. Scan with your scanner below.');
        } finally {
            if (attempt === cameraAttempt) cameraStarting = false;
        }
    };

    const openDialog = () => {
        previousFocus = document.activeElement;
        clearFields();
        stopCamera();
        resultPanel.replaceChildren();
        detailsPanel.replaceChildren();
        setScreen('choice');
        dialog.setAttribute('aria-busy', 'false');
        overlay.hidden = false;
        focusCurrentScreen();
    };

    openButton.addEventListener('click', openDialog);

    dialog.addEventListener('click', (event) => {
        const button = event.target.closest('button');
        if (!button) return;

        if (button.matches('[data-receipt-close]')) {
            closeDialog();
        } else if (button.matches('[data-receipt-method="scan"]')) {
            setScreen('scan');
            dialog.querySelector('[data-receipt-back]').focus();
            startCamera();
        } else if (button.matches('[data-receipt-method="type"]')) {
            setScreen('type');
            typeInput.focus();
        } else if (button.matches('[data-receipt-back]')) {
            stopCamera();
            clearFields();
            setScreen('choice');
            focusCurrentScreen();
        } else if (button.matches('[data-receipt-another]')) {
            stopCamera();
            clearFields();
            resultPanel.replaceChildren();
            detailsPanel.replaceChildren();
            setScreen('choice');
            focusCurrentScreen();
        }
    });

    overlay.addEventListener('click', (event) => {
        if (event.target === overlay && !requestInFlight) closeDialog();
    });

    [scanForm, typeForm].forEach((form) => {
        form.addEventListener('submit', (event) => {
            event.preventDefault();
            const method = form.dataset.receiptForm;
            const input = method === 'scan' ? scanInput : typeInput;
            submitCode(input.value, method);
        });
    });

    document.addEventListener('keydown', (event) => {
        if (overlay.hidden) return;

        if (event.key === 'Escape') {
            event.preventDefault();
            if (cameraStream || cameraStarting) stopCamera();
            if (!requestInFlight) closeDialog();
            return;
        }

        if (event.key !== 'Tab') return;
        const focusable = Array.from(dialog.querySelectorAll('button:not(:disabled), input:not(:disabled)'))
            .filter((element) => !element.closest('[hidden]'));
        if (focusable.length === 0) {
            event.preventDefault();
            dialog.focus();
            return;
        }

        const first = focusable[0];
        const last = focusable[focusable.length - 1];
        if (event.shiftKey && document.activeElement === first) {
            event.preventDefault();
            last.focus();
        } else if (!event.shiftKey && document.activeElement === last) {
            event.preventDefault();
            first.focus();
        }
    });

    document.addEventListener('visibilitychange', () => {
        if (document.hidden && (cameraStream || cameraStarting)) {
            stopCamera();
            showScannerFallback('Camera stopped because the page was hidden. Scan with your scanner below.');
        }
    });
})();
