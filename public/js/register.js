/**
 * Interactividad de la vista de registro de negocio (`/register`).
 *
 * - Sincroniza en tiempo real el código hexadecimal mostrado junto al selector de color.
 * - Deshabilita el botón de envío al pulsar "Crear cuenta" para evitar registros duplicados.
 */
document.addEventListener('DOMContentLoaded', () => {
    const picker = document.getElementById('regColorPicker');
    const hexLabel = document.getElementById('regColorHex');
    const form = document.getElementById('regForm');
    const submitBtn = document.getElementById('regSubmitBtn');

    // Actualiza la etiqueta visual del color principal en formato `#RRGGBB`.
    if (picker && hexLabel) {
        hexLabel.textContent = picker.value.toUpperCase();
        picker.addEventListener('input', () => {
            hexLabel.textContent = picker.value.toUpperCase();
        });
    }

    // Evita envíos múltiples mientras Symfony crea el negocio e inicia la sesión.
    if (form && submitBtn) {
        form.addEventListener('submit', () => {
            submitBtn.disabled = true;
            submitBtn.textContent = 'Creando cuenta...';
        });
    }
});