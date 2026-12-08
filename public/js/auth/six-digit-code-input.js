(function () {
    function createSixDigitCodeInput(container) {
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

        function distribute(digits, startIndex) {
            const cleanDigits = String(digits).replace(/\D/g, '');
            let nextIndex = startIndex;

            for (const digit of cleanDigits) {
                if (nextIndex >= inputs.length) break;
                inputs[nextIndex].value = digit;
                nextIndex += 1;
            }

            const focusIndex = Math.min(nextIndex, inputs.length - 1);
            inputs[focusIndex].focus();
        }

        inputs.forEach((input, index) => {
            input.addEventListener('input', () => {
                const digits = input.value.replace(/\D/g, '');
                if (digits.length > 1) {
                    distribute(digits, 0);
                    return;
                }

                input.value = digits.slice(0, 1);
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
                    } else if (inputs[index - 1]) {
                        inputs[index - 1].focus();
                        inputs[index - 1].value = '';
                    }
                } else if (event.key === 'Delete') {
                    input.value = '';
                }
            });
        });

        return {
            value,
            clear() {
                inputs.forEach((input) => {
                    input.value = '';
                });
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
