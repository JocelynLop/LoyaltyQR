/**
 * Comportamiento interactivo de las pantallas de inicio de sesión (`/` y `/login`).
 *
 * Responsabilidades:
 * 1. Bloquear el botón de envío en formularios `.js-submit-lock` para prevenir dobles envíos.
 *
 * El mostrar/ocultar contraseña (`[data-toggle-password]`) y la validación en vivo de
 * contraseña/clave de recuperación (`[data-pw-rules]`/`data-validate-pw`) viven en
 * `app-base.js`, compartidas por todas las pantallas de acceso.
 */
document.addEventListener('DOMContentLoaded', () => {
    // Bloqueo de doble envío al mandar cualquier formulario de login.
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
