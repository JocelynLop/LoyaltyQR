/**
 * Módulo JavaScript unificado para todas las vistas del panel de negocios (`/dashboard/*`).
 *
 * Agrupa 8 comportamientos independientes (cada uno se activa solo si existen sus elementos en el DOM):
 * 1. Copiar enlace público del QR de cada programa al portapapeles.
 * 2. Sincronización visual de filtros de periodo (Por día / Por mes / Todo) en Movimientos.
 * 3. Inserción de variables dinámicas (`{cliente}`, `{sellos}`, etc.) en plantillas de WhatsApp.
 * 4. Registro en segundo plano (`fetch` con `keepalive`) de envíos de WhatsApp a inactivos.
 * 5. Vista previa interactiva en tiempo real de la tarjeta en Personalización.
 * 5b. Autoguardado (AJAX, sin botón) del formulario de Personalización.
 * 6. Escáner de códigos QR con la cámara del dispositivo usando `BarcodeDetector`.
 * 7. Actualización en vivo (polling cada 3.5 s con firma SHA-1) de KPIs y tabla de clientes.
 * 8. Búsqueda y paginación (lado cliente) de la tabla de tarjetas, re-aplicada tras cada refresco en vivo.
 */
document.addEventListener('DOMContentLoaded', () => {
    // 1. Botones "Copiar enlace" en las tarjetas de programas del dashboard.
    document.querySelectorAll('.js-copy-qr-url').forEach((button) => {
        button.addEventListener('click', async () => {
            const url = button.dataset.url || '';
            if (!url) {
                return;
            }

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

    // 2. Alterna los campos de fecha (día vs mes) según el modo elegido en `/dashboard/movimientos`.
    const movModeInputs = document.querySelectorAll('.js-mov-mode');
    if (movModeInputs.length > 0) {
        const dayField = document.querySelector('.js-mov-day-field');
        const monthField = document.querySelector('.js-mov-month-field');

        const syncMovMode = () => {
            const checked = document.querySelector('.js-mov-mode:checked');
            const mode = checked ? checked.value : 'day';
            document.querySelectorAll('.mov-mode-pill').forEach((pill) => {
                const input = pill.querySelector('.js-mov-mode');
                pill.classList.toggle('is-active', Boolean(input && input.checked));
            });
            if (dayField) {
                dayField.style.display = mode === 'day' ? '' : 'none';
            }
            if (monthField) {
                monthField.style.display = mode === 'month' ? '' : 'none';
            }
        };

        movModeInputs.forEach((input) => input.addEventListener('change', syncMovMode));
    }

    // 3. Inserta la variable clickeada exactamente en la posición del cursor dentro del textarea de WhatsApp.
    document.querySelectorAll('.js-insert-token').forEach((btn) => {
        btn.addEventListener('click', () => {
            const token = btn.dataset.token || '';
            const form = btn.closest('form');
            const textarea = form ? form.querySelector('.js-wa-template') : document.querySelector('.js-wa-template');
            if (!textarea || !token) {
                return;
            }

            const start = textarea.selectionStart ?? textarea.value.length;
            const end = textarea.selectionEnd ?? textarea.value.length;
            textarea.value = textarea.value.slice(0, start) + token + textarea.value.slice(end);
            textarea.focus();
            const pos = start + token.length;
            textarea.setSelectionRange(pos, pos);
            // Cambio programático: no dispara 'input' solo, pero el autoguardado (bloque 5b) lo necesita.
            textarea.dispatchEvent(new Event('input', { bubbles: true }));
        });
    });

    // 4. Registra en el backend (`POST /dashboard/card/{id}/whatsapp-sent`) cada clic en "Enviar WhatsApp"
    // sin interrumpir la apertura de la pestaña externa de `wa.me` (`keepalive: true`).
    document.querySelectorAll('.js-wa-send-btn').forEach((link) => {
        link.addEventListener('click', () => {
            const trackUrl = link.dataset.trackUrl;
            const token = link.dataset.trackToken;
            const cardId = link.dataset.cardId;
            if (!trackUrl || !token) {
                return;
            }

            const body = new URLSearchParams();
            body.set('_token', token);

            fetch(trackUrl, {
                method: 'POST',
                headers: { 'Content-Type': 'application/x-www-form-urlencoded' },
                body: body.toString(),
                keepalive: true,
            })
                .then((res) => (res.ok ? res.json() : null))
                .then((data) => {
                    if (data && data.ok && cardId) {
                        const label = document.querySelector(`[data-sent-label="${cardId}"]`);
                        if (label) {
                            label.textContent = `Enviado: ${data.sentAt}`;
                        }
                    }
                })
                .catch(() => {});
        });
    });

    // 5. Vista previa en vivo de la tarjeta en `/dashboard/personalizacion`:
    // refleja al instante colores, presets, nombre, subtítulo, estilo, icono SVG, forma y logo (FileReader).
    const previewStage = document.getElementById('cardPreviewStage');
    if (previewStage) {
        const primaryPicker = document.querySelector('.js-prev-primary');
        const primaryHex = document.querySelector('.js-prev-primary-hex');
        const secondaryPicker = document.querySelector('.js-prev-secondary');
        const secondaryHex = document.querySelector('.js-prev-secondary-hex');
        const nameInput = document.querySelector('.js-prev-name');
        const subtitleInput = document.querySelector('.js-prev-subtitle');
        const logoInput = document.querySelector('.js-prev-logo-input');
        const removeLogoCheckbox = document.querySelector('input[name="remove_logo"]');
        const coverInput = document.querySelector('.js-prev-cover-input');
        const removeCoverCheckbox = document.getElementById('removeCoverCheck');

        const previewHero = document.getElementById('previewHero');
        const previewBizName = document.getElementById('previewBizName');
        const previewSubtitle = document.getElementById('previewSubtitle');
        const previewAvatar = document.getElementById('previewAvatar');
        const previewLogoImg = document.getElementById('previewLogoImg');
        const previewPhotoStamps = document.getElementById('previewPhotoStamps');
        const previewStampsRow = document.getElementById('previewStampsRow');

        const isHex = (val) => /^#[0-9a-fA-F]{6}$/.test(val);

        // Misma fórmula YIQ que `BrandThemeService::resolveOnBrandTextColor()` (PHP), para que
        // la vista previa decida blanco/casi-negro exactamente igual que el servidor.
        const colorYiq = (hex) => {
            const h = hex.replace('#', '');
            const r = parseInt(h.substring(0, 2), 16);
            const g = parseInt(h.substring(2, 4), 16);
            const b = parseInt(h.substring(4, 6), 16);

            return (r * 299 + g * 587 + b * 114) / 1000;
        };

        const resolveOnBrand = (primary, secondary) => {
            let yiq = colorYiq(primary);
            if (isHex(secondary)) {
                yiq = (yiq + colorYiq(secondary)) / 2;
            }

            return yiq >= 128 ? '#0f172a' : '#ffffff';
        };

        const applyColors = (primary, secondary) => {
            if (isHex(primary)) {
                previewStage.style.setProperty('--lq-brand-color', primary);
                document.body.style.setProperty('--lq-brand-color', primary);
            }
            if (isHex(secondary)) {
                previewStage.style.setProperty('--lq-brand-secondary', secondary);
                document.body.style.setProperty('--lq-brand-secondary', secondary);
            }
            if (isHex(primary)) {
                const onBrand = resolveOnBrand(primary, secondary);
                previewStage.style.setProperty('--lq-on-brand', onBrand);
                document.body.style.setProperty('--lq-on-brand', onBrand);
            }
        };

        if (primaryPicker && primaryHex) {
            primaryPicker.addEventListener('input', () => {
                primaryHex.value = primaryPicker.value;
                applyColors(primaryPicker.value, secondaryPicker?.value || '');
            });
            primaryHex.addEventListener('input', () => {
                if (isHex(primaryHex.value)) {
                    primaryPicker.value = primaryHex.value;
                    applyColors(primaryHex.value, secondaryPicker?.value || '');
                }
            });
        }

        if (secondaryPicker && secondaryHex) {
            secondaryPicker.addEventListener('input', () => {
                secondaryHex.value = secondaryPicker.value;
                applyColors(primaryPicker?.value || '', secondaryPicker.value);
            });
            secondaryHex.addEventListener('input', () => {
                if (isHex(secondaryHex.value)) {
                    secondaryPicker.value = secondaryHex.value;
                    applyColors(primaryPicker?.value || '', secondaryHex.value);
                }
            });
        }

        document.querySelectorAll('.js-color-preset').forEach((btn) => {
            btn.addEventListener('click', () => {
                const p = btn.dataset.primary || '';
                const s = btn.dataset.secondary || '';
                if (primaryPicker && primaryHex && isHex(p)) {
                    primaryPicker.value = p;
                    primaryHex.value = p;
                }
                if (secondaryPicker && secondaryHex && isHex(s)) {
                    secondaryPicker.value = s;
                    secondaryHex.value = s;
                }
                applyColors(p, s);
                // Cambio programático: dispara 'input' para que el autoguardado (bloque 5b) lo detecte.
                primaryHex?.dispatchEvent(new Event('input', { bubbles: true }));
                secondaryHex?.dispatchEvent(new Event('input', { bubbles: true }));
            });
        });

        if (nameInput && previewBizName && previewAvatar) {
            nameInput.addEventListener('input', () => {
                const val = nameInput.value.trim() || 'Mi Negocio';
                previewBizName.textContent = val;
                previewAvatar.textContent = val.slice(0, 2).toUpperCase();
            });
        }

        if (subtitleInput && previewSubtitle) {
            subtitleInput.addEventListener('input', () => {
                previewSubtitle.textContent = subtitleInput.value.trim() || 'Tarjeta digital';
            });
        }

        document.querySelectorAll('.js-prev-card-style').forEach((radio) => {
            radio.addEventListener('change', () => {
                if (!previewHero || !radio.checked) {
                    return;
                }
                previewHero.className = `loyalty-hero loyalty-hero--${radio.value}`;
            });
        });

        // El icono de sello se refleja en dos lugares posibles: la franja de fotos (estilo
        // "photo") y la franja mini de sellos (los otros 5 estilos) — CSS decide cuál de las
        // dos está visible según `previewHero`, así que aquí simplemente actualizamos ambas.
        document.querySelectorAll('.js-prev-stamp-icon').forEach((radio) => {
            radio.addEventListener('change', () => {
                if (!radio.checked) {
                    return;
                }
                const svg = radio.dataset.svg || '';
                previewPhotoStamps?.querySelectorAll('.loyalty-photo-stamp.is-filled').forEach((slot) => {
                    slot.innerHTML = svg;
                });
                previewStampsRow?.querySelectorAll('.stamp-slot.is-filled').forEach((slot) => {
                    slot.innerHTML = svg;
                });
            });
        });

        document.querySelectorAll('.js-prev-stamp-shape').forEach((radio) => {
            radio.addEventListener('change', () => {
                if (!previewStampsRow || !radio.checked) {
                    return;
                }
                const shape = radio.value;
                previewStampsRow.querySelectorAll('.stamp-slot').forEach((slot) => {
                    slot.classList.remove('stamp-slot--circle', 'stamp-slot--rounded', 'stamp-slot--square', 'stamp-slot--pill');
                    slot.classList.add(`stamp-slot--${shape}`);
                });
            });
        });

        if (logoInput && previewLogoImg && previewAvatar) {
            logoInput.addEventListener('change', () => {
                const file = logoInput.files && logoInput.files[0];
                if (!file) {
                    return;
                }
                const reader = new FileReader();
                reader.onload = (e) => {
                    previewLogoImg.src = String(e.target?.result || '');
                    previewLogoImg.classList.remove('is-hidden');
                    previewAvatar.classList.add('is-hidden');
                    if (removeLogoCheckbox) {
                        removeLogoCheckbox.checked = false;
                    }
                };
                reader.readAsDataURL(file);
            });
        }

        if (removeLogoCheckbox && previewLogoImg && previewAvatar) {
            removeLogoCheckbox.addEventListener('change', () => {
                if (removeLogoCheckbox.checked) {
                    previewLogoImg.classList.add('is-hidden');
                    previewAvatar.classList.remove('is-hidden');
                } else if (previewLogoImg.getAttribute('src')) {
                    previewLogoImg.classList.remove('is-hidden');
                    previewAvatar.classList.add('is-hidden');
                }
            });
        }

        // Foto de portada del estilo "Franja de Fotos": actualiza la variable CSS que lee
        // `.loyalty-hero-photoband` (ver `public/css/customer-portal.css`) al elegir un archivo.
        // Además, selecciona automáticamente el estilo "photo": si no, el negocio sube la foto
        // y no ve ningún cambio porque la franja sigue oculta bajo el estilo anterior.
        if (coverInput && previewHero) {
            coverInput.addEventListener('change', () => {
                const file = coverInput.files && coverInput.files[0];
                if (!file) {
                    return;
                }
                const reader = new FileReader();
                reader.onload = (e) => {
                    const dataUrl = String(e.target?.result || '');
                    previewHero.style.setProperty('--lq-cover-image', `url('${dataUrl}')`);
                    if (removeCoverCheckbox) {
                        removeCoverCheckbox.checked = false;
                    }
                    const photoStyleRadio = document.querySelector('.js-prev-card-style[value="photo"]');
                    if (photoStyleRadio && !photoStyleRadio.checked) {
                        photoStyleRadio.checked = true;
                        photoStyleRadio.dispatchEvent(new Event('change', { bubbles: true }));
                    }
                };
                reader.readAsDataURL(file);
            });
        }

        if (removeCoverCheckbox && previewHero) {
            removeCoverCheckbox.addEventListener('change', () => {
                if (removeCoverCheckbox.checked) {
                    previewHero.style.setProperty('--lq-cover-image', 'none');
                }
            });
        }
    }

    // 5b. Autoguardado del formulario de Personalización (`/dashboard/personalizacion`): cada
    // cambio dispara un envío AJAX con debounce de 700 ms; archivos, radios y checkboxes se
    // envían de inmediato. Reemplaza el botón "Guardar" para evitar que el negocio pierda de vista
    // su tarjeta mientras ajusta la configuración (ver `BusinessDashboardController::customization`).
    const customForm = document.getElementById('customForm');
    if (customForm) {
        const saveStatusEl = document.getElementById('customSaveStatus');
        let saveTimer = null;
        let saveAbortController = null;

        const setSaveStatus = (text, state) => {
            if (!saveStatusEl) {
                return;
            }
            saveStatusEl.textContent = text;
            saveStatusEl.className = `custom-save-status${state ? ` custom-save-status--${state}` : ''}`;
        };

        const submitForSave = () => {
            if (saveAbortController) {
                saveAbortController.abort();
            }
            const controller = new AbortController();
            saveAbortController = controller;
            setSaveStatus('Guardando…', 'saving');

            fetch(customForm.action || window.location.href, {
                method: 'POST',
                body: new FormData(customForm),
                headers: { 'X-Requested-With': 'XMLHttpRequest' },
                signal: controller.signal,
            })
                .then((res) => res.json().catch(() => null).then((data) => ({ ok: res.ok, data })))
                .then(({ ok, data }) => {
                    if (ok && data && data.ok) {
                        setSaveStatus('Guardado ✓', 'saved');
                    } else {
                        setSaveStatus((data && data.error) || 'No se pudo guardar', 'error');
                    }
                })
                .catch((err) => {
                    if (err && err.name === 'AbortError') {
                        return;
                    }
                    setSaveStatus('No se pudo guardar', 'error');
                });
        };

        const scheduleSave = (immediate) => {
            if (saveTimer) {
                clearTimeout(saveTimer);
            }
            setSaveStatus('Editando…', 'pending');
            saveTimer = setTimeout(submitForSave, immediate ? 0 : 700);
        };

        customForm.addEventListener('input', () => scheduleSave(false));
        customForm.addEventListener('change', (e) => {
            const target = e.target;
            const immediate = Boolean(target && (target.type === 'file' || target.type === 'checkbox' || target.type === 'radio'));
            scheduleSave(immediate);
        });
        customForm.addEventListener('submit', (e) => {
            e.preventDefault();
            scheduleSave(true);
        });
    }

    // 6. Escáner QR con cámara integrada en `/dashboard/escanear` usando la API nativa `BarcodeDetector`.
    // Consulta fotogramas cada 350 ms; al leer un QR, detiene la cámara y envía automáticamente el formulario.
    const startCameraBtn = document.getElementById('startCameraScanBtn');
    const stopCameraBtn = document.getElementById('stopCameraScanBtn');
    const scanVideo = document.getElementById('scanVideo');
    const scanCodeInput = document.getElementById('scanCodeInput');
    const scanLookupForm = document.getElementById('scanLookupForm');
    const cameraHint = document.getElementById('cameraScanHint');

    if (startCameraBtn && stopCameraBtn && scanVideo) {
        let mediaStream = null;
        let scanTimer = null;

        const stopStream = () => {
            if (scanTimer) {
                clearInterval(scanTimer);
                scanTimer = null;
            }
            if (mediaStream) {
                mediaStream.getTracks().forEach((track) => track.stop());
                mediaStream = null;
            }
            scanVideo.srcObject = null;
            scanVideo.classList.add('is-hidden');
            startCameraBtn.classList.remove('is-hidden');
            stopCameraBtn.classList.add('is-hidden');
        };

        startCameraBtn.addEventListener('click', async () => {
            if (!('BarcodeDetector' in window) || !navigator.mediaDevices?.getUserMedia) {
                if (cameraHint) {
                    cameraHint.textContent = 'Tu navegador no soporta detección QR integrada. Usa la cámara nativa del teléfono o pega el código arriba.';
                }
                return;
            }

            try {
                const detector = new window.BarcodeDetector({ formats: ['qr_code'] });
                mediaStream = await navigator.mediaDevices.getUserMedia({
                    video: { facingMode: { ideal: 'environment' } },
                });
                scanVideo.classList.remove('is-hidden');
                scanVideo.srcObject = mediaStream;
                await scanVideo.play();
                startCameraBtn.classList.add('is-hidden');
                stopCameraBtn.classList.remove('is-hidden');

                scanTimer = setInterval(async () => {
                    try {
                        const codes = await detector.detect(scanVideo);
                        if (codes && codes.length > 0 && codes[0].rawValue) {
                            const raw = codes[0].rawValue;
                            stopStream();
                            if (scanCodeInput && scanLookupForm) {
                                scanCodeInput.value = raw;
                                scanLookupForm.submit();
                            }
                        }
                    } catch {
                        // Ignore frame decode errors while scanning
                    }
                }, 350);
            } catch {
                stopStream();
                if (cameraHint) {
                    cameraHint.textContent = 'No se pudo acceder a la cámara. Verifica permisos o ingresa el código manualmente.';
                }
            }
        });

        stopCameraBtn.addEventListener('click', stopStream);
        window.addEventListener('pagehide', stopStream);
    }

    // 7 + 8. Tabla "Tarjetas de Clientes": búsqueda, paginación y auto-actualización "En vivo".
    //
    // Desde 2026-12-27 la búsqueda y la paginación se resuelven en el SERVIDOR (antes se
    // renderizaban todas las tarjetas del negocio y se filtraban aquí, lo que no escalaba con
    // miles de clientes). El mismo endpoint `/dashboard/live-data` atiende las tres cosas:
    // - `?q=`     texto buscado (nombre, correo, teléfono o programa), con debounce de 300 ms.
    // - `?page=`  página visible (10 tarjetas por página, más recientes primero).
    // - `?since=` firma de lo que ya se muestra: el polling (cada 3.5 s, solo con la pestaña
    //   visible) recibe `changed: false` si nada cambió y no re-renderiza.
    // Solo se resaltan con `.is-new-row` las tarjetas nuevas que llegan por el polling, no las
    // que aparecen por buscar o cambiar de página.
    const liveSection = document.getElementById('dashCardsLiveSection');
    const liveContainer = document.getElementById('dashCardsLiveContainer');
    const liveCountEl = document.getElementById('dashCardsCount');
    const paginationEl = document.getElementById('dashCardsPagination');
    const searchCountEl = document.getElementById('dashCardsSearchCount');
    const cardsSearchInput = document.getElementById('dashCardsSearch');

    if (liveSection && liveContainer) {
        const liveUrl = liveSection.dataset.liveUrl || '';
        let currentSignature = liveSection.dataset.liveSignature || '';
        let pagination = {
            page: Number(liveSection.dataset.page || 1),
            totalPages: Number(liveSection.dataset.totalPages || 1),
            matched: Number(liveSection.dataset.matched || 0),
            perPage: Number(liveSection.dataset.perPage || 10),
        };
        // La búsqueda inicial viene del servidor (`/dashboard?q=...` rellena el input), para que
        // al volver de "+1 Sello" o de un canje se conserve lo que el negocio estaba buscando.
        let cardsSearchQuery = cardsSearchInput ? cardsSearchInput.value : '';
        let requestedPage = pagination.page;
        let isPolling = false;
        let requestSeq = 0;
        let pollTimer = null;
        let searchDebounce = null;

        const collectExistingCardIds = () => {
            const ids = new Set();
            liveContainer.querySelectorAll('tr[data-card-id]').forEach((row) => {
                if (row.dataset.cardId) {
                    ids.add(row.dataset.cardId);
                }
            });
            return ids;
        };

        const updateLiveStats = (stats) => {
            if (!stats || typeof stats !== 'object') {
                return;
            }
            Object.entries(stats).forEach(([key, value]) => {
                const el = document.querySelector(`[data-live-stat="${key}"]`);
                if (el) {
                    el.textContent = String(value);
                }
            });
            if (liveCountEl && typeof stats.cards !== 'undefined') {
                liveCountEl.textContent = String(stats.cards);
            }
        };

        const renderPagination = () => {
            const { page, totalPages, matched, perPage } = pagination;

            if (searchCountEl) {
                if (matched === 0) {
                    searchCountEl.textContent = cardsSearchQuery.trim() !== ''
                        ? 'No se encontraron clientes con ese criterio.'
                        : '';
                } else {
                    const rangeStart = (page - 1) * perPage + 1;
                    const rangeEnd = Math.min(page * perPage, matched);
                    searchCountEl.textContent = `Mostrando ${rangeStart}–${rangeEnd} de ${matched}`;
                }
            }

            if (!paginationEl) {
                return;
            }
            if (totalPages <= 1) {
                paginationEl.innerHTML = '';
                return;
            }
            paginationEl.innerHTML = `
                <button type="button" class="dash-mini-btn dash-mini-btn--ghost" id="dashCardsPrevBtn" ${page <= 1 ? 'disabled' : ''}>← Anterior</button>
                <span class="dash-pagination-label">Página ${page} de ${totalPages}</span>
                <button type="button" class="dash-mini-btn dash-mini-btn--ghost" id="dashCardsNextBtn" ${page >= totalPages ? 'disabled' : ''}>Siguiente →</button>
            `;
            document.getElementById('dashCardsPrevBtn')?.addEventListener('click', () => {
                goToPage(Math.max(1, page - 1));
            });
            document.getElementById('dashCardsNextBtn')?.addEventListener('click', () => {
                goToPage(Math.min(totalPages, page + 1));
            });
        };

        /**
         * Refleja la búsqueda y la página visibles en la barra de direcciones (`?q=&page=`) sin
         * recargar ni crear entradas en el historial. Así recargar la página, o volver tras
         * "+1 Sello"/canje (que regresan a `/dashboard?q=&page=`), deja al negocio donde estaba.
         */
        const syncAddressBar = () => {
            const url = new URL(window.location.href);
            const query = cardsSearchQuery.trim();
            if (query !== '') {
                url.searchParams.set('q', query);
            } else {
                url.searchParams.delete('q');
            }
            if (pagination.page > 1) {
                url.searchParams.set('page', String(pagination.page));
            } else {
                url.searchParams.delete('page');
            }
            window.history.replaceState(window.history.state, '', url.toString());
        };

        /**
         * Pide al servidor la página/búsqueda vigente.
         * `navigation = true` (buscar o cambiar de página) siempre re-renderiza y no resalta filas;
         * el polling (`navigation = false`) manda `since` y solo actualiza si algo cambió.
         */
        const fetchLiveDashboard = async (navigation = false) => {
            if (!liveUrl) {
                return;
            }
            if (!navigation && (isPolling || document.hidden)) {
                return;
            }

            const seq = ++requestSeq;
            if (!navigation) {
                isPolling = true;
            }
            try {
                const params = new URLSearchParams();
                params.set('page', String(requestedPage));
                if (cardsSearchQuery.trim() !== '') {
                    params.set('q', cardsSearchQuery.trim());
                }
                if (!navigation) {
                    params.set('since', currentSignature);
                }
                const sep = liveUrl.includes('?') ? '&' : '?';
                const response = await fetch(`${liveUrl}${sep}${params.toString()}`, {
                    method: 'GET',
                    headers: {
                        'Accept': 'application/json',
                        'X-Requested-With': 'XMLHttpRequest',
                    },
                    cache: 'no-store',
                });

                if (!response.ok || response.redirected) {
                    if (response.status === 401 || response.status === 403 || response.redirected) {
                        if (pollTimer) {
                            clearInterval(pollTimer);
                            pollTimer = null;
                        }
                    }
                    // La sesión terminó a mitad del polling (expiró, o el admin suspendió el negocio
                    // y `BusinessAccessSubscriber` lo mandó a `/negocio/suspendido`): se sigue esa
                    // redirección con la página completa. Antes se ignoraba y el negocio, en su
                    // siguiente clic, caía en `/login` sin ver el aviso de suspensión.
                    if (response.redirected && response.url) {
                        window.location.assign(response.url);
                    }
                    return;
                }

                const contentType = response.headers.get('content-type') || '';
                if (!contentType.includes('application/json')) {
                    return;
                }

                const data = await response.json();
                // Una respuesta vieja (el usuario ya buscó otra cosa o cambió de página) se descarta.
                if (!data || !data.ok || seq !== requestSeq) {
                    return;
                }

                if (data.changed && typeof data.cardsHtml === 'string') {
                    const previousIds = navigation ? new Set() : collectExistingCardIds();
                    liveContainer.innerHTML = data.cardsHtml;
                    currentSignature = data.signature || currentSignature;
                    liveSection.dataset.liveSignature = currentSignature;
                    updateLiveStats(data.stats);

                    if (data.pagination) {
                        pagination = {
                            page: Number(data.pagination.page || 1),
                            totalPages: Number(data.pagination.totalPages || 1),
                            matched: Number(data.pagination.matched || 0),
                            perPage: Number(data.pagination.perPage || pagination.perPage),
                        };
                        requestedPage = pagination.page;
                    }
                    renderPagination();
                    if (navigation) {
                        syncAddressBar();
                    }

                    if (previousIds.size > 0) {
                        liveContainer.querySelectorAll('tr[data-card-id]').forEach((row) => {
                            if (row.dataset.cardId && !previousIds.has(row.dataset.cardId)) {
                                row.classList.add('is-new-row');
                            }
                        });
                    }
                }
            } catch {
                // Ignore transient network errors and retry on next interval
            } finally {
                if (!navigation) {
                    isPolling = false;
                }
            }
        };

        const goToPage = (page) => {
            requestedPage = page;
            fetchLiveDashboard(true);
        };

        if (cardsSearchInput) {
            cardsSearchInput.addEventListener('input', () => {
                clearTimeout(searchDebounce);
                searchDebounce = setTimeout(() => {
                    cardsSearchQuery = cardsSearchInput.value;
                    requestedPage = 1;
                    fetchLiveDashboard(true);
                }, 300);
            });
        }

        renderPagination();
        pollTimer = setInterval(() => fetchLiveDashboard(false), 3500);

        document.addEventListener('visibilitychange', () => {
            if (!document.hidden) {
                fetchLiveDashboard(false);
            }
        });

        window.addEventListener('focus', () => {
            fetchLiveDashboard(false);
        });
    }
});
