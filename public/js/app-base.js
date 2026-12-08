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

    // Toggle de modo oscuro: cualquier checkbox con [data-theme-toggle] en cualquier
    // página sincroniza <html data-theme> y lo persiste. El script anti-flash de
    // `base.html.twig` ya puso el valor inicial antes de pintar; aquí solo reflejamos
    // ese estado en el checkbox y reaccionamos a cambios del usuario.
    const currentTheme = () => document.documentElement.getAttribute('data-theme') === 'dark' ? 'dark' : 'light';

    document.querySelectorAll('[data-theme-toggle]').forEach((input) => {
        input.checked = currentTheme() === 'dark';
        input.addEventListener('change', () => {
            const next = input.checked ? 'dark' : 'light';
            document.documentElement.setAttribute('data-theme', next);
            document.querySelectorAll('[data-theme-toggle]').forEach((other) => {
                if (other !== input) {
                    other.checked = next === 'dark';
                }
            });
            try {
                localStorage.setItem('lq-theme', next);
            } catch (e) {}
        });
    });
});