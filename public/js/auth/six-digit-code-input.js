(function () {
    function createSixDigitCodeInput(container, sourceInput = null) {
        if (!(container instanceof HTMLElement)) {
            throw new TypeError('A container element is required.');
        }

        const inputs = [];

        for (let index = 0; index < 6; index += 1) {
            const input = document.createElement('input');
            input.type = 'text';
            input.inputMode = 'numeric';
            input.maxLength = 1;
            input.pattern = '[0-9]*';
            input.autocomplete = index === 0 ? 'one-time-code' : 'off';
            input.setAttribute('aria-label', `Digit ${index + 1} of 6`);
            input.required = true;
            container.appendChild(input);
            inputs.push(input);
        }

        function value() {
            return inputs.map((input) => input.value).join('');
        }

        function syncSource() {
            inputs.forEach((input) => {
                input.dataset.filled = input.value ? 'true' : 'false';
            });
            if (sourceInput instanceof HTMLInputElement) {
                sourceInput.value = value();
            }
        }

        function distribute(digits, startIndex, shouldFocus = true) {
            const cleanDigits = String(digits).replace(/\D/g, '');
            let nextIndex = startIndex;

            for (const digit of cleanDigits) {
                if (nextIndex >= inputs.length) break;
                inputs[nextIndex].value = digit;
                nextIndex += 1;
            }

            syncSource();
            if (shouldFocus) {
                const focusIndex = Math.min(nextIndex, inputs.length - 1);
                inputs[focusIndex].focus();
            }
        }

        inputs.forEach((input, index) => {
            input.addEventListener('input', () => {
                const digits = input.value.replace(/\D/g, '');
                if (digits.length > 1) {
                    distribute(digits, 0);
                    return;
                }

                input.value = digits.slice(0, 1);
                syncSource();
                if (input.value && inputs[index + 1]) inputs[index + 1].focus();
            });

            input.addEventListener('paste', (event) => {
                const pasted = event.clipboardData?.getData('text') || '';
                if (!pasted) return;
                event.preventDefault();
                inputs.forEach((digitInput) => {
                    digitInput.value = '';
                });
                distribute(pasted, 0);
            });

            input.addEventListener('keydown', (event) => {
                if (event.key === 'ArrowLeft' && inputs[index - 1]) {
                    event.preventDefault();
                    inputs[index - 1].focus();
                } else if (event.key === 'ArrowRight' && inputs[index + 1]) {
                    event.preventDefault();
                    inputs[index + 1].focus();
                } else if (event.key === 'Backspace') {
                    event.preventDefault();
                    if (input.value) {
                        input.value = '';
                        syncSource();
                    } else if (inputs[index - 1]) {
                        inputs[index - 1].focus();
                        inputs[index - 1].value = '';
                        syncSource();
                    }
                } else if (event.key === 'Delete') {
                    input.value = '';
                    syncSource();
                }
            });
        });

        return {
            value,
            setValue(nextValue, shouldFocus = true) {
                inputs.forEach((input) => {
                    input.value = '';
                });
                distribute(nextValue, 0, shouldFocus);
            },
            clear() {
                inputs.forEach((input) => {
                    input.value = '';
                });
                syncSource();
            },
            focus() {
                inputs[0].focus();
            },
            setDisabled(disabled) {
                inputs.forEach((input) => {
                    input.disabled = Boolean(disabled);
                });
            },
        };
    }

    window.createSixDigitCodeInput = createSixDigitCodeInput;
})();
