/**
 * Utilidades globales de JavaScript compartidas por todas las vistas de Loyalty QR.
 *
 * Se carga desde `templates/base.html.twig` antes de los scripts específicos de cada página
 * y expone helpers comunes bajo el espacio de nombres `window.LoyaltyApp`.
 */
document.addEventListener('DOMContentLoaded', () => {
    window.LoyaltyApp = window.LoyaltyApp || {
        /**
         * Valida que una cadena corresponda a un color hexadecimal completo `#RRGGBB`.
         */
        isValidHex(hex) {
            return /^#[0-9A-Fa-f]{6}$/.test((hex || '').trim());
        }
    };

    // Toggle de modo oscuro: el botón flotante [data-theme-toggle] (ver
    // `_theme_toggle.html.twig`, incluido una sola vez en `base.html.twig`) alterna
    // <html data-theme> y lo persiste. El icono (sol/luna) reacciona solo por CSS
    // (`.lq-theme-fab-icon--*` en app-base.css); aquí solo cambiamos el atributo y el
    // estado de accesibilidad. El script anti-flash de `base.html.twig` ya puso el valor
    // inicial antes de pintar.
    const currentTheme = () => document.documentElement.getAttribute('data-theme') === 'dark' ? 'dark' : 'light';

    document.querySelectorAll('[data-theme-toggle]').forEach((button) => {
        button.setAttribute('aria-pressed', currentTheme() === 'dark' ? 'true' : 'false');
        button.addEventListener('click', () => {
            const next = currentTheme() === 'dark' ? 'light' : 'dark';
            document.documentElement.setAttribute('data-theme', next);
            document.querySelectorAll('[data-theme-toggle]').forEach((other) => {
                other.setAttribute('aria-pressed', next === 'dark' ? 'true' : 'false');
            });
            try {
                localStorage.setItem('lq-theme', next);
            } catch (e) {}
        });
    });

    // Modal genérico: [data-modal-open="id"] lo abre, [data-modal-close] (dentro del
    // modal o en su fondo) y Escape lo cierran. Única implementación para todo el sitio
    // (p. ej. confirmar suspensión de negocio en el panel admin).
    document.querySelectorAll('[data-modal-open]').forEach((trigger) => {
        trigger.addEventListener('click', () => {
            const modal = document.getElementById(trigger.dataset.modalOpen);
            if (modal) {
                modal.hidden = false;
                const firstField = modal.querySelector('textarea, input, button');
                if (firstField) {
                    firstField.focus();
                }
            }
        });
    });

    document.querySelectorAll('[data-modal]').forEach((modal) => {
        modal.querySelectorAll('[data-modal-close]').forEach((closer) => {
            closer.addEventListener('click', () => {
                modal.hidden = true;
            });
        });
    });

    document.addEventListener('keydown', (e) => {
        if (e.key !== 'Escape') {
            return;
        }
        document.querySelectorAll('[data-modal]:not([hidden])').forEach((modal) => {
            modal.hidden = true;
        });
    });

    // Mostrar/ocultar contraseña con ícono de ojo: única implementación global para
    // cualquier botón `[data-toggle-password]` (antes duplicada en login.js y
    // customer-portal.js con texto "Ver"/"Ocultar"; el ícono ahora lo resuelve
    // `.pw-toggle-icon--on/--off` en app-base.css según `aria-pressed`).
    document.querySelectorAll('[data-toggle-password]').forEach((toggleBtn) => {
        toggleBtn.setAttribute('aria-pressed', 'false');
        toggleBtn.addEventListener('click', () => {
            const targetId = toggleBtn.dataset.togglePassword;
            const input = targetId ? document.getElementById(targetId) : null;
            if (!input) {
                return;
            }
            const show = input.type === 'password';
            input.type = show ? 'text' : 'password';
            toggleBtn.setAttribute('aria-pressed', show ? 'true' : 'false');
        });
    });

    // Validación en vivo de contraseñas y claves de recuperación.
    // - `[data-pw-rules="regla1,regla2"]` en un input: cada regla se evalúa en cada
    //   `input` y pinta de verde el checklist `[data-pw-rules-for="idDelInput"]` asociado.
    // - `[data-pw-match="otroInputId"]` en un input de confirmación: regla "match".
    // - El formulario que los contiene necesita `[data-validate-pw]`: al enviarlo se
    //   revalida todo; si algo falla NO se manda (así nunca se pierde lo ya escrito ni
    //   se recarga la página con los campos vacíos) y se resalta el primer campo inválido.
    const PW_RULE_TESTERS = {
        len6: (v) => v.length >= 6,
        digit: (v) => /\d/.test(v),
        key4: (v) => v.length === 4,
        keyformat: (v) => /^(?=.*[A-Z])(?=.*\d)[A-Z0-9]{4}$/.test(v.toUpperCase()),
    };

    // TODO: PW_RULE_LABELS no se usa en este archivo — las etiquetas del checklist se
    // escriben directo en cada template (`<li data-rule="...">Texto</li>`). Queda aquí
    // como referencia de los textos esperados por regla; si se usa en el futuro para
    // generar el checklist desde JS, hay que mantenerlo sincronizado con los templates.
    const PW_RULE_LABELS = {
        len6: 'Mínimo 6 caracteres',
        digit: 'Al menos un número',
        key4: 'Exactamente 4 caracteres',
        keyformat: 'Combina letra y número',
        match: 'Coincide',
    };

    function pwFieldRules(input) {
        const rules = (input.dataset.pwRules || '').split(',').map((r) => r.trim()).filter(Boolean);
        if (input.dataset.pwMatch) {
            rules.push('match');
        }

        return rules;
    }

    function pwRuleValid(input, rule) {
        const value = input.value || '';
        if (rule === 'match') {
            const other = document.getElementById(input.dataset.pwMatch);
            if (value === '' || other === null) {
                return false;
            }
            // Las claves de recuperación se comparan sin distinguir mayúsculas/minúsculas,
            // igual que el backend (`mb_strtoupper` antes de comparar/hashear).
            if (input.dataset.pwMatchCi !== undefined) {
                return value.toUpperCase() === other.value.toUpperCase();
            }

            return value === other.value;
        }

        return (PW_RULE_TESTERS[rule] || (() => true))(value);
    }

    function paintPwRules(input) {
        const list = document.querySelector(`[data-pw-rules-for="${input.id}"]`);
        if (!list) {
            return true;
        }

        let allValid = true;
        pwFieldRules(input).forEach((rule) => {
            const valid = pwRuleValid(input, rule);
            allValid = allValid && valid;
            const li = list.querySelector(`[data-rule="${rule}"]`);
            if (li) {
                li.classList.toggle('is-valid', valid);
            }
        });

        return allValid;
    }

    const pwValidatedInputs = document.querySelectorAll('[data-pw-rules], [data-pw-match]');
    pwValidatedInputs.forEach((input) => {
        paintPwRules(input);
        input.addEventListener('input', () => {
            paintPwRules(input);
            // El campo de confirmación depende del valor de este, y viceversa.
            document.querySelectorAll(`[data-pw-match="${input.id}"]`).forEach((dependent) => paintPwRules(dependent));
        });
    });

    document.querySelectorAll('form[data-validate-pw]').forEach((form) => {
        form.addEventListener('submit', (e) => {
            let firstInvalid = null;
            form.querySelectorAll('[data-pw-rules], [data-pw-match]').forEach((input) => {
                const valid = paintPwRules(input);
                input.classList.toggle('is-invalid', !valid);
                if (!valid && !firstInvalid) {
                    firstInvalid = input;
                }
            });

            if (firstInvalid) {
                e.preventDefault();
                // `stopImmediatePropagation` (no solo `stopPropagation`): este listener se
                // registra antes que el de `.js-submit-lock` en login.js (app-base.js carga
                // primero), así que sin esto el botón igual quedaría deshabilitado con texto
                // "Guardando..." aunque el envío se haya cancelado.
                e.stopImmediatePropagation();
                firstInvalid.focus();
            }
        });
    });

    // Campos de teléfono `[data-phone-input]` (WhatsApp del cliente en `/p/{token}` y del
    // negocio en el panel admin): ÚNICAMENTE 10 dígitos, sin código de país
    // (`App\Util\PhoneNumber::isValid`, el servidor vuelve a validar).
    // - Al escribir o pegar se borra todo lo que no sea número (`+`, espacios, guiones,
    //   paréntesis). `maxlength="10"` impide teclear más de 10.
    // - Lo pegado NO se recorta: si alguien pega `+52 229 123 4567` quedan 12 dígitos y el
    //   formulario no se envía hasta que quite el `52` (recortarlo a 10 daría en silencio
    //   un número equivocado, `5222912345`).
    // - El mensaje del navegador es el mismo texto de ayuda del campo (`title`).
    const PHONE_DIGITS = 10;
    document.querySelectorAll('input[data-phone-input]').forEach((input) => {
        const message = input.getAttribute('title') || 'Únicamente 10 dígitos, sin código de país';
        const check = () => {
            const value = input.value;
            input.setCustomValidity(value === '' || value.length === PHONE_DIGITS ? '' : message);
        };
        const keepDigits = () => {
            const digits = input.value.replace(/\D+/g, '');
            if (digits !== input.value) {
                input.value = digits;
            }
            check();
        };

        input.addEventListener('input', keepDigits);
        input.addEventListener('paste', (e) => {
            const pasted = (e.clipboardData || window.clipboardData)?.getData('text') ?? '';
            e.preventDefault();
            const start = input.selectionStart ?? input.value.length;
            const end = input.selectionEnd ?? input.value.length;
            const digits = pasted.replace(/\D+/g, '');
            input.value = input.value.slice(0, start) + digits + input.value.slice(end);
            const caret = start + digits.length;
            input.setSelectionRange(caret, caret);
            keepDigits();
        });
        keepDigits();
    });

    // Selector de archivo en español. El texto del botón nativo ("Choose File" / "No file
    // chosen") lo pone el navegador según SU idioma y no se puede cambiar con CSS, así que
    // cada `input.dash-input--file` se envuelve con un botón y una etiqueta propios. El input
    // real sigue en el DOM (solo oculto visualmente): conserva foco por teclado, `required`,
    // el envío del formulario y los listeners `change` de otros scripts (vista previa de
    // Personalización). Sin JS se ve el control nativo, que también funciona.
    document.querySelectorAll('input[type="file"].dash-input--file').forEach((input) => {
        if (!input.id || input.closest('.lq-file')) {
            return;
        }

        const wrapper = document.createElement('div');
        wrapper.className = 'lq-file';
        input.parentNode.insertBefore(wrapper, input);
        wrapper.appendChild(input);
        input.classList.add('lq-file-input');

        const button = document.createElement('label');
        button.className = 'lq-file-btn';
        button.htmlFor = input.id;
        button.textContent = 'Elegir archivo';

        const name = document.createElement('span');
        name.className = 'lq-file-name';
        name.setAttribute('aria-live', 'polite');

        wrapper.append(button, name);

        const paint = () => {
            const file = input.files && input.files[0];
            name.textContent = file ? file.name : 'Ningún archivo seleccionado';
            wrapper.classList.toggle('has-file', Boolean(file));
        };
        input.addEventListener('change', paint);
        paint();
    });
});