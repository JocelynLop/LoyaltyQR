<?php

namespace App\Controller\Admin;

use App\Entity\Business;
use App\Repository\BusinessRepository;
use App\Repository\LoyaltyCardRepository;
use App\Repository\PaymentSettingsRepository;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\BinaryFileResponse;
use Symfony\Component\HttpFoundation\RedirectResponse;
use Symfony\Component\HttpFoundation\ResponseHeaderBag;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Security\Http\Attribute\IsGranted;

/**
 * Panel de suscripciones del admin (`/admin/suscripciones`): una tarjeta por negocio
 * activo con su plan, monto, vencimiento y clientes activos, señalando los que tienen
 * un comprobante de pago sin revisar. El admin revisa el comprobante fuera del sistema
 * (lo abre desde el enlace) y marca Pagado (extiende el vencimiento N meses) o Rechazado
 * (con motivo). No hay cobro ni verificación automática: es un registro manual.
 */
#[IsGranted('ROLE_ADMIN')]
#[Route('/admin')]
class SubscriptionController extends AbstractController
{
    #[Route('/suscripciones', name: 'app_admin_subscriptions', methods: ['GET'])]
    public function index(BusinessRepository $businessRepository, LoyaltyCardRepository $cardRepository): Response
    {
        $businesses = $businessRepository->createQueryBuilder('b')
            // Plan precargado: la tabla muestra su nombre y su límite de clientes.
            ->leftJoin('b.plan', 'pl')
            ->addSelect('pl')
            ->andWhere('b.suspended = false')
            ->orderBy('b.businessName', 'ASC')
            ->getQuery()
            ->getResult();

        // Clientes distintos de todos los negocios en UNA consulta agrupada (antes una por fila).
        $customerCounts = $cardRepository->countDistinctCustomersByBusinessIds(
            array_map(static fn (Business $business): int => (int) $business->getId(), $businesses),
        );

        $rows = array_map(
            static fn (Business $business) => [
                'business' => $business,
                'customerCount' => $customerCounts[(int) $business->getId()] ?? 0,
            ],
            $businesses,
        );

        return $this->render('admin/subscriptions.html.twig', [
            'rows' => $rows,
        ]);
    }

    /**
     * Sirve el comprobante de pago de un negocio SOLO al admin (el archivo vive fuera de
     * `public/`, en `%app.payment_proofs_dir%`). `basename()` impide salir de la carpeta.
     */
    #[Route('/suscripciones/{id}/comprobante', name: 'app_admin_subscription_proof', methods: ['GET'])]
    public function proof(Business $business): BinaryFileResponse
    {
        $filename = basename((string) $business->getPaymentProofPath());
        $path = rtrim((string) $this->getParameter('app.payment_proofs_dir'), '/\\') . DIRECTORY_SEPARATOR . $filename;
        if ($filename === '' || !is_file($path)) {
            throw $this->createNotFoundException('Comprobante no encontrado.');
        }

        $response = new BinaryFileResponse($path);
        $response->setContentDisposition(ResponseHeaderBag::DISPOSITION_INLINE, $filename);
        $response->setPrivate();
        $response->headers->set('X-Content-Type-Options', 'nosniff');

        return $response;
    }

    #[Route('/suscripciones/{id}/pagado', name: 'app_admin_subscription_mark_paid', methods: ['POST'])]
    public function markPaid(Business $business, Request $request, EntityManagerInterface $em): RedirectResponse
    {
        if (!$this->isCsrfTokenValid('admin_subscription_paid_' . $business->getId(), (string) $request->request->get('_token'))) {
            $this->addFlash('error', 'Token de seguridad inválido.');

            return $this->redirectToRoute('app_admin_subscriptions');
        }

        $months = max(1, $request->request->getInt('months', 1));
        $base = $business->getSubscriptionExpiresAt();
        $base = ($base !== null && $base > new \DateTimeImmutable()) ? $base : new \DateTimeImmutable();
        $business->setSubscriptionExpiresAt(self::addMonths($base, $months));

        if ($business->getPaymentProofStatus() === 'pending') {
            $business->markPaymentApproved();
        }

        $em->flush();

        $this->addFlash('success', sprintf('Suscripción de "%s" extendida %d mes(es).', $business->getBusinessName(), $months));

        return $this->redirectToRoute('app_admin_subscriptions');
    }

    /**
     * Suma meses de calendario sin desbordar al mes siguiente.
     *
     * `modify('+1 month')` de PHP desborda cuando el mes destino tiene menos días: 31/03 + 1
     * mes daba 01/05 (abril no tiene 31) y el negocio perdía casi un mes. Aquí, si el día no
     * existe en el mes destino, se usa su último día: 31/03 + 1 → 30/04, 31/01 + 1 → 28/02
     * (29/02 en bisiesto). Conserva la hora original.
     */
    public static function addMonths(\DateTimeImmutable $date, int $months): \DateTimeImmutable
    {
        $targetMonth = $date->modify('first day of this month')->modify("+{$months} months");
        $day = min((int) $date->format('j'), (int) $targetMonth->format('t'));

        return $targetMonth->setDate((int) $targetMonth->format('Y'), (int) $targetMonth->format('n'), $day);
    }

    #[Route('/suscripciones/{id}/rechazar', name: 'app_admin_subscription_mark_rejected', methods: ['POST'])]
    public function markRejected(Business $business, Request $request, EntityManagerInterface $em): RedirectResponse
    {
        if (!$this->isCsrfTokenValid('admin_subscription_reject_' . $business->getId(), (string) $request->request->get('_token'))) {
            $this->addFlash('error', 'Token de seguridad inválido.');

            return $this->redirectToRoute('app_admin_subscriptions');
        }

        $reason = trim((string) $request->request->get('reason'));
        $business->markPaymentRejected($reason !== '' ? $reason : null);
        $em->flush();

        $this->addFlash('success', sprintf('Comprobante de "%s" rechazado.', $business->getBusinessName()));

        return $this->redirectToRoute('app_admin_subscriptions');
    }

    #[Route('/datos-de-pago', name: 'app_admin_payment_settings', methods: ['GET', 'POST'])]
    public function paymentSettings(
        Request $request,
        PaymentSettingsRepository $paymentSettingsRepository,
        EntityManagerInterface $em,
    ): Response {
        $settings = $paymentSettingsRepository->getOrCreate();

        if ($request->isMethod('POST')) {
            if (!$this->isCsrfTokenValid('admin_payment_settings', (string) $request->request->get('_token'))) {
                $this->addFlash('error', 'Token de seguridad inválido.');

                return $this->redirectToRoute('app_admin_payment_settings');
            }

            $settings->setBankName(trim((string) $request->request->get('bankName')) ?: null);
            $settings->setClabe(trim((string) $request->request->get('clabe')) ?: null);
            $settings->setAccountHolder(trim((string) $request->request->get('accountHolder')) ?: null);
            $settings->setInstructions(trim((string) $request->request->get('instructions')) ?: null);
            $settings->setTermsText(trim((string) $request->request->get('termsText')) ?: null);
            $em->flush();

            $this->addFlash('success', 'Datos de pago actualizados.');

            return $this->redirectToRoute('app_admin_payment_settings');
        }

        return $this->render('admin/payment_settings.html.twig', [
            'settings' => $settings,
        ]);
    }
}
