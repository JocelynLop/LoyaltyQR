<?php

namespace App\Util;

/**
 * Regla única de teléfonos (WhatsApp) del sistema, solo México: ÚNICAMENTE 10 dígitos,
 * sin código de país.
 *
 * Dos usos distintos, a propósito:
 *
 * - {@see isValid()} — al GUARDAR un teléfono (registro del cliente en `/p/{token}` y WhatsApp
 *   del negocio en el panel admin) la regla es estricta: solo números, exactamente 10. No se
 *   aceptan `+`, espacios, guiones ni paréntesis, y como son 10 dígitos exactos tampoco cabe el
 *   código de país `52`. Los campos lo impiden desde el navegador (`[data-phone-input]` en
 *   `app-base.js`) y el servidor lo vuelve a comprobar.
 *
 * - {@see normalize()} — al BUSCAR un teléfono (acceso directo `/acceso`, escáner del negocio,
 *   `CustomerRepository`) se es tolerante con lo escrito: se quitan signos y, si viene con el
 *   código de país de México (`+52 229 123 4567` o el antiguo `+52 1 229…`), se descarta, para
 *   encontrar igual el número guardado de 10 dígitos. La migración `Version20261228220000`
 *   usa esta misma función para limpiar los números guardados antes de la regla.
 *
 * El código de país solo se antepone al abrir WhatsApp (`BrandThemeService::normalizePhoneForWhatsapp`,
 * con el que configura cada negocio, `52` por defecto); en la base de datos el teléfono va sin
 * él, así un mismo número no puede quedar registrado dos veces.
 */
final class PhoneNumber
{
    /** Longitud exacta de un número nacional de México. */
    public const DIGITS = 10;

    /** Patrón de un teléfono válido para guardar (mismo que el `pattern` HTML de los campos). */
    public const PATTERN = '/^\d{10}\z/';

    /** Texto de ayuda / error que ven los usuarios en los campos de teléfono. */
    public const HINT = 'Únicamente 10 dígitos, sin código de país (ej. 2291234567).';

    /** Código de país de México que se descarta al BUSCAR, si alguien lo escribe. */
    private const MEXICO_COUNTRY_CODE = '52';

    private function __construct()
    {
    }

    /** ¿Es un teléfono que se puede guardar? Solo números y exactamente 10. */
    public static function isValid(?string $value): bool
    {
        return $value !== null && preg_match(self::PATTERN, $value) === 1;
    }

    /**
     * Para BUSCAR: devuelve el número a 10 dígitos (quitando signos y el código de país de
     * México si lo trae) o `null` si no corresponde a un teléfono de 10 dígitos.
     */
    public static function normalize(?string $raw): ?string
    {
        $digits = preg_replace('/\D+/', '', (string) $raw) ?? '';

        $length = strlen($digits);
        if ($length === self::DIGITS + 2 && str_starts_with($digits, self::MEXICO_COUNTRY_CODE)) {
            $digits = substr($digits, 2);
        } elseif ($length === self::DIGITS + 3 && str_starts_with($digits, self::MEXICO_COUNTRY_CODE . '1')) {
            $digits = substr($digits, 3);
        }

        return strlen($digits) === self::DIGITS ? $digits : null;
    }
}
