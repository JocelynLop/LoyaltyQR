/**
 * Interactividad de las pantallas del portal de clientes:
 * - `/p/{token}` (`program_portal.html.twig`): cambio entre pestañas "Registrarme" y "Ya tengo tarjeta".
 * - `/mi-tarjeta` y `/negocio/{id}/cliente`: botón mostrar/ocultar contraseña.
 * - `/tarjeta/{cardToken}` (`card.html.twig`): copiar enlace directo de la tarjeta al portapapeles.
 */
document.addEventListener('DOMContentLoaded', () => {
    // 1. Pestañas del portal del programa (Registrarme vs Ya tengo tarjeta).
    const tabs = document.querySelectorAll('.cust-tab[data-tab]');
    const panels = {
        register: document.getElementById('panelRegister'),
        lookup: document.getElementById('panelLookup'),
    };

    tabs.forEach((tab) => {
        tab.addEventListener('click', () => {
            const target = tab.dataset.tab;
            if (!target || !panels[target]) {
                return;
            }

            tabs.forEach((btn) => {
                const isSelected = btn === tab;
                btn.classList.toggle('is-active', isSelected);
                btn.setAttribute('aria-selected', isSelected ? 'true' : 'false');
            });

            Object.entries(panels).forEach(([key, panel]) => {
                if (panel) {
                    panel.classList.toggle('is-active', key === target);
                }
            });
        });
    });

    // 2. Alternancia mostrar/ocultar contraseña en formularios de acceso y registro de clientes.
    document.querySelectorAll('.js-toggle-password').forEach((toggleBtn) => {
        toggleBtn.addEventListener('click', () => {
            const targetId = toggleBtn.dataset.target;
            const input = targetId ? document.getElementById(targetId) : null;
            if (!input) {
                return;
            }
            const isHidden = input.type === 'password';
            input.type = isHidden ? 'text' : 'password';
            toggleBtn.textContent = isHidden ? 'Ocultar' : 'Ver';
        });
    });

    // 3. Copiar el enlace directo de la tarjeta con respaldo `execCommand` para navegadores sin Clipboard API.
    document.querySelectorAll('.js-copy-card-link').forEach((button) => {
        button.addEventListener('click', async () => {
            const url = button.dataset.url || window.location.href;
            const originalText = button.textContent.trim();

            try {
                await navigator.clipboard.writeText(url);
                button.textContent = '¡Enlace copiado!';
            } catch {
                const input = document.createElement('input');
                input.value = url;
                document.body.appendChild(input);
                input.select();
                document.execCommand('copy');
                input.remove();
                button.textContent = '¡Enlace copiado!';
            }

            setTimeout(() => {
                button.textContent = originalText;
            }, 1800);
        });
    });
});
