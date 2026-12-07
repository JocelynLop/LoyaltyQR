<?php

namespace App\Controller;

use App\Entity\Customer;
use App\Repository\BusinessRepository;
use App\Repository\CustomerRepository;
use App\Service\AccountMailerService;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\PasswordHasher\Hasher\UserPasswordHasherInterface;
use Symfony\Component\RateLimiter\RateLimiterFactory;
use Symfony\Component\Routing\Attribute\Route;

/**
 * Controlador de recuperación de contraseña para negocios (`Business`) y clientes (`Customer`).
 *
 * Flujo (idéntico para ambos tipos de cuenta):
 * 1. El usuario solicita la recuperación indicando su identificador (correo o, para clientes,
 *    también teléfono). Se genera un token aleatorio de un solo uso: el valor en claro se envía
 *    por correo y solo su hash SHA-256 (+ expiración de 1 hora) se guarda en base de datos.
 * 2. El enlace del correo abre el formulario de nueva contraseña; se valida el hash y la
 *    expiración antes de permitir el cambio, y el token se invalida de inmediato al usarse.
 *
 * Para evitar enumeración de cuentas, ambas pantallas de solicitud siempre muestran el mismo
 * mensaje de éxito exista o no una cuenta con ese identificador.
 *
 * Caso particular de `Customer`: al estar aislado por negocio, un mismo correo/teléfono puede
 * tener una cuenta distinta en varios negocios. La recuperación localiza todas las cuentas que
 * compartan identificador y les asigna el mismo token, de modo que al completar el cambio se
 * actualiza la contraseña en todas a la vez (igual que ya ocurre al iniciar sesión en `/mi-tarjeta`).
 */
class PasswordResetController extends AbstractController
{
    private const MIN_PASSWORD_LENGTH = 6;
    private const TOKEN_TTL_SECONDS = 3600;

    #[Route('/recuperar', name: 'app_business_reset_request', methods: ['GET', 'POST'])]
    public function businessRequest(
        Request $request,
        BusinessRepository $businessRepository,
        EntityManagerInterface $em,
        AccountMailerService $accountMailer,
        RateLimiterFactory $passwordResetLimiter,
    ): Response {
        $sent = false;
        $error = null;
        $email = '';

        if ($request->isMethod('POST')) {
            $email = trim((string) $request->request->get('email'));

            if (!$this->isCsrfTokenValid('password_reset_business', (string) $request->request->get('_token'))) {
                $error = 'La sesión del formulario expiró. Intenta nuevamente.';
            } elseif (!$passwordResetLimiter->create($request->getClientIp())->consume(1)->isAccepted()) {
                $error = 'Demasiados intentos. Espera unos minutos e inténtalo de nuevo.';
            } elseif ($email === '') {
                $error = 'Ingresa el correo electrónico de tu negocio.';
            } else {
                $business = $businessRepository->findOneByEmailCaseInsensitive($email);
                if ($business) {
                    $plainToken = bin2hex(random_bytes(32));
                    $business->setResetToken(
                        hash('sha256', $plainToken),
                        new \DateTimeImmutable('+' . self::TOKEN_TTL_SECONDS . ' seconds'),
                    );
                    $em->flush();

                    $resetUrl = $this->generateUrl('app_business_reset_confirm', ['token' => $plainToken]);

                    $accountMailer->sendResetLinkEmail(
                        $business->getEmail(),
                        $business->getBusinessName() ?? $business->getEmail(),
                        'Recupera el acceso a tu panel de Loyalty QR',
                        $resetUrl,
                        self::TOKEN_TTL_SECONDS,
                    );
                }

                // Mensaje genérico: no revela si el correo existe o no.
                $sent = true;
            }
        }

        return $this->render('security/reset_request.html.twig', [
            'audience' => 'business',
            'email' => $email,
            'sent' => $sent,
            'error' => $error,
        ]);
    }

    #[Route('/recuperar/{token}', name: 'app_business_reset_confirm', methods: ['GET', 'POST'])]
    public function businessConfirm(
        string $token,
        Request $request,
        BusinessRepository $businessRepository,
        UserPasswordHasherInterface $passwordHasher,
        EntityManagerInterface $em,
    ): Response {
        $business = $businessRepository->findOneByValidResetTokenHash(hash('sha256', $token));
        if (!$business) {
            return $this->render('security/reset_confirm.html.twig', [
                'audience' => 'business',
                'invalid' => true,
                'done' => false,
                'error' => null,
            ]);
        }

        $error = null;
        $done = false;

        if ($request->isMethod('POST')) {
            $password = (string) $request->request->get('password');
            $confirm = (string) $request->request->get('password_confirm');

            if (!$this->isCsrfTokenValid('password_reset_business_confirm', (string) $request->request->get('_token'))) {
                $error = 'La sesión del formulario expiró. Intenta nuevamente.';
            } elseif (mb_strlen($password) < self::MIN_PASSWORD_LENGTH) {
                $error = sprintf('La contraseña debe tener al menos %d caracteres.', self::MIN_PASSWORD_LENGTH);
            } elseif ($password !== $confirm) {
                $error = 'Las contraseñas no coinciden.';
            } else {
                $business->setPassword($passwordHasher->hashPassword($business, $password));
                $business->setResetToken(null, null);
                $em->flush();
                $done = true;
            }
        }

        return $this->render('security/reset_confirm.html.twig', [
            'audience' => 'business',
            'token' => $token,
            'invalid' => false,
            'done' => $done,
            'error' => $error,
        ]);
    }

    #[Route('/mi-tarjeta/recuperar', name: 'app_customer_reset_request', methods: ['GET', 'POST'])]
    public function customerRequest(
        Request $request,
        CustomerRepository $customerRepository,
        EntityManagerInterface $em,
        AccountMailerService $accountMailer,
        RateLimiterFactory $passwordResetLimiter,
    ): Response {
        $sent = false;
        $error = null;
        $identifier = '';

        if ($request->isMethod('POST')) {
            $identifier = trim((string) $request->request->get('identifier'));

            if (!$this->isCsrfTokenValid('password_reset_customer', (string) $request->request->get('_token'))) {
                $error = 'La sesión del formulario expiró. Intenta nuevamente.';
            } elseif (!$passwordResetLimiter->create($request->getClientIp())->consume(1)->isAccepted()) {
                $error = 'Demasiados intentos. Espera unos minutos e inténtalo de nuevo.';
            } elseif ($identifier === '') {
                $error = 'Ingresa tu correo electrónico o teléfono.';
            } else {
                $candidates = array_values(array_filter(
                    $customerRepository->findAllByEmailOrPhone($identifier),
                    static fn (Customer $c) => $c->getPassword() !== null,
                ));

                if ($candidates !== []) {
                    $plainToken = bin2hex(random_bytes(32));
                    $hash = hash('sha256', $plainToken);
                    $expiresAt = new \DateTimeImmutable('+' . self::TOKEN_TTL_SECONDS . ' seconds');

                    foreach ($candidates as $customer) {
                        $customer->setResetToken($hash, $expiresAt);
                    }
                    $em->flush();

                    $resetUrl = $this->generateUrl('app_customer_reset_confirm', ['token' => $plainToken]);
                    $businessNames = implode(', ', array_unique(array_map(
                        static fn (Customer $c) => $c->getBusiness()?->getBusinessName() ?? '',
                        $candidates,
                    )));

                    $accountMailer->sendResetLinkEmail(
                        $candidates[0]->getEmail(),
                        $candidates[0]->getName() ?? $candidates[0]->getEmail(),
                        'Recupera el acceso a tus tarjetas de Loyalty QR',
                        $resetUrl,
                        self::TOKEN_TTL_SECONDS,
                        $businessNames,
                    );
                }

                $sent = true;
            }
        }

        return $this->render('security/reset_request.html.twig', [
            'audience' => 'customer',
            'email' => $identifier,
            'sent' => $sent,
            'error' => $error,
        ]);
    }

    #[Route('/mi-tarjeta/recuperar/{token}', name: 'app_customer_reset_confirm', methods: ['GET', 'POST'])]
    public function customerConfirm(
        string $token,
        Request $request,
        CustomerRepository $customerRepository,
        UserPasswordHasherInterface $passwordHasher,
        EntityManagerInterface $em,
    ): Response {
        $customers = $customerRepository->findAllByValidResetTokenHash(hash('sha256', $token));
        if ($customers === []) {
            return $this->render('security/reset_confirm.html.twig', [
                'audience' => 'customer',
                'invalid' => true,
                'done' => false,
                'error' => null,
            ]);
        }

        $error = null;
        $done = false;

        if ($request->isMethod('POST')) {
            $password = (string) $request->request->get('password');
            $confirm = (string) $request->request->get('password_confirm');

            if (!$this->isCsrfTokenValid('password_reset_customer_confirm', (string) $request->request->get('_token'))) {
                $error = 'La sesión del formulario expiró. Intenta nuevamente.';
            } elseif (mb_strlen($password) < self::MIN_PASSWORD_LENGTH) {
                $error = sprintf('La contraseña debe tener al menos %d caracteres.', self::MIN_PASSWORD_LENGTH);
            } elseif ($password !== $confirm) {
                $error = 'Las contraseñas no coinciden.';
            } else {
                foreach ($customers as $customer) {
                    $customer->setPassword($passwordHasher->hashPassword($customer, $password));
                    $customer->setResetToken(null, null);
                }
                $em->flush();
                $done = true;
            }
        }

        return $this->render('security/reset_confirm.html.twig', [
            'audience' => 'customer',
            'token' => $token,
            'invalid' => false,
            'done' => $done,
            'error' => $error,
        ]);
    }
}
