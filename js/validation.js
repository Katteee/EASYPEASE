/**
 * Validace formulářů na straně klienta (registrace, profil, administrace uživatele).
 *
 * Použití: <form class="js-validate" novalidate> a u polí atribut data-rule="...".
 * Pravidla odpovídají validaci na serveru (includes/user_service.php) – klientská validace
 * slouží jen pro pohodlí uživatele, server vše kontroluje znovu.
 *
 * Chybová hláška se zobrazuje pod polem průběžně (po opuštění pole a při psaní)
 * a při odeslání formuláře se odeslání zastaví a kurzor skočí na první chybné pole.
 */
(function () {
    'use strict';

    var MAX_PHOTO_BYTES = 10 * 1024 * 1024;
    var PHOTO_EXT = /\.(jpe?g|png|gif|bmp|tiff?|webp)$/i;

    // Pravidla: funkce vrací text chyby, nebo '' když je hodnota v pořádku.
    var rules = {
        login: function (v) {
            return /^[A-Za-z0-9_.\-]{3,50}$/.test(v) ? '' :
                'Login: 3–50 znaků, jen písmena bez diakritiky, číslice a _ . -';
        },
        name: function (v) {
            return /^\p{L}[\p{L}' \-]{0,49}$/u.test(v) ? '' : 'Zadejte platné jméno (pouze písmena, max. 50 znaků).';
        },
        email: function (v) {
            // Zjednodušená kontrola formátu e-mailu: něco@doména.tld
            return /^[^\s@]+@[^\s@]+\.[^\s@]{2,}$/.test(v) && v.length <= 100 ? '' :
                'Zadejte platný e-mail (např. jan.novak@example.cz).';
        },
        phone: function (v) {
            return /^\+?[0-9]{9,15}$/.test(v.replace(/[\s\-()]/g, '')) ? '' :
                'Zadejte telefon: 9–15 číslic, volitelně s „+“ (např. +420 123 456 789).';
        },
        password: function (v, input) {
            if (v === '' && !input.required) return ''; // heslo v profilu je volitelné
            return v.length >= 8 && v.length <= 72 && /[A-Za-z]/.test(v) && /\d/.test(v) ? '' :
                'Heslo: 8–72 znaků, alespoň jedno písmeno a jedna číslice.';
        },
        confirm: function (v, input) {
            var other = input.form.querySelector('[data-rule="password"]');
            return other && v === other.value ? '' : 'Hesla se neshodují.';
        },
        photo: function (v, input) {
            var file = input.files && input.files[0];
            if (!file) return input.required ? 'Vyberte profilovou fotografii.' : '';
            if (!PHOTO_EXT.test(file.name)) return 'Povolené formáty: JPEG, PNG, GIF, BMP, TIFF, WebP.';
            if (file.size > MAX_PHOTO_BYTES) return 'Fotografie je příliš velká (maximum 10 MB).';
            return '';
        }
    };

    /** Zkontroluje jedno pole a zobrazí/skryje chybovou hlášku. */
    function validateField(input) {
        var value = input.type === 'file' ? '' : input.value.trim();
        var msg = '';
        if (input.required && input.type !== 'file' && value === '') {
            msg = 'Toto pole je povinné.';
        } else if (rules[input.dataset.rule] && (value !== '' || input.type === 'file' || input.dataset.rule === 'confirm')) {
            msg = rules[input.dataset.rule](value, input);
        }
        showError(input, msg);
        return msg === '';
    }

    function showError(input, msg) {
        var box = input.parentNode.querySelector('.field-error');
        if (!box) {
            box = document.createElement('small');
            box.className = 'field-error';
            box.id = (input.id || input.name) + '-error';
            box.setAttribute('aria-live', 'polite');
            input.insertAdjacentElement('afterend', box);
            input.setAttribute('aria-describedby', box.id);
        }
        box.textContent = msg;
        input.classList.toggle('is-invalid', msg !== '');
        input.classList.toggle('is-valid', msg === '' && (input.value !== '' || (input.files && input.files.length)));
        input.setAttribute('aria-invalid', msg !== '' ? 'true' : 'false');
    }

    /** Náhled vybrané fotografie (TIFF prohlížeče většinou neumí zobrazit – pak se náhled skryje). */
    function previewPhoto(input) {
        var img = document.getElementById(input.dataset.preview || '');
        if (!img) return;
        var file = input.files && input.files[0];
        if (!file || !validateField(input)) { img.hidden = true; return; }
        img.onerror = function () { img.hidden = true; };
        img.onload = function () { img.hidden = false; };
        img.src = URL.createObjectURL(file);
    }

    document.querySelectorAll('form.js-validate').forEach(function (form) {
        var fields = form.querySelectorAll('input, select, textarea');

        fields.forEach(function (input) {
            if (input.type === 'hidden' || input.type === 'submit') return;
            input.addEventListener('blur', function () { input.dataset.touched = '1'; validateField(input); });
            input.addEventListener('input', function () {
                if (input.dataset.touched) validateField(input);
                // změna hesla → přepočítat i kontrolu shody
                if (input.dataset.rule === 'password') {
                    var c = form.querySelector('[data-rule="confirm"]');
                    if (c && c.dataset.touched) validateField(c);
                }
            });
            if (input.type === 'file') input.addEventListener('change', function () { previewPhoto(input); });
            if (input.tagName === 'SELECT') input.addEventListener('change', function () { validateField(input); });
        });

        form.addEventListener('submit', function (e) {
            var firstInvalid = null;
            fields.forEach(function (input) {
                if (input.type === 'hidden' || input.type === 'submit') return;
                input.dataset.touched = '1';
                if (!validateField(input) && !firstInvalid) firstInvalid = input;
            });
            if (firstInvalid) {
                e.preventDefault();
                firstInvalid.focus();
            }
        });
    });
})();
