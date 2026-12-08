<?php

namespace App\Controller\Business;

use App\Entity\Business;
use App\Entity\CustomerLinkRequest;
use App\Repository\CustomerRepository;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Security\Http\Attribute\IsGranted;

/**
 * Vinculación en mostrador (`/dashboard/vincular-cliente`): un empleado del negocio
 * identifica en persona a un cliente que solo dejó WhatsApp y cambió de dispositivo, y
 * genera aquí un código corto de un solo uso para que el cliente lo capture en su
 * celular nuevo (`CustomerAuthController::confirmLink`). No se manda nada por WhatsApp:
 * el código se muestra en la pantalla del propio negocio para que el cliente lo lea ahí.
 */
#[IsGranted('ROLE_BUSINESS')]
class CustomerLinkController extends AbstractController
{
    private const CODE_TTL_SECONDS = 600;

    #[Route('/dashboard/vincular-cliente', name: 'app_business_customer_link', methods: ['GET', 'POST'])]
    public function generate(
        Request $request,
        CustomerRepository $customerRepository,
        EntityManagerInterface $em,
    ): Response {
        /** @var Business $business */
        $business = $this->getUser();

        $error = null;
        $generatedCode = null;
        $foundCustomer = null;
        $phone = '';

        if ($request->isMethod('POST')) {
            $phone = trim((string) $request->request->get('phone'));

            if (!$this->isCsrfTokenValid('business_customer_link', (string) $request->request->get('_token'))) {
                $error = 'Token de seguridad inválido.';
            } elseif ($phone === '') {
                $error = 'Ingresa el WhatsApp del cliente.';
            } else {
                $foundCustomer = $customerRepository->findOneByPhone($phone);
                if ($foundCustomer === null) {
                    $error = 'No encontramos un cliente con ese WhatsApp.';
                } else {
                    $code = str_pad((string) random_int(0, 999999), 6, '0', STR_PAD_LEFT);

                    $linkRequest = new CustomerLinkRequest();
                    $linkRequest->setCustomer($foundCustomer);
                    $linkRequest->setConfirmedByBusiness($business);
                    $linkRequest->setCode($code);
                    $linkRequest->setExpiresAt(new \DateTimeImmutable('+' . self::CODE_TTL_SECONDS . ' seconds'));

                    $em->persist($linkRequest);
                    $em->flush();

                    $generatedCode = $code;
                }
            }
        }

        return $this->render('business/customer_link.html.twig', [
            'business' => $business,
            'error' => $error,
            'generatedCode' => $generatedCode,
            'foundCustomer' => $foundCustomer,
            'phone' => $phone,
            'ttlMinutes' => (int) (self::CODE_TTL_SECONDS / 60),
        ]);
    }
}
