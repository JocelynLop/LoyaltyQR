/**
 * Controlador de verificación de canje de premios con código aleatorio enviado por WhatsApp
 * (validez de 5 minutos).
 *
 * Opera en dos modalidades sobre la misma lógica:
 * 1. Modal compartido (`#redeemVerifyModal`, usado en Resumen `/dashboard` y ficha de cliente
 *    `/dashboard/clientes/{id}`) abierto mediante delegación de clics en `.js-open-redeem-modal`
 *    (resiste el reemplazo del DOM del polling "En vivo").
 * 2. Widgets inline (`.js-redeem-widget`, usados en Escáner QR `/dashboard/escanear` y en la
 *    barra "Modo negocio" de `/tarjeta/{cardToken}`).
 */
document.addEventListener('DOMContentLoaded', () => {
    const activeTimers = new WeakMap();

    const formatRemaining = (seconds) => {
        const clamped = Math.max(0, Math.floor(seconds));
        const mins = String(Math.floor(clamped / 60)).padStart(2, '0');
        const secs = String(clamped % 60).padStart(2, '0');
        return `${mins}:${secs}`;
    };

    const stopCountdown = (widget) => {
        const prev = activeTimers.get(widget);
        if (prev) {
            clearInterval(prev);
            activeTimers.delete(widget);
        }
    };

    const startCountdown = (widget, expiresAtTimestamp, hasValidPhone = true) => {
        stopCountdown(widget);
        const statusEl = widget.querySelector('.js-redeem-status');
        if (!statusEl || !expiresAtTimestamp) {
            return;
        }

        const renderTick = () => {
            const nowSec = Math.floor(Date.now() / 1000);
            const remaining = expiresAtTimestamp - nowSec;
            statusEl.classList.remove('is-hidden', 'is-expired');

            if (remaining <= 0) {
                statusEl.classList.add('is-expired');
                statusEl.textContent = 'El código expiró (5 minutos). Genera uno nuevo para enviarlo por WhatsApp.';
                stopCountdown(widget);
                return;
            }

            const phoneNote = hasValidPhone
                ? 'Envía el mensaje de WhatsApp y pide al cliente el código.'
                : 'El teléfono del cliente no es válido para WhatsApp.';
            statusEl.textContent = `Código activo · vence en ${formatRemaining(remaining)}. ${phoneNote}`;
        };

        renderTick();
        const intervalId = setInterval(renderTick, 1000);
        activeTimers.set(widget, intervalId);
    };

    const showError = (widget, message) => {
        const errEl = widget.querySelector('.js-redeem-error');
        if (!errEl) {
            return;
        }
        if (!message) {
            errEl.textContent = '';
            errEl.classList.add('is-hidden');
            return;
        }
        errEl.textContent = message;
        errEl.classList.remove('is-hidden');
    };

    const handleGenerateClick = async (button) => {
        const widget = button.closest('.js-redeem-widget');
        if (!widget) {
            return;
        }

        const generateUrl = button.dataset.generateUrl || '';
        const csrfToken = button.dataset.csrfToken || '';
        if (!generateUrl || !csrfToken) {
            return;
        }

        showError(widget, '');
        const originalText = button.dataset.originalText || button.textContent.trim();
        button.dataset.originalText = originalText;
        button.disabled = true;
        button.textContent = 'Generando código…';

        try {
            const body = new URLSearchParams();
            body.set('_token', csrfToken);

            const res = await fetch(generateUrl, {
                method: 'POST',
                headers: {
                    'Content-Type': 'application/x-www-form-urlencoded',
                    'Accept': 'application/json',
                    'X-Requested-With': 'XMLHttpRequest',
                },
                body: body.toString(),
            });

            const data = await res.json().catch(() => null);
            if (!res.ok || !data || !data.ok) {
                showError(widget, (data && data.error) || 'No se pudo generar el código. Intenta nuevamente.');
                return;
            }

            if (data.rewardToken) {
                const rtInput = widget.querySelector('.js-redeem-reward-token');
                if (rtInput) {
                    rtInput.value = data.rewardToken;
                }
            }

            const waLink = widget.querySelector('.js-redeem-wa-link');
            if (waLink) {
                if (data.whatsappUrl) {
                    waLink.href = data.whatsappUrl;
                    waLink.classList.remove('is-hidden');
                } else {
                    waLink.href = '#';
                    waLink.classList.add('is-hidden');
                }
            }

            startCountdown(widget, Number(data.expiresAtTimestamp || 0), Boolean(data.hasValidPhone));

            if (data.whatsappUrl) {
                window.open(data.whatsappUrl, '_blank', 'noopener,noreferrer');
            } else {
                showError(widget, 'El teléfono registrado del cliente no tiene un formato válido para abrir WhatsApp.');
            }

            const codeInput = widget.querySelector('.js-redeem-code-input');
            if (codeInput) {
                codeInput.value = '';
                codeInput.focus();
            }

            button.textContent = 'Generar nuevo código (WhatsApp)';
        } catch {
            showError(widget, 'Error de conexión al generar el código. Intenta nuevamente.');
            button.textContent = originalText;
        } finally {
            button.disabled = false;
        }
    };

    // Delegación para botones "Generar código y enviar por WhatsApp" (tanto modal como inline).
    document.addEventListener('click', (event) => {
        const generateBtn = event.target.closest('.js-generate-redeem-code');
        if (generateBtn) {
            event.preventDefault();
            handleGenerateClick(generateBtn);
        }
    });

    // Inicializa widgets inline que ya tengan un código activo vigente al cargar la página.
    document.querySelectorAll('.js-redeem-widget[data-active-expires-ts]').forEach((widget) => {
        const ts = Number(widget.dataset.activeExpiresTs || 0);
        if (ts > Math.floor(Date.now() / 1000)) {
            startCountdown(widget, ts, true);
        }
    });

    // Modal compartido (`#redeemVerifyModal`).
    const modal = document.getElementById('redeemVerifyModal');
    const modalWidget = document.getElementById('redeemModalWidget');
    if (modal && modalWidget) {
        const closeModal = () => {
            modal.classList.add('is-hidden');
            document.body.classList.remove('is-modal-open');
            stopCountdown(modalWidget);
        };

        modal.querySelectorAll('[data-close-redeem-modal]').forEach((el) => {
            el.addEventListener('click', closeModal);
        });

        document.addEventListener('keydown', (event) => {
            if (event.key === 'Escape' && !modal.classList.contains('is-hidden')) {
                closeModal();
            }
        });

        document.addEventListener('click', (event) => {
            const trigger = event.target.closest('.js-open-redeem-modal');
            if (!trigger) {
                return;
            }
            event.preventDefault();

            const customerEl = modalWidget.querySelector('[data-redeem-customer]');
            const phoneEl = modalWidget.querySelector('[data-redeem-phone]');
            const rewardEl = modalWidget.querySelector('[data-redeem-reward]');
            const generateBtn = modalWidget.querySelector('.js-generate-redeem-code');
            const waLink = modalWidget.querySelector('.js-redeem-wa-link');
            const statusEl = modalWidget.querySelector('.js-redeem-status');
            const form = modalWidget.querySelector('.js-redeem-confirm-form');
            const csrfInput = modalWidget.querySelector('.js-redeem-csrf');
            const rewardTokenInput = modalWidget.querySelector('.js-redeem-reward-token');
            const redirectInput = modalWidget.querySelector('.js-redeem-redirect-to');
            const codeInput = modalWidget.querySelector('.js-redeem-code-input');

            if (customerEl) {
                customerEl.textContent = trigger.dataset.customerName || '—';
            }
            if (phoneEl) {
                phoneEl.textContent = trigger.dataset.customerPhone || 'Sin teléfono';
            }
            if (rewardEl) {
                const prog = trigger.dataset.programTitle || '';
                const desc = trigger.dataset.rewardDesc || '';
                rewardEl.textContent = prog && desc ? `${prog} — ${desc}` : (desc || prog || '—');
            }
            if (generateBtn) {
                generateBtn.dataset.generateUrl = trigger.dataset.generateUrl || '';
                generateBtn.dataset.csrfToken = trigger.dataset.csrfToken || '';
                generateBtn.textContent = 'Generar código y enviar por WhatsApp';
                generateBtn.dataset.originalText = 'Generar código y enviar por WhatsApp';
            }
            if (form) {
                form.action = trigger.dataset.redeemUrl || '';
            }
            if (csrfInput) {
                csrfInput.value = trigger.dataset.csrfToken || '';
            }
            if (rewardTokenInput) {
                rewardTokenInput.value = trigger.dataset.rewardToken || '';
            }
            if (redirectInput) {
                redirectInput.value = trigger.dataset.redirectTo || '';
            }
            if (codeInput) {
                codeInput.value = '';
            }
            if (waLink) {
                waLink.href = '#';
                waLink.classList.add('is-hidden');
            }

            showError(modalWidget, '');
            stopCountdown(modalWidget);

            const activeExpiresTs = Number(trigger.dataset.activeExpiresTs || 0);
            if (activeExpiresTs > Math.floor(Date.now() / 1000)) {
                startCountdown(modalWidget, activeExpiresTs, true);
            } else if (statusEl) {
                statusEl.textContent = '';
                statusEl.classList.add('is-hidden');
                statusEl.classList.remove('is-expired');
            }

            modal.classList.remove('is-hidden');
            document.body.classList.add('is-modal-open');
        });
    }
});
