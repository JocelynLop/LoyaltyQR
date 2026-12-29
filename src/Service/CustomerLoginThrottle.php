<?php

namespace App\Service;

use App\Util\PhoneNumber;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\RateLimiter\RateLimiterFactory;

/**
 * Freno anti-abuso del acceso de clientes sin contraseña (`/acceso` y la verificación de
 * nombre del portal del QR `/p/{token}`, que usa la misma prueba de identidad).
 *
 * Reglas (ver `config/packages/rate_limiter.yaml`):
 * - Solo cuentan los intentos FALLIDOS (nombre que no coincide o cuenta inexistente). Un
 *   acceso correcto nunca gasta intentos: así los clientes de un negocio que comparten el
 *   mismo WiFi (misma IP pública) no se bloquean entre sí al entrar.
 * - `customer_login`: 5 fallos cada 15 min por IP + teléfono/correo. Frena adivinar el
 *   nombre de una cuenta concreta sin dejar que alguien bloquee a otra persona desde otra red.
 * - `customer_login_ip`: 20 fallos cada 15 min por IP, sumando todos los teléfonos/correos.
 *   Frena recorrer números de teléfono para descubrir quién está registrado.
 */
final class CustomerLoginThrottle
{
    public function __construct(
        private readonly RateLimiterFactory $customerLoginLimiter,
        private readonly RateLimiterFactory $customerLoginIpLimiter,
    ) {
    }

    /**
     * ¿Esta IP (o esta IP con este teléfono/correo) ya agotó sus intentos fallidos?
     * Solo consulta: no gasta ningún intento.
     */
    public function isBlocked(Request $request, string $identifier): bool
    {
        return $this->customerLoginIpLimiter->create($this->ipKey($request))->consume(0)->getRemainingTokens() === 0
            || $this->customerLoginLimiter->create($this->identifierKey($request, $identifier))->consume(0)->getRemainingTokens() === 0;
    }

    /** Registra un intento fallido en ambos límites. */
    public function registerFailure(Request $request, string $identifier): void
    {
        $this->customerLoginIpLimiter->create($this->ipKey($request))->consume(1);
        $this->customerLoginLimiter->create($this->identifierKey($request, $identifier))->consume(1);
    }

    private function ipKey(Request $request): string
    {
        return (string) $request->getClientIp();
    }

    /** Un mismo teléfono escrito con o sin código de país/espacios, o un correo con mayúsculas, cuenta igual. */
    private function identifierKey(Request $request, string $identifier): string
    {
        $clean = mb_strtolower(trim($identifier));
        $normalized = str_contains($clean, '@') ? $clean : (PhoneNumber::normalize($clean) ?? $clean);

        return $this->ipKey($request) . '|' . $normalized;
    }
}
