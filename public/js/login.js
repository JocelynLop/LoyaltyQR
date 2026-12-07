/**
 * Comportamiento interactivo de las pantallas de inicio de sesión (`/` y `/login`).
 *
 * Responsabilidades:
 * 1. Mostrar/ocultar contraseñas en los botones `.js-toggle-password`.
 * 2. Bloquear el botón de envío en formularios `.js-submit-lock` para prevenir dobles envíos.
 */
document.addEventListener('DOMContentLoaded', () => {
    // 1. Alternancia mostrar/ocultar contraseña vinculada por `data-target`.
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

    // 2. Bloqueo de doble envío al mandar cualquier formulario de login.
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
