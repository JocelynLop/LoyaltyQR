/**
 * Comportamiento interactivo de las pantallas de inicio de sesión (`/` y `/login`).
 *
 * Responsabilidades:
 * 1. Alternar entre las pestañas segmentadas "Empresa" y "Cliente" sincronizando `?tab=` en la URL.
 * 2. Mostrar/ocultar contraseñas en los botones `.js-toggle-password`.
 * 3. Bloquear el botón de envío en formularios `.js-submit-lock` para prevenir dobles envíos.
 */
document.addEventListener('DOMContentLoaded', () => {
    // 1. Control segmentado: alterna visibilidad y atributos ARIA entre Empresa y Cliente.
    const segmentButtons = document.querySelectorAll('.auth-segment-btn[data-segment]');
    const segmentPanels = document.querySelectorAll('[data-segment-panel]');

    const activateSegment = (target) => {
        segmentButtons.forEach((btn) => {
            const isSelected = btn.dataset.segment === target;
            btn.classList.toggle('is-active', isSelected);
            btn.setAttribute('aria-selected', isSelected ? 'true' : 'false');
        });

        segmentPanels.forEach((panel) => {
            const isSelected = panel.dataset.segmentPanel === target;
            panel.classList.toggle('is-active', isSelected);
            panel.hidden = !isSelected;
        });
    };

    segmentButtons.forEach((btn) => {
        btn.addEventListener('click', () => {
            const target = btn.dataset.segment;
            if (!target) {
                return;
            }
            activateSegment(target);

            // Actualiza el parámetro ?tab= sin recargar ni ensuciar el historial del navegador.
            const url = new URL(window.location.href);
            url.searchParams.set('tab', target);
            window.history.replaceState({}, '', url.toString());
        });
    });

    // 2. Alternancia mostrar/ocultar contraseña vinculada por `data-target`.
    document.querySelectorAll('.js-toggle-password').forEach((toggleBtn) => {
        toggleBtn.addEventListener('click', () => {
            const targetId = toggleBtn.dataset.target;
            const passInput = targetId ? document.getElementById(targetId) : null;
            if (!passInput) {
                return;
            }
            const isHidden = passInput.type === 'password';
            passInput.type = isHidden ? 'text' : 'password';
            toggleBtn.textContent = isHidden ? 'Ocultar' : 'Ver';
        });
    });

    // 3. Bloqueo de doble envío al mandar cualquier formulario de login.
    document.querySelectorAll('.js-submit-lock').forEach((form) => {
        form.addEventListener('submit', () => {
            const submitBtn = form.querySelector('button[type="submit"]');
            if (submitBtn) {
                submitBtn.disabled = true;
                const loadingText = submitBtn.dataset.loadingText || 'Ingresando...';
                submitBtn.textContent = loadingText;
            }
        });
    });
});
