<?php

namespace App\Security;

use App\Repository\BusinessRepository;
use App\Service\CustomerAuthService;
use Symfony\Component\HttpFoundation\RedirectResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\RateLimiter\RateLimiterFactory;
use Symfony\Component\Routing\Generator\UrlGeneratorInterface;
use Symfony\Component\Security\Core\Authentication\Token\TokenInterface;
use Symfony\Component\Security\Core\Exception\AuthenticationException;
use Symfony\Component\Security\Core\Exception\CustomUserMessageAuthenticationException;
use Symfony\Component\Security\Http\Authenticator\AbstractLoginFormAuthenticator;
use Symfony\Component\Security\Http\Authenticator\Passport\Badge\CsrfTokenBadge;
use Symfony\Component\Security\Http\Authenticator\Passport\Badge\RememberMeBadge;
use Symfony\Component\Security\Http\Authenticator\Passport\Badge\UserBadge;
use Symfony\Component\Security\Http\Authenticator\Passport\Credentials\PasswordCredentials;
use Symfony\Component\Security\Http\Authenticator\Passport\Passport;
use Symfony\Component\Security\Http\SecurityRequestAttributes;
use Symfony\Component\Security\Http\Util\TargetPathTrait;

/**
 * Autenticador del formulario unificado de login (`/` y `/login`, un único campo
 * `identifier` + `password` sin distinguir Empresa/Cliente de antemano).
 *
 * Intercepta todos los envíos POST a `/login`:
 * - Si el `identifier` corresponde al correo de una cuenta `Business`, autentica
 *   normalmente contra esa entidad vía Symfony Security.
 * - Si no corresponde a ninguna `Business`, `onAuthenticationFailure()` reintenta el
 *   mismo `identifier` + contraseña como cliente (`CustomerAuthService`); si coincide,
 *   redirige a `/mi-tarjeta` ya autenticado. Si tampoco coincide, muestra un único
 *   mensaje de error genérico (sin revelar si la cuenta era de negocio o de cliente).
 */
class BusinessAuthenticator extends AbstractLoginFormAuthenticator
{
    use TargetPathTrait;

    public const LOGIN_ROUTE = 'app_login';

    public function __construct(
        private readonly UrlGeneratorInterface $urlGenerator,
        private readonly BusinessRepository $businessRepository,
        private readonly CustomerAuthService $customerAuthService,
        private readonly RateLimiterFactory $customerLoginLimiter,
    ) {
    }

    /**
     * Construye el `Passport` de Symfony Security a partir de los campos POST del formulario.
     * Lanza `CustomerFallbackRequiredException` cuando el identificador no es de ninguna
     * cuenta `Business`, para que `onAuthenticationFailure()` lo intente como cliente.
     */
    public function authenticate(Request $request): Passport
    {
        $identifier = trim($request->getPayload()->getString('identifier'));
        $plainPassword = $request->getPayload()->getString('password');

        // Guarda el último identificador introducido para prellenar el formulario en caso de error.
        $request->getSession()->set(SecurityRequestAttributes::LAST_USERNAME, $identifier);

        $business = $this->businessRepository->findOneByEmailCaseInsensitive($identifier);
        if (!$business) {
            throw new CustomerFallbackRequiredException($identifier, $plainPassword);
        }

        return new Passport(
            new UserBadge($identifier, fn () => $business),
            new PasswordCredentials($plainPassword),
            [
                new CsrfTokenBadge('authenticate', $request->getPayload()->getString('_csrf_token')),
                new RememberMeBadge(),
            ]
        );
    }

    /**
     * Redirige tras un inicio de sesión exitoso: respeta la ruta protegida previa o va al panel.
     */
    public function onAuthenticationSuccess(Request $request, TokenInterface $token, string $firewallName): ?Response
    {
        if ($targetPath = $this->getTargetPath($request->getSession(), $firewallName)) {
            return new RedirectResponse($targetPath);
        }

        return new RedirectResponse($this->urlGenerator->generate('app_business_dashboard'));
    }

    /**
     * Cuando el identificador no era de negocio, reintenta como cliente antes de fallar.
     */
    public function onAuthenticationFailure(Request $request, AuthenticationException $exception): Response
    {
        if (!$exception instanceof CustomerFallbackRequiredException) {
            return parent::onAuthenticationFailure($request, $exception);
        }

        if (!$this->customerLoginLimiter->create($request->getClientIp())->consume(1)->isAccepted()) {
            return parent::onAuthenticationFailure(
                $request,
                new CustomUserMessageAuthenticationException('Demasiados intentos de acceso. Espera unos minutos e inténtalo de nuevo.'),
            );
        }

        $error = $this->customerAuthService->attemptGlobalLogin(
            $request->getSession(),
            $exception->getIdentifier(),
            $exception->getPlainPassword(),
        );

        if ($error === null) {
            return new RedirectResponse($this->urlGenerator->generate('app_customer_lookup'));
        }

        return parent::onAuthenticationFailure($request, new CustomUserMessageAuthenticationException($error));
    }

    /**
     * Devuelve la URL de inicio de sesión cuando el usuario no está autenticado.
     */
    protected function getLoginUrl(Request $request): string
    {
        return $this->urlGenerator->generate(self::LOGIN_ROUTE);
    }
}
