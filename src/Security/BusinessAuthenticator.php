<?php

namespace App\Security;

use App\Repository\BusinessRepository;
use Symfony\Component\HttpFoundation\RedirectResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Routing\Generator\UrlGeneratorInterface;
use Symfony\Component\Security\Core\Authentication\Token\TokenInterface;
use Symfony\Component\Security\Core\Exception\AuthenticationException;
use Symfony\Component\Security\Http\Authenticator\AbstractLoginFormAuthenticator;
use Symfony\Component\Security\Http\Authenticator\Passport\Badge\CsrfTokenBadge;
use Symfony\Component\Security\Http\Authenticator\Passport\Badge\RememberMeBadge;
use Symfony\Component\Security\Http\Authenticator\Passport\Badge\UserBadge;
use Symfony\Component\Security\Http\Authenticator\Passport\Credentials\PasswordCredentials;
use Symfony\Component\Security\Http\Authenticator\Passport\Passport;
use Symfony\Component\Security\Http\SecurityRequestAttributes;
use Symfony\Component\Security\Http\Util\TargetPathTrait;

/**
 * Autenticador del login de negocios (`/` y `/login`, campo `identifier` = USUARIO + contraseña).
 *
 * Desde F3 ya no existe fallback a `Customer` aquí: el cliente no tiene contraseña y
 * accede por un mecanismo totalmente distinto (`CustomerDeviceAuthenticator`, enlace
 * mágico o vinculación en mostrador — ver `CustomerAuthController`).
 *
 * Si el usuario encontrado todavía no completó su configuración inicial (alta reciente
 * del admin, o tras "Reiniciar acceso"), `onAuthenticationFailure()` lo desvía a
 * `app_business_setup` en vez de validar una contraseña que no existe.
 */
class BusinessAuthenticator extends AbstractLoginFormAuthenticator
{
    use TargetPathTrait;

    public const LOGIN_ROUTE = 'app_login';

    /** Clave de sesión donde se guarda el usuario mientras se completa `/negocio/configurar`. */
    public const SETUP_USERNAME_SESSION_KEY = 'business_setup_username';

    public function __construct(
        private readonly UrlGeneratorInterface $urlGenerator,
        private readonly BusinessRepository $businessRepository,
    ) {
    }

    public function authenticate(Request $request): Passport
    {
        $username = trim($request->getPayload()->getString('identifier'));
        $plainPassword = $request->getPayload()->getString('password');

        $request->getSession()->set(SecurityRequestAttributes::LAST_USERNAME, $username);

        // Búsqueda eager (no dentro del callback de UserBadge): hace falta decidir aquí
        // mismo si hay que desviar a la configuración inicial, antes de construir el
        // Passport con PasswordCredentials (no hay nada contra qué validar todavía).
        $business = $this->businessRepository->findOneByUsernameCaseInsensitive($username);
        if ($business !== null && !$business->isPasswordSet()) {
            throw new BusinessPasswordNotSetException($username);
        }

        return new Passport(
            new UserBadge($username, fn () => $business),
            new PasswordCredentials($plainPassword),
            [
                new CsrfTokenBadge('authenticate', $request->getPayload()->getString('_csrf_token')),
                new RememberMeBadge(),
            ]
        );
    }

    public function onAuthenticationSuccess(Request $request, TokenInterface $token, string $firewallName): ?Response
    {
        if ($targetPath = $this->getTargetPath($request->getSession(), $firewallName)) {
            return new RedirectResponse($targetPath);
        }

        return new RedirectResponse($this->urlGenerator->generate('app_business_dashboard'));
    }

    public function onAuthenticationFailure(Request $request, AuthenticationException $exception): Response
    {
        if ($exception instanceof BusinessPasswordNotSetException) {
            $request->getSession()->set(self::SETUP_USERNAME_SESSION_KEY, $exception->getUsername());

            return new RedirectResponse($this->urlGenerator->generate('app_business_setup'));
        }

        return parent::onAuthenticationFailure($request, $exception);
    }

    protected function getLoginUrl(Request $request): string
    {
        return $this->urlGenerator->generate(self::LOGIN_ROUTE);
    }
}
