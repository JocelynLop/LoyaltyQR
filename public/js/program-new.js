/**
 * Interactividad del formulario de creación de programas (`/program/new`).
 *
 * Bloquea el botón de guardado al enviar el formulario para prevenir programas duplicados.
 */
document.addEventListener('DOMContentLoaded', () => {
    const form = document.getElementById('progForm');
    const submitBtn = document.getElementById('progSubmitBtn');

    if (form && submitBtn) {
        form.addEventListener('submit', () => {
            submitBtn.disabled = true;
            submitBtn.textContent = 'Guardando...';
        });
    }
});