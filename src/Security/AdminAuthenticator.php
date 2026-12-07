<?php

namespace App\Security;

use App\Repository\AdminUserRepository;
use Symfony\Component\HttpFoundation\RedirectResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Routing\Generator\UrlGeneratorInterface;
use Symfony\Component\Security\Core\Authentication\Token\TokenInterface;
use Symfony\Component\Security\Core\Exception\AuthenticationException;
use Symfony\Component\Security\Http\Authenticator\AbstractLoginFormAuthenticator;
use Symfony\Component\Security\Http\Authenticator\Passport\Badge\CsrfTokenBadge;
use Symfony\Component\Security\Http\Authenticator\Passport\Badge\UserBadge;
use Symfony\Component\Security\Http\Authenticator\Passport\Credentials\PasswordCredentials;
use Symfony\Component\Security\Http\Authenticator\Passport\Passport;
use Symfony\Component\Security\Http\SecurityRequestAttributes;
use Symfony\Component\Security\Http\Util\TargetPathTrait;

/**
 * Autenticador del panel de administrador (`/admin/login`, firewall `admin`).
 *
 * Mismo patrón que `BusinessAuthenticator`, pero sin su lógica de fallback a
 * cliente: aquí solo existe un tipo de cuenta (`AdminUser`), en un firewall
 * completamente separado del de negocios.
 *
 * Si el `AdminUser` encontrado todavía no tiene contraseña configurada (alta
 * inicial, ver `CreateAdminCommand`), `onAuthenticationFailure()` redirige a
 * `/admin/configurar-password` en vez de validar credenciales.
 */
class AdminAuthenticator extends AbstractLoginFormAuthenticator
{
    use TargetPathTrait;

    public const LOGIN_ROUTE = 'app_admin_login';

    /** Clave de sesión donde se guarda el correo mientras se completa `/admin/configurar-password`. */
    public const SETUP_EMAIL_SESSION_KEY = 'admin_password_setup_email';

    public function __construct(
        private readonly UrlGeneratorInterface $urlGenerator,
        private readonly AdminUserRepository $adminUserRepository,
    ) {
    }

    public function authenticate(Request $request): Passport
    {
        $email = trim($request->getPayload()->getString('email'));
        $plainPassword = $request->getPayload()->getString('password');

        $request->getSession()->set(SecurityRequestAttributes::LAST_USERNAME, $email);

        // Búsqueda eager (no dentro del callback de UserBadge): hace falta decidir aquí
        // mismo si hay que desviar a la pantalla de alta de contraseña, antes de construir
        // el Passport con PasswordCredentials (no hay nada contra qué validar todavía).
        $admin = $this->adminUserRepository->findOneByEmailCaseInsensitive($email);
        if ($admin !== null && !$admin->isPasswordSet()) {
            throw new AdminPasswordNotSetException($email);
        }

        return new Passport(
            new UserBadge($email, fn () => $admin),
            new PasswordCredentials($plainPassword),
            [
                new CsrfTokenBadge('authenticate_admin', $request->getPayload()->getString('_csrf_token')),
            ],
        );
    }

    public function onAuthenticationSuccess(Request $request, TokenInterface $token, string $firewallName): ?Response
    {
        if ($targetPath = $this->getTargetPath($request->getSession(), $firewallName)) {
            return new RedirectResponse($targetPath);
        }

        return new RedirectResponse($this->urlGenerator->generate('app_admin_dashboard'));
    }

    public function onAuthenticationFailure(Request $request, AuthenticationException $exception): Response
    {
        if ($exception instanceof AdminPasswordNotSetException) {
            $request->getSession()->set(self::SETUP_EMAIL_SESSION_KEY, $exception->getEmail());

            return new RedirectResponse($this->urlGenerator->generate('app_admin_set_password'));
        }

        return parent::onAuthenticationFailure($request, $exception);
    }

    protected function getLoginUrl(Request $request): string
    {
        return $this->urlGenerator->generate(self::LOGIN_ROUTE);
    }
}
