<?php

namespace App\Controller;

use App\Entity\CustomerMagicLink;
use App\Repository\CustomerLinkRequestRepository;
use App\Repository\CustomerMagicLinkRepository;
use App\Repository\CustomerRepository;
use App\Security\CustomerDeviceAuthenticator;
use App\Service\AccountMailerService;
use App\Service\CustomerDeviceService;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Bundle\SecurityBundle\Security;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\RateLimiter\RateLimiterFactory;
use Symfony\Component\Routing\Attribute\Route;

/**
 * Acceso de clientes SIN contraseña (ver nota de diseño en `Customer`): este controlador
 * cubre los dos mecanismos que el propio cliente puede iniciar sin ayuda de nadie:
 *
 * - Enlace mágico por correo (`/acceso` → `/acceso/confirmar/{token}`), para quien registró
 *   un correo y cambia de dispositivo.
 * - Vinculación en mostrador (`/acceso/vincular`), para quien solo dejó WhatsApp: el código
 *   de un solo uso lo genera un empleado del negocio en persona (ver
 *   `Controller\Business\CustomerLinkController`), y aquí el cliente lo captura en SU
 *   dispositivo nuevo para recibir su propia cookie de "dispositivo recordado".
 *
 * El acceso normal del día a día no pasa por aquí: lo resuelve en silencio
 * `CustomerDeviceAuthenticator` con la cookie que estos dos flujos emparejan.
 */
class CustomerAuthController extends AbstractController
{
    private const MAGIC_LINK_TTL_SECONDS = 900;

    #[Route('/acceso', name: 'app_customer_access', methods: ['GET', 'POST'])]
    public function requestAccess(
        Request $request,
        CustomerRepository $customerRepository,
        EntityManagerInterface $em,
        AccountMailerService $accountMailer,
        RateLimiterFactory $passwordResetLimiter,
    ): Response {
        $sent = false;
        $noEmailOnFile = false;
        $error = null;
        $identifier = '';

        if ($request->isMethod('POST')) {
            $identifier = trim((string) $request->request->get('identifier'));

            if (!$this->isCsrfTokenValid('customer_access', (string) $request->request->get('_token'))) {
                $error = 'La sesión del formulario expiró. Intenta nuevamente.';
            } elseif (!$passwordResetLimiter->create($request->getClientIp())->consume(1)->isAccepted()) {
                $error = 'Demasiados intentos. Espera unos minutos e inténtalo de nuevo.';
            } elseif ($identifier === '') {
                $error = 'Ingresa tu correo electrónico o WhatsApp.';
            } else {
                $customer = $customerRepository->findOneByIdentifier($identifier);

                if ($customer !== null && $customer->getEmail() !== null) {
                    $plainToken = bin2hex(random_bytes(32));
                    $link = new CustomerMagicLink();
                    $link->setCustomer($customer);
                    $link->setTokenHash(hash('sha256', $plainToken));
                    $link->setExpiresAt(new \DateTimeImmutable('+' . self::MAGIC_LINK_TTL_SECONDS . ' seconds'));
                    $em->persist($link);
                    $em->flush();

                    $confirmUrl = $this->generateUrl('app_customer_access_confirm', ['token' => $plainToken]);
                    $accountMailer->sendResetLinkEmail(
                        $customer->getEmail(),
                        $customer->getName() ?? $customer->getEmail(),
                        'Tu enlace de acceso a Loyalty QR',
                        $confirmUrl,
                        self::MAGIC_LINK_TTL_SECONDS,
                    );
                } elseif ($customer !== null) {
                    // Tiene cuenta pero solo dejó WhatsApp: no hay a dónde mandar el enlace.
                    $noEmailOnFile = true;
                }

                // Mensaje genérico en ambos casos restantes: no revela si la cuenta existe.
                $sent = true;
            }
        }

        return $this->render('security/customer_access.html.twig', [
            'identifier' => $identifier,
            'sent' => $sent,
            'noEmailOnFile' => $noEmailOnFile,
            'error' => $error,
        ]);
    }

    #[Route('/acceso/confirmar/{token}', name: 'app_customer_access_confirm', methods: ['GET'])]
    public function confirmAccess(
        string $token,
        Request $request,
        CustomerMagicLinkRepository $linkRepository,
        CustomerDeviceService $deviceService,
        EntityManagerInterface $em,
        Security $security,
    ): Response {
        $link = $linkRepository->findOneValidByTokenHash(hash('sha256', $token));
        if ($link === null) {
            return $this->render('security/customer_access_confirm.html.twig', ['invalid' => true]);
        }

        $customer = $link->getCustomer();
        $link->markUsed();
        $em->flush();

        $cookie = $deviceService->issueCookie($customer, $request);
        $security->login($customer, CustomerDeviceAuthenticator::class, 'main');

        $response = $this->redirectToRoute('app_customer_lookup');
        $response->headers->setCookie($cookie);

        return $response;
    }

    #[Route('/acceso/vincular', name: 'app_customer_link_confirm', methods: ['GET', 'POST'])]
    public function confirmLink(
        Request $request,
        CustomerLinkRequestRepository $linkRequestRepository,
        CustomerDeviceService $deviceService,
        EntityManagerInterface $em,
        Security $security,
        RateLimiterFactory $customerLoginLimiter,
    ): Response {
        $error = null;

        if ($request->isMethod('POST')) {
            $code = trim((string) $request->request->get('code'));

            if (!$this->isCsrfTokenValid('customer_link_confirm', (string) $request->request->get('_token'))) {
                $error = 'La sesión del formulario expiró. Intenta nuevamente.';
            } elseif (!$customerLoginLimiter->create($request->getClientIp())->consume(1)->isAccepted()) {
                $error = 'Demasiados intentos. Espera unos minutos e inténtalo de nuevo.';
            } elseif ($code === '') {
                $error = 'Ingresa el código de 6 dígitos que te dio el negocio.';
            } else {
                $linkRequest = $linkRequestRepository->findOneValidByCode($code);
                if ($linkRequest === null) {
                    $error = 'Código incorrecto o vencido. Pide uno nuevo en el negocio.';
                } else {
                    $customer = $linkRequest->getCustomer();
                    $linkRequest->markUsed();
                    $em->flush();

                    $cookie = $deviceService->issueCookie($customer, $request);
                    $security->login($customer, CustomerDeviceAuthenticator::class, 'main');

                    $response = $this->redirectToRoute('app_customer_lookup');
                    $response->headers->setCookie($cookie);

                    return $response;
                }
            }
        }

        return $this->render('security/customer_link_confirm.html.twig', [
            'error' => $error,
        ]);
    }
}
