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
});