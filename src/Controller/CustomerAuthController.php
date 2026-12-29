<?php

namespace App\Controller;

use App\Entity\Business;
use App\Entity\Customer;
use App\Repository\CustomerRepository;
use App\Security\CustomerDeviceAuthenticator;
use App\Service\CustomerDeviceService;
use App\Service\CustomerLoginThrottle;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Bundle\SecurityBundle\Security;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Routing\Attribute\Route;

/**
 * Acceso directo de clientes SIN contraseña y SIN enlace por correo (`/acceso`).
 *
 * El cliente ingresa su nombre registrado y su correo electrónico o número de teléfono
 * (WhatsApp, 10 dígitos; al buscar, si escribe el código de país `+52` se descarta, ver `App\Util\PhoneNumber`).
 * Al coincidir con su registro, recibe su cookie de dispositivo recordado y accede de
 * inmediato a `/mi-tarjeta` para ver los negocios en los que está inscrito y sus tarjetas
 * digitales. Los intentos fallidos se limitan con `CustomerLoginThrottle`; los correctos no.
 *
 * La protección al momento de canjear premios ya no recae en el enlace por correo sino en
 * el código aleatorio de 5 minutos enviado por WhatsApp al número registrado del cliente
 * (ver `BusinessDashboardController::generateRedeemCode` y `::redeemCard`).
 */
class CustomerAuthController extends AbstractController
{
    #[Route('/acceso', name: 'app_customer_access', methods: ['GET', 'POST'])]
    public function requestAccess(
        Request $request,
        CustomerRepository $customerRepository,
        CustomerDeviceService $deviceService,
        Security $security,
        CustomerLoginThrottle $loginThrottle,
    ): Response {
        if ($this->getUser() instanceof Customer) {
            return $this->redirectToRoute('app_customer_lookup');
        }

        $error = null;
        $name = '';
        $identifier = '';

        // Negocio y cliente comparten el firewall `main`: entrar como cliente aquí reemplazaría
        // la sesión del negocio abierta en este navegador. Se avisa y no se inicia sesión.
        $businessSessionActive = $this->getUser() instanceof Business;

        if ($businessSessionActive) {
            $error = 'Este navegador tiene una sesión de negocio abierta. Para entrar como cliente, cierra la sesión del negocio o usa otro navegador o teléfono.';
        } elseif ($request->isMethod('POST')) {
            $name = trim((string) $request->request->get('name'));
            $identifier = trim((string) $request->request->get('identifier'));

            if (!$this->isCsrfTokenValid('customer_access', (string) $request->request->get('_token'))) {
                $error = 'La sesión del formulario expiró. Intenta nuevamente.';
            } elseif ($name === '' || $identifier === '') {
                $error = 'Ingresa tu nombre y tu correo electrónico o número de teléfono.';
            } elseif ($loginThrottle->isBlocked($request, $identifier)) {
                // Solo los intentos fallidos gastan el límite (ver `CustomerLoginThrottle`).
                $error = 'Demasiados intentos. Espera unos minutos e inténtalo de nuevo.';
            } else {
                $customer = $customerRepository->findOneByNameAndIdentifier($name, $identifier);

                if ($customer === null) {
                    $loginThrottle->registerFailure($request, $identifier);
                    $error = 'No encontramos una cuenta con ese nombre y correo o teléfono. Verifica tus datos o escanea el QR de tu negocio para registrarte.';
                } else {
                    $cookie = $deviceService->issueCookie($customer, $request);
                    $security->login($customer, CustomerDeviceAuthenticator::class, 'main');

                    $response = $this->redirectToRoute('app_customer_lookup');
                    $response->headers->setCookie($cookie);

                    return $response;
                }
            }
        }

        return $this->render('security/customer_access.html.twig', [
            'name' => $name,
            'identifier' => $identifier,
            'error' => $error,
        ]);
    }

    /**
     * Ruta legada de enlaces mágicos: redirige al acceso directo con nombre + correo o teléfono.
     */
    #[Route('/acceso/confirmar/{token}', name: 'app_customer_access_confirm', methods: ['GET'])]
    public function confirmAccess(): Response
    {
        return $this->redirectToRoute('app_customer_access');
    }

    /**
     * Ruta legada de vinculación en mostrador: redirige al acceso directo.
     */
    #[Route('/acceso/vincular', name: 'app_customer_link_confirm', methods: ['GET', 'POST'])]
    public function confirmLink(): Response
    {
        return $this->redirectToRoute('app_customer_access');
    }
}
