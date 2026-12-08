<?php

namespace App\Security;

use App\Service\CustomerDeviceService;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Security\Core\Authentication\Token\TokenInterface;
use Symfony\Component\Security\Core\Exception\AuthenticationException;
use Symfony\Component\Security\Core\Exception\CustomUserMessageAuthenticationException;
use Symfony\Component\Security\Http\Authenticator\AbstractAuthenticator;
use Symfony\Component\Security\Http\Authenticator\Passport\Badge\UserBadge;
use Symfony\Component\Security\Http\Authenticator\Passport\Passport;
use Symfony\Component\Security\Http\Authenticator\Passport\SelfValidatingPassport;

/**
 * Autentica silenciosamente a un `Customer` a partir de la cookie de "dispositivo
 * recordado" (`CustomerDeviceService::COOKIE_NAME`), sin formulario ni contraseña.
 *
 * Es la vía normal de acceso del cliente una vez instalada la PWA: tras registrarse o
 * vincularse una sola vez, vuelve a entrar sin ver ninguna pantalla de login. Si la
 * cookie falta, expiró o no corresponde a ningún dispositivo válido, simplemente no
 * autentica (no bloquea la petición): el visitante sigue como anónimo y, si la ruta lo
 * requiere, el control de acceso normal de Symfony se encarga de redirigirlo.
 */
class CustomerDeviceAuthenticator extends AbstractAuthenticator
{
    public function __construct(
        private readonly CustomerDeviceService $deviceService,
    ) {
    }

    public function supports(Request $request): ?bool
    {
        return $request->cookies->has(CustomerDeviceService::COOKIE_NAME);
    }

    public function authenticate(Request $request): Passport
    {
        $cookieValue = (string) $request->cookies->get(CustomerDeviceService::COOKIE_NAME);
        $customer = $this->deviceService->resolveFromCookie($cookieValue);

        if ($customer === null) {
            throw new CustomUserMessageAuthenticationException('Dispositivo no reconocido.');
        }

        return new SelfValidatingPassport(new UserBadge($customer->getUserIdentifier(), fn () => $customer));
    }

    public function onAuthenticationSuccess(Request $request, TokenInterface $token, string $firewallName): ?Response
    {
        // No redirige: deja que la petición original siga su curso ya autenticada.
        return null;
    }

    public function onAuthenticationFailure(Request $request, AuthenticationException $exception): ?Response
    {
        // Cookie inválida o vencida: continúa como visitante anónimo en vez de bloquear.
        return null;
    }
}
