<?php

namespace App\Service;

use App\Entity\Business;
use App\Entity\LoyaltyCard;

/**
 * Servicio central de personalización de marca y mensajería de WhatsApp.
 *
 * Responsabilidades principales:
 * - Definir catálogos oficiales permitidos: estilos de tarjeta, iconos SVG de sellos,
 *   formas de casillas y paletas de colores predefinidas.
 * - Generar SVG seguro para los sellos completados.
 * - Interpolar variables dinámicas en la plantilla de recordatorio de WhatsApp
 *   (`{cliente}`, `{negocio}`, `{programa}`, `{sellos}`, `{meta}`, `{faltan}`, `{premio}`).
 * - Normalizar números telefónicos con lada/código de país y construir enlaces `https://wa.me/...`.
 * - Validar colores hexadecimales `#rrggbb`.
 */
class BrandThemeService
{
    /** Plantilla de WhatsApp utilizada cuando el negocio no ha configurado una propia. */
    public const DEFAULT_WHATSAPP_TEMPLATE = '¡Hola {cliente}! Hace tiempo que no te vemos en {negocio}. Tienes {sellos} de {meta} sellos en tu tarjeta "{programa}". ¡Visítanos pronto para ganar: {premio}!';

    /** Plantilla predeterminada de WhatsApp para enviar el código de canje (validez 5 minutos). */
    public const DEFAULT_REDEEM_WHATSAPP_TEMPLATE = '¡Hola {cliente}! Tu código de verificación para canjear tu premio "{premio}" en {negocio} es: *{codigo}*. Este código tiene validez de 5 minutos.';

    /**
     * Catálogo de estilos visuales disponibles para el banner y la tarjeta digital.
     *
     * @var array<string, array{label: string, description: string}>
     */
    public const CARD_STYLES = [
        'gradient' => [
            'label' => 'Degradado Clásico',
            'description' => 'Fondo con degradado suave entre color principal y secundario.',
        ],
        'dark' => [
            'label' => 'Elegante Oscuro',
            'description' => 'Base oscura tipo VIP con acentos brillantes de tu marca.',
        ],
        'light' => [
            'label' => 'Minimalista Claro',
            'description' => 'Diseño limpio sobre blanco con borde superior de marca.',
        ],
        'pattern' => [
            'label' => 'Patrón Geométrico',
            'description' => 'Degradado con textura sutil de puntos y brillo moderno.',
        ],
        'vibrant' => [
            'label' => 'Duotono Vibrante',
            'description' => 'Transición diagonal intensa con alto contraste visual.',
        ],
        'photo' => [
            'label' => 'Franja de Fotos',
            'description' => 'Tu foto de producto de fondo, con los sellos superpuestos encima.',
        ],
    ];

    /** @var array<string, array{label: string, svgInner: string}> */
    public const STAMP_ICONS = [
        'check' => [
            'label' => 'Palomita',
            'svgInner' => '<path d="M20 6L9 17l-5-5" fill="none" stroke="currentColor" stroke-width="2.6" stroke-linecap="round" stroke-linejoin="round"/>',
        ],
        'star' => [
            'label' => 'Estrella',
            'svgInner' => '<path d="M12 3l2.9 5.9 6.5.9-4.7 4.6 1.1 6.5L12 17.8 6.2 20.9l1.1-6.5L2.6 9.8l6.5-.9L12 3z" fill="currentColor"/>',
        ],
        'coffee' => [
            'label' => 'Café',
            'svgInner' => '<path d="M17 8h1a4 4 0 1 1 0 8h-1M3 8h14v9a4 4 0 0 1-4 4H7a4 4 0 0 1-4-4V8zm3-4v2m4-2v2m4-2v2" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"/>',
        ],
        'heart' => [
            'label' => 'Corazón',
            'svgInner' => '<path d="M12 20.5s-7.5-4.7-9.5-9A5.4 5.4 0 0 1 12 6a5.4 5.4 0 0 1 9.5 5.5c-2 4.3-9.5 9-9.5 9z" fill="currentColor"/>',
        ],
        'fire' => [
            'label' => 'Fuego',
            'svgInner' => '<path d="M12.5 2.5c.8 3.2-1.5 4.8-2.2 6.8-.5 1.4.2 2.8 1.3 3.4-.3-1.4.6-2.8 2-3.5 2 1.6 3.9 4 3.9 6.8a5.5 5.5 0 1 1-11 0c0-3.3 2.5-6.2 6-13.5z" fill="currentColor"/>',
        ],
        'crown' => [
            'label' => 'Corona',
            'svgInner' => '<path d="M3 18h18l-1.5-10-4.5 4-3-6-3 6-4.5-4L3 18zm1 3h16" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"/>',
        ],
        'gift' => [
            'label' => 'Regalo',
            'svgInner' => '<path d="M20 12v9H4v-9m18-4H2v4h20V8zM12 21V8m0 0H8.5a2.5 2.5 0 1 1 0-5C11 3 12 8 12 8zm0 0h3.5a2.5 2.5 0 1 0 0-5C13 3 12 8 12 8z" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"/>',
        ],
        'sparkle' => [
            'label' => 'Destello',
            'svgInner' => '<path d="M12 2l2.2 6.8L21 11l-6.8 2.2L12 20l-2.2-6.8L3 11l6.8-2.2L12 2z" fill="currentColor"/>',
        ],
        'pizza' => [
            'label' => 'Comida',
            'svgInner' => '<path d="M12 3L3 19c5.6 2.5 12.4 2.5 18 0L12 3zm-1.5 9.5a1 1 0 1 1 0-2 1 1 0 0 1 0 2zm3.5 3a1 1 0 1 1 0-2 1 1 0 0 1 0 2z" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"/>',
        ],
        'scissors' => [
            'label' => 'Estética',
            'svgInner' => '<circle cx="6" cy="6" r="3" fill="none" stroke="currentColor" stroke-width="2"/><circle cx="6" cy="18" r="3" fill="none" stroke="currentColor" stroke-width="2"/><path d="M20 4L8.12 15.88M14.47 14.48L20 20M8.12 8.12L12 12" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round"/>',
        ],
    ];

    /** @var array<string, string> */
    public const STAMP_SHAPES = [
        'circle' => 'Circular',
        'rounded' => 'Redondeado',
        'square' => 'Cuadrado',
        'pill' => 'Cápsula',
    ];

    /** @var list<array{label: string, primary: string, secondary: string}> */
    public const COLOR_PRESETS = [
        ['label' => 'Azul Real', 'primary' => '#1e3a8a', 'secondary' => '#3b82f6'],
        ['label' => 'Café Espresso', 'primary' => '#6b3e26', 'secondary' => '#c27d48'],
        ['label' => 'Verde Esmeralda', 'primary' => '#065f46', 'secondary' => '#10b981'],
        ['label' => 'Rosa Studio', 'primary' => '#be185d', 'secondary' => '#f43f5e'],
        ['label' => 'Morado Berry', 'primary' => '#5b21b6', 'secondary' => '#9333ea'],
        ['label' => 'Terracota', 'primary' => '#9a3412', 'secondary' => '#f97316'],
        ['label' => 'Negro Ónix', 'primary' => '#0f172a', 'secondary' => '#475569'],
        ['label' => 'Turquesa Mar', 'primary' => '#0f766e', 'secondary' => '#06b6d4'],
    ];

    /**
     * Devuelve el marcado `<svg>` listo para incrustar en HTML correspondiente a un icono de sello.
     * Si la clave no existe en el catálogo, utiliza `'check'` (palomita) como respaldo seguro.
     */
    public function getIconSvg(string $iconKey, string $class = 'stamp-check'): string
    {
        $icon = self::STAMP_ICONS[$iconKey] ?? self::STAMP_ICONS['check'];
        $safeClass = htmlspecialchars($class, ENT_QUOTES, 'UTF-8');

        return sprintf(
            '<svg viewBox="0 0 24 24" class="%s" aria-hidden="true">%s</svg>',
            $safeClass,
            $icon['svgInner'],
        );
    }

    /**
     * Obtiene la plantilla de WhatsApp efectiva del negocio (propia o por defecto).
     */
    public function resolveEffectiveWhatsappTemplate(Business $business): string
    {
        $template = trim((string) $business->getWhatsappTemplate());

        return $template !== '' ? $template : self::DEFAULT_WHATSAPP_TEMPLATE;
    }

    /**
     * Sustituye las variables dinámicas de la plantilla de WhatsApp con los datos reales de la tarjeta.
     */
    public function formatWhatsappMessage(Business $business, LoyaltyCard $card): string
    {
        $template = $this->resolveEffectiveWhatsappTemplate($business);
        $customer = $card->getCustomer();
        $program = $card->getProgram();
        $current = $card->getCurrentStamps() ?? 0;
        $required = max(1, $program?->getRequiredStamps() ?? 1);
        $remaining = max(0, $required - $current);

        $replacements = [
            '{cliente}' => $customer?->getName() ?? 'cliente',
            '{negocio}' => $business->getBusinessName() ?? 'nuestro negocio',
            '{programa}' => $program?->getTitle() ?? 'lealtad',
            '{sellos}' => (string) $current,
            '{meta}' => (string) $required,
            '{faltan}' => (string) $remaining,
            '{premio}' => $program?->getRewardDescription() ?? 'tu recompensa',
        ];

        return strtr($template, $replacements);
    }

    /**
     * Limpia y normaliza un teléfono al formato numérico internacional requerido por `wa.me`.
     *
     * Reglas aplicadas:
     * - Elimina espacios, guiones, paréntesis y caracteres no numéricos.
     * - Quita prefijo `00` si se proporcionó marcación internacional con ceros.
     * - Descarta números con menos de 8 dígitos (devuelve `null`).
     * - Si tiene exactamente 10 dígitos sin prefijo `+`/`00`, antepone el código de país del negocio (ej. `52`).
     */
    public function normalizePhoneForWhatsapp(?string $rawPhone, string $defaultCountryCode = '52'): ?string
    {
        $raw = trim((string) $rawPhone);
        if ($raw === '') {
            return null;
        }

        $hasExplicitPlus = str_starts_with($raw, '+') || str_starts_with($raw, '00');
        $digits = preg_replace('/\D+/', '', $raw) ?? '';
        if (str_starts_with($raw, '00') && str_starts_with($digits, '00')) {
            $digits = substr($digits, 2);
        }

        if (strlen($digits) < 8) {
            return null;
        }

        $cc = preg_replace('/\D+/', '', $defaultCountryCode) ?? '';
        if (!$hasExplicitPlus && $cc !== '' && strlen($digits) === 10 && !str_starts_with($digits, $cc)) {
            $digits = $cc . $digits;
        }

        return $digits;
    }

    /**
     * Construye el payload completo para abrir WhatsApp con el mensaje prellenado del cliente.
     * Devuelve `null` si el teléfono del cliente no es válido.
     *
     * @return array{phone: string, message: string, url: string}|null
     */
    public function buildWhatsappPayload(Business $business, LoyaltyCard $card): ?array
    {
        $message = $this->formatWhatsappMessage($business, $card);
        $phone = $this->normalizePhoneForWhatsapp(
            $card->getCustomer()?->getPhone(),
            $business->getWhatsappCountryCode(),
        );

        if ($phone === null) {
            return null;
        }

        return [
            'phone' => $phone,
            'message' => $message,
            'url' => 'https://wa.me/' . $phone . '?text=' . rawurlencode($message),
        ];
    }

    /**
     * Formatea el mensaje predeterminado de WhatsApp con el código aleatorio de canje
     * (válido por 5 minutos).
     */
    public function formatRedeemCodeWhatsappMessage(Business $business, LoyaltyCard $card, string $code): string
    {
        $customer = $card->getCustomer();
        $program = $card->getProgram();

        return strtr(self::DEFAULT_REDEEM_WHATSAPP_TEMPLATE, [
            '{cliente}' => $customer?->getName() ?? 'cliente',
            '{negocio}' => $business->getBusinessName() ?? 'nuestro negocio',
            '{programa}' => $program?->getTitle() ?? 'lealtad',
            '{premio}' => $program?->getRewardDescription() ?? 'tu recompensa',
            '{codigo}' => $code,
        ]);
    }

    /**
     * Construye el payload `wa.me` para enviar el código aleatorio de canje al WhatsApp
     * registrado del cliente. Devuelve `null` si el número del cliente no es válido.
     *
     * @return array{phone: string, message: string, url: string}|null
     */
    public function buildRedeemCodeWhatsappPayload(Business $business, LoyaltyCard $card, string $code): ?array
    {
        $message = $this->formatRedeemCodeWhatsappMessage($business, $card, $code);
        $phone = $this->normalizePhoneForWhatsapp(
            $card->getCustomer()?->getPhone(),
            $business->getWhatsappCountryCode(),
        );

        if ($phone === null) {
            return null;
        }

        return [
            'phone' => $phone,
            'message' => $message,
            'url' => 'https://wa.me/' . $phone . '?text=' . rawurlencode($message),
        ];
    }

    /**
     * Valida que una cadena sea un color hexadecimal completo de 6 dígitos (`#RRGGBB`).
     */
    public function isValidHexColor(?string $color): bool
    {
        return is_string($color) && preg_match('/^#[0-9a-fA-F]{6}$/', $color) === 1;
    }

    /**
     * Resuelve qué color de texto usar sobre el degradado de marca (`--lq-brand-color` /
     * `--lq-brand-secondary`) para que siempre sea legible: blanco sobre fondos oscuros,
     * casi-negro sobre fondos claros (ej. si el negocio elige un primario/secundario blanco
     * o muy claro). Se usa tanto en la tarjeta real del cliente como en la vista previa.
     *
     * Fórmula YIQ (luminancia perceptual aproximada, 0-255): promedia primario y secundario
     * cuando ambos son válidos, igual que el degradado CSS los combina.
     *
     * Esta misma fórmula y umbral (128) están DUPLICADOS a propósito en `public/js/dashboard.js`
     * (`resolveOnBrand()`/`colorYiq()`), para que el render del servidor (tarjeta real del
     * cliente, vía `BrandExtension::lq_on_brand_color`) y la vista previa en vivo de
     * `/dashboard/personalizacion` siempre calculen el mismo color — si se cambia esta
     * fórmula aquí, hay que cambiarla también allá.
     */
    public function resolveOnBrandTextColor(?string $primaryHex, ?string $secondaryHex = null): string
    {
        $primary = $this->isValidHexColor($primaryHex) ? $primaryHex : Business::DEFAULT_PRIMARY_COLOR;
        $yiq = $this->colorYiq($primary);

        if ($this->isValidHexColor($secondaryHex)) {
            $yiq = ($yiq + $this->colorYiq($secondaryHex)) / 2;
        }

        return $yiq >= 128 ? '#0f172a' : '#ffffff';
    }

    /** Luminancia YIQ (0-255) de un color `#rrggbb` ya validado. */
    private function colorYiq(string $hex): float
    {
        $hex = ltrim($hex, '#');
        $r = (int) hexdec(substr($hex, 0, 2));
        $g = (int) hexdec(substr($hex, 2, 2));
        $b = (int) hexdec(substr($hex, 4, 2));

        return ($r * 299 + $g * 587 + $b * 114) / 1000;
    }
}
