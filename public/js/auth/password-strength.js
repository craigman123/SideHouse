(function (root, factory) {
    const api = factory();

    if (typeof module === 'object' && module.exports) {
        module.exports = api;
    }

    if (root) {
        root.PasswordStrength = api;
        if (root.document) {
            const start = () => api.initialize(root.document);
            if (root.document.readyState === 'loading') {
                root.document.addEventListener('DOMContentLoaded', start, { once: true });
            } else {
                start();
            }
        }
    }
})(typeof globalThis === 'object' ? globalThis : this, function () {
    const LABELS = ['', 'Weak', 'Good', 'Very good', 'Strong', 'Unique'];
    const COMMON_WORDS = ['password', 'sidehouse', 'welcome', 'letmein', 'qwerty', 'admin', 'secret'];
    const SEQUENCES = [
        'abcdefghijklmnopqrstuvwxyz',
        '0123456789',
        'qwertyuiop',
        'asdfghjkl',
        'zxcvbnm',
    ];

    function hasSimpleSequence(value) {
        const normalized = value.toLowerCase();
        const sequences = SEQUENCES.concat(SEQUENCES.map((sequence) => Array.from(sequence).reverse().join('')));

        return sequences.some((sequence) => {
            for (let index = 0; index <= sequence.length - 4; index += 1) {
                if (normalized.includes(sequence.slice(index, index + 4))) return true;
            }
            return false;
        });
    }

    function hasRepeatedChunk(value) {
        const characters = Array.from(value.toLowerCase());
        const maxChunkLength = Math.min(16, Math.floor(characters.length / 2));

        for (let chunkLength = 2; chunkLength <= maxChunkLength; chunkLength += 1) {
            for (let start = 0; start + (chunkLength * 2) <= characters.length; start += 1) {
                let repeated = true;
                for (let offset = 0; offset < chunkLength; offset += 1) {
                    if (characters[start + offset] !== characters[start + chunkLength + offset]) {
                        repeated = false;
                        break;
                    }
                }
                if (repeated) return true;
            }
        }

        for (let chunkLength = 2; chunkLength <= Math.floor(characters.length / 2); chunkLength += 1) {
            if (characters.length % chunkLength !== 0) continue;
            let repeated = true;
            for (let index = chunkLength; index < characters.length; index += 1) {
                if (characters[index] !== characters[index % chunkLength]) {
                    repeated = false;
                    break;
                }
            }
            if (repeated) return true;
        }

        return false;
    }

    function normalizeIdentifiers(identifiers) {
        const values = Array.isArray(identifiers) ? identifiers : [identifiers];
        return Array.from(new Set(values
            .map((value) => String(value || '').trim().toLowerCase().split('@')[0])
            .filter((value) => value.length >= 3)));
    }

    function scorePassword(password, identifiers) {
        const value = typeof password === 'string' ? password : String(password || '');
        const characters = Array.from(value);
        const length = characters.length;
        if (length === 0) return { score: 0, label: '', needsMinimum: false };
        if (length < 12) return { score: 1, label: LABELS[1], needsMinimum: true };

        const variety = [
            /[a-z]/.test(value),
            /[A-Z]/.test(value),
            /[0-9]/.test(value),
            /[^A-Za-z0-9]/.test(value),
        ].filter(Boolean).length;

        let score = 1;
        if (variety >= 2) score += 1;
        if (variety >= 3) score += 1;
        if (length >= 16) score += 1;
        if (length >= 20) score += 1;

        const normalized = value.toLowerCase();
        const allSameCharacter = characters.every((character) => character.toLowerCase() === characters[0].toLowerCase());
        const repeatedChunk = !allSameCharacter && hasRepeatedChunk(value);
        const commonWord = COMMON_WORDS.some((word) => normalized.includes(word));
        const includesIdentity = normalizeIdentifiers(identifiers)
            .some((identifier) => normalized.includes(identifier));
        const penalty = (allSameCharacter ? 2 : 0)
            + (repeatedChunk ? 1 : 0)
            + (hasSimpleSequence(value) ? 1 : 0)
            + (commonWord ? 1 : 0)
            + (includesIdentity ? 1 : 0);

        if (length >= 16 && variety >= 3 && penalty === 0) {
            score = 5;
        } else {
            score = Math.max(1, score - penalty);
        }

        return { score, label: LABELS[score], needsMinimum: false };
    }

    function initialize(documentRoot) {
        if (!documentRoot || typeof documentRoot.getElementById !== 'function') return;

        const configs = [
            {
                passwordId: 'password',
                confirmationId: 'password_confirmation',
                meterId: 'registerPasswordStrength',
                matchId: 'registerPasswordMatch',
                identifierIds: ['username', 'email'],
            },
            {
                passwordId: 'password-reset-new-password',
                confirmationId: 'password-reset-confirmation',
                meterId: 'passwordResetStrength',
                matchId: 'passwordResetMatch',
                identifierIds: ['password-reset-email'],
                modalId: 'password-reset-modal',
            },
        ];

        configs.forEach((config) => {
            const passwordInput = documentRoot.getElementById(config.passwordId);
            const meter = documentRoot.getElementById(config.meterId);
            const label = meter && meter.querySelector('.password-strength-label');
            const helper = meter && meter.querySelector('.password-strength-helper');
            const confirmationInput = documentRoot.getElementById(config.confirmationId);
            const matchHint = documentRoot.getElementById(config.matchId);
            if (!passwordInput || !meter || !label || !helper) return;

            const form = passwordInput.form;
            const identifiers = config.identifierIds
                .map((id) => documentRoot.getElementById(id))
                .filter(Boolean);
            const modal = config.modalId ? documentRoot.getElementById(config.modalId) : null;

            function resetMeter() {
                meter.hidden = true;
                meter.dataset.score = '0';
                label.textContent = '';
                helper.hidden = true;
            }

            function updateMatchHint() {
                if (!confirmationInput || !matchHint) return;
                if (!confirmationInput.value) {
                    matchHint.hidden = true;
                    matchHint.textContent = '';
                    delete matchHint.dataset.match;
                    return;
                }

                const matches = confirmationInput.value === passwordInput.value;
                matchHint.hidden = false;
                matchHint.dataset.match = matches ? 'true' : 'false';
                matchHint.textContent = matches ? 'Passwords match' : "Passwords don't match";
            }

            function updateMeter() {
                if (!passwordInput.value) {
                    resetMeter();
                    return;
                }

                const result = scorePassword(passwordInput.value, identifiers.map((input) => input.value));
                meter.hidden = false;
                meter.dataset.score = String(result.score);
                label.textContent = result.label;
                helper.hidden = !result.needsMinimum;
            }

            function update() {
                updateMeter();
                updateMatchHint();
            }

            function reset() {
                resetMeter();
                if (matchHint) {
                    matchHint.hidden = true;
                    matchHint.textContent = '';
                    delete matchHint.dataset.match;
                }
            }

            function deferUpdate(callback) {
                const view = documentRoot.defaultView;
                if (view && typeof view.setTimeout === 'function') {
                    view.setTimeout(callback, 0);
                } else {
                    callback();
                }
            }

            passwordInput.addEventListener('input', update);
            passwordInput.addEventListener('paste', () => deferUpdate(update));
            if (confirmationInput) {
                confirmationInput.addEventListener('input', updateMatchHint);
                confirmationInput.addEventListener('paste', () => deferUpdate(updateMatchHint));
            }
            identifiers.forEach((input) => {
                input.addEventListener('input', updateMeter);
                input.addEventListener('change', updateMeter);
            });
            if (form) {
                form.addEventListener('reset', () => deferUpdate(update));
            }
            if (modal) {
                modal.querySelectorAll('[data-password-reset-close]').forEach((closeControl) => {
                    closeControl.addEventListener('click', reset);
                });
                documentRoot.addEventListener('keydown', (event) => {
                    if (event.key === 'Escape' && !modal.hidden) reset();
                });
            }

            update();
        });
    }

    return { scorePassword, initialize };
});
