<?php

namespace App\Controller\Business;

use App\Repository\BusinessRepository;
use App\Security\BusinessAuthenticator;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Bundle\SecurityBundle\Security;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\PasswordHasher\Hasher\UserPasswordHasherInterface;
use Symfony\Component\Routing\Attribute\Route;

/**
 * Configuración inicial y recuperación de acceso de negocios, SIN contraseñas ni claves
 * temporales generadas por el admin (ver nota de diseño en `Business`):
 *
 * - `/negocio/configurar`: primera vez que el negocio entra (solo con su usuario), fija
 *   su contraseña Y su clave de recuperación de 4 caracteres en un mismo paso. El admin
 *   nunca llega a conocer ninguna de las dos.
 * - `/negocio/recuperar`: con usuario + su clave de 4 caracteres, fija una contraseña
 *   nueva. 5 intentos fallidos de clave bloquean la recuperación (`accountLocked`) hasta
 *   que el admin use "Reiniciar acceso" — nunca se genera ni reenvía una clave nueva.
 */
class BusinessSecurityController extends AbstractController
{
    private const MIN_PASSWORD_LENGTH = 6;
    private const MAX_KEY_ATTEMPTS = 5;

    #[Route('/negocio/configurar', name: 'app_business_setup', methods: ['GET', 'POST'])]
    public function setup(
        Request $request,
        BusinessRepository $businessRepository,
        UserPasswordHasherInterface $passwordHasher,
        EntityManagerInterface $em,
        Security $security,
    ): Response {
        $username = $request->getSession()->get(BusinessAuthenticator::SETUP_USERNAME_SESSION_KEY);
        if (!$username) {
            return $this->redirectToRoute('app_login');
        }

        $business = $businessRepository->findOneByUsernameCaseInsensitive($username);
        if (!$business || $business->isPasswordSet()) {
            $request->getSession()->remove(BusinessAuthenticator::SETUP_USERNAME_SESSION_KEY);

            return $this->redirectToRoute('app_login');
        }

        $error = null;

        if ($request->isMethod('POST')) {
            $password = (string) $request->request->get('password');
            $confirm = (string) $request->request->get('password_confirm');
            $key = mb_strtoupper(trim((string) $request->request->get('recovery_key')));
            $keyConfirm = mb_strtoupper(trim((string) $request->request->get('recovery_key_confirm')));

            if (!$this->isCsrfTokenValid('business_setup', (string) $request->request->get('_token'))) {
                $error = 'La sesión del formulario expiró. Intenta nuevamente.';
            } elseif (!self::isValidPassword($password)) {
                $error = sprintf('La contraseña debe tener al menos %d caracteres e incluir al menos un número.', self::MIN_PASSWORD_LENGTH);
            } elseif ($password !== $confirm) {
                $error = 'Las contraseñas no coinciden.';
            } elseif (!self::isValidRecoveryKey($key)) {
                $error = 'La clave de recuperación debe tener exactamente 4 caracteres y combinar letras y números.';
            } elseif ($key !== $keyConfirm) {
                $error = 'La clave de recuperación no coincide en ambos campos.';
            } else {
                $business->setPassword($passwordHasher->hashPassword($business, $password));
                $business->setRecoveryKeyHash(password_hash($key, PASSWORD_DEFAULT));
                $business->setFailedKeyAttempts(0);
                $business->setAccountLocked(false);
                $em->flush();
                $request->getSession()->remove(BusinessAuthenticator::SETUP_USERNAME_SESSION_KEY);

                return $security->login($business, BusinessAuthenticator::class, 'main');
            }
        }

        return $this->render('business/setup_account.html.twig', [
            'username' => $username,
            'error' => $error,
        ]);
    }

    #[Route('/negocio/recuperar', name: 'app_business_recovery', methods: ['GET', 'POST'])]
    public function recovery(
        Request $request,
        BusinessRepository $businessRepository,
        UserPasswordHasherInterface $passwordHasher,
        EntityManagerInterface $em,
    ): Response {
        $error = null;
        $done = false;
        $username = '';

        if ($request->isMethod('POST')) {
            $username = trim((string) $request->request->get('username'));
            $key = mb_strtoupper(trim((string) $request->request->get('recovery_key')));
            $password = (string) $request->request->get('password');
            $confirm = (string) $request->request->get('password_confirm');

            if (!$this->isCsrfTokenValid('business_recovery', (string) $request->request->get('_token'))) {
                $error = 'La sesión del formulario expiró. Intenta nuevamente.';
            } elseif ($username === '' || $key === '') {
                $error = 'Ingresa tu usuario y tu clave de recuperación.';
            } else {
                $business = $businessRepository->findOneByUsernameCaseInsensitive($username);

                if (!$business || !$business->isSetupComplete()) {
                    // Mensaje genérico: no revela si el usuario existe.
                    $error = 'Usuario o clave de recuperación incorrectos.';
                } elseif ($business->isAccountLocked()) {
                    $error = 'Tu cuenta quedó bloqueada por varios intentos fallidos. Contacta al administrador para que reinicie tu acceso.';
                } elseif (!password_verify($key, (string) $business->getRecoveryKeyHash())) {
                    $attempts = $business->getFailedKeyAttempts() + 1;
                    $business->setFailedKeyAttempts($attempts);
                    if ($attempts >= self::MAX_KEY_ATTEMPTS) {
                        $business->setAccountLocked(true);
                        $error = 'Clave incorrecta. Tu cuenta quedó bloqueada por seguridad; contacta al administrador.';
                    } else {
                        $error = sprintf('Clave de recuperación incorrecta (%d/%d intentos).', $attempts, self::MAX_KEY_ATTEMPTS);
                    }
                    $em->flush();
                } elseif (!self::isValidPassword($password)) {
                    $error = sprintf('La nueva contraseña debe tener al menos %d caracteres e incluir al menos un número.', self::MIN_PASSWORD_LENGTH);
                } elseif ($password !== $confirm) {
                    $error = 'Las contraseñas no coinciden.';
                } else {
                    $business->setPassword($passwordHasher->hashPassword($business, $password));
                    $business->setFailedKeyAttempts(0);
                    $em->flush();
                    $done = true;
                }
            }
        }

        return $this->render('business/recovery.html.twig', [
            'username' => $username,
            'error' => $error,
            'done' => $done,
        ]);
    }

    /** Exactamente 4 caracteres alfanuméricos combinando al menos una letra y un dígito. */
    public static function isValidRecoveryKey(string $key): bool
    {
        return (bool) preg_match('/^(?=.*[A-Z])(?=.*\d)[A-Z0-9]{4}$/', $key);
    }

    /** Mínimo `MIN_PASSWORD_LENGTH` caracteres e incluye al menos un dígito. */
    public static function isValidPassword(string $password): bool
    {
        return mb_strlen($password) >= self::MIN_PASSWORD_LENGTH && preg_match('/\d/', $password) === 1;
    }
}
