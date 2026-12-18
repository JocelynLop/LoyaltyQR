<?php

namespace App\Controller\Business;

use App\Entity\Business;
use App\Entity\Customer;
use App\Entity\LoyaltyCard;
use App\Repository\LoyaltyCardRepository;
use App\Repository\StampTransactionRepository;
use App\Service\CustomerLoyaltyTierService;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Security\Http\Attribute\IsGranted;

/**
 * Módulo "Clientes" del panel de negocio (`/dashboard/clientes`), separado de la tabla
 * operativa de tarjetas del resumen: aquí se gestiona el PERFIL del cliente, no sus
 * sellos del día a día.
 *
 * Tres pestañas sobre la misma barra `.lq-tabs` (ver `_customer_tabs.html.twig`):
 * - `list` (por defecto): tabla de clientes distintos del negocio, con "Ver información".
 * - Gráficas: en realidad navega a `AnalyticsController` (`/dashboard/analiticas`), que
 *   ya existía y queda intacto; comparte la misma barra de pestañas para que se sienta
 *   como una sola sección.
 * - `settings`: qué datos pide el negocio al registrar (`Business::askEmail/askSex/askBirthdate`),
 *   ya soportado por el backend de registro pero sin ninguna pantalla para configurarlo.
 */
#[IsGranted('ROLE_BUSINESS')]
class CustomerController extends AbstractController
{
    /**
     * Pestaña `list`: agrupa todas las tarjetas del negocio por cliente (un cliente puede
     * tener varias tarjetas, de distintos programas). El buscador (`q`) filtra en PHP
     * sobre los datos ya agrupados, no en la consulta — es intencional: ya se cargó todo
     * en una sola query (`findAllForBusinessWithCustomerAndProgram`), así que filtrar
     * antes de agrupar no ahorraría ninguna consulta extra y complicaría el agrupado.
     */
    #[Route('/dashboard/clientes', name: 'app_business_clients', methods: ['GET'])]
    public function list(
        Request $request,
        LoyaltyCardRepository $cardRepository,
        StampTransactionRepository $transactionRepository,
        CustomerLoyaltyTierService $tierService,
    ): Response {
        /** @var Business $business */
        $business = $this->getUser();

        $tab = $request->query->get('tab') === 'settings' ? 'settings' : 'list';

        if ($tab === 'settings') {
            return $this->render('business/customers.html.twig', [
                'business' => $business,
                'tab' => $tab,
            ]);
        }

        $search = trim((string) $request->query->get('q', ''));
        $tierFilter = (string) $request->query->get('tier', 'all');
        $allowedTiers = [
            'all',
            CustomerLoyaltyTierService::TIER_NEW,
            CustomerLoyaltyTierService::TIER_FREQUENT,
            CustomerLoyaltyTierService::TIER_LOYAL,
        ];
        if (!in_array($tierFilter, $allowedTiers, true)) {
            $tierFilter = 'all';
        }

        $cards = $cardRepository->findAllForBusinessWithCustomerAndProgram($business);
        $txBoundsByCustomer = $transactionRepository->findActivityBoundsByCustomerForBusiness($business);

        /** @var array<int, array{customer: Customer, cards: list<LoyaltyCard>, cardCount: int, programTitles: list<string>}> $byCustomer */
        $byCustomer = [];
        foreach ($cards as $card) {
            $customer = $card->getCustomer();
            if ($customer === null) {
                continue;
            }
            $id = $customer->getId();
            if (!isset($byCustomer[$id])) {
                $byCustomer[$id] = [
                    'customer' => $customer,
                    'cards' => [],
                    'cardCount' => 0,
                    'programTitles' => [],
                ];
            }
            $byCustomer[$id]['cards'][] = $card;
            $byCustomer[$id]['cardCount']++;
            $byCustomer[$id]['programTitles'][] = (string) $card->getProgram()?->getTitle();
        }

        $rows = [];
        foreach ($byCustomer as $id => $entry) {
            $bounds = $txBoundsByCustomer[$id] ?? null;
            $tier = $tierService->classify(
                $entry['cards'],
                $bounds['firstTxAt'] ?? null,
                $bounds['lastTxAt'] ?? null,
            );
            $rows[] = [
                'customer' => $entry['customer'],
                'cardCount' => $entry['cardCount'],
                'programTitles' => $entry['programTitles'],
                'tier' => $tier,
            ];
        }

        if ($search !== '') {
            $needle = mb_strtolower($search);
            $rows = array_values(array_filter($rows, static function (array $row) use ($needle): bool {
                $customer = $row['customer'];
                $haystack = mb_strtolower(
                    $customer->getName() . ' ' . $customer->getPhone() . ' ' . $customer->getEmail() . ' ' . $row['tier']['label'],
                );

                return str_contains($haystack, $needle);
            }));
        }

        $tierCounts = [
            'all' => count($rows),
            CustomerLoyaltyTierService::TIER_NEW => 0,
            CustomerLoyaltyTierService::TIER_FREQUENT => 0,
            CustomerLoyaltyTierService::TIER_LOYAL => 0,
        ];
        foreach ($rows as $row) {
            $tierCounts[$row['tier']['key']]++;
        }

        if ($tierFilter !== 'all') {
            $rows = array_values(array_filter(
                $rows,
                static fn (array $row): bool => $row['tier']['key'] === $tierFilter,
            ));
        }

        return $this->render('business/customers.html.twig', [
            'business' => $business,
            'tab' => $tab,
            'rows' => $rows,
            'search' => $search,
            'tierFilter' => $tierFilter,
            'tierCounts' => $tierCounts,
            'totalCount' => count($rows),
        ]);
    }

    /**
     * Guarda qué datos pide el negocio al registrar un cliente nuevo (pestaña `settings`).
     * Los tres campos (`askEmail`/`askSex`/`askBirthdate`) ya existían en `Business` y los
     * consulta el flujo de registro real del cliente; a esta pantalla solo le faltaba
     * existir para poder configurarlos sin tocar la base de datos a mano.
     */
    #[Route('/dashboard/clientes/configuracion', name: 'app_business_customer_settings_update', methods: ['POST'])]
    public function updateSettings(Request $request, EntityManagerInterface $em): Response
    {
        /** @var Business $business */
        $business = $this->getUser();

        if (!$this->isCsrfTokenValid('business_customer_settings', (string) $request->request->get('_token'))) {
            $this->addFlash('error', 'Token de seguridad inválido.');

            return $this->redirectToRoute('app_business_clients', ['tab' => 'settings']);
        }

        $business->setAskEmail((string) $request->request->get('ask_email'));
        $business->setAskSex((string) $request->request->get('ask_sex'));
        $business->setAskBirthdate((string) $request->request->get('ask_birthdate'));
        $em->flush();

        $this->addFlash('success', 'Se actualizaron los datos que se piden al registrarse.');

        return $this->redirectToRoute('app_business_clients', ['tab' => 'settings']);
    }

    /**
     * Ficha de un cliente puntual del negocio: solo accesible si tiene al menos una
     * tarjeta con ESTE negocio (nunca un cliente ajeno, aunque exista globalmente).
     */
    #[Route('/dashboard/clientes/{id}', name: 'app_business_customer_detail', methods: ['GET'], requirements: ['id' => '\d+'])]
    public function detail(
        Customer $customer,
        LoyaltyCardRepository $cardRepository,
        StampTransactionRepository $transactionRepository,
        CustomerLoyaltyTierService $tierService,
        EntityManagerInterface $em,
    ): Response {
        /** @var Business $business */
        $business = $this->getUser();

        $cards = array_values(array_filter(
            $cardRepository->findBy(['customer' => $customer], ['id' => 'DESC']),
            static fn ($card) => $card->getBusiness()?->getId() === $business->getId(),
        ));

        if ($cards === []) {
            throw $this->createNotFoundException('Ese cliente no tiene tarjetas en este negocio.');
        }

        $healed = false;
        foreach ($cards as $card) {
            $required = max(1, $card->getProgram()?->getRequiredStamps() ?? 1);
            if (($card->getCurrentStamps() ?? 0) >= $required && ($card->getRewardToken() === null || $card->getStatus() !== 'reward_ready')) {
                $card->setStatus('reward_ready');
                if ($card->getRewardToken() === null) {
                    $card->setRewardToken(bin2hex(random_bytes(16)));
                }
                $healed = true;
            }
        }
        if ($healed) {
            $em->flush();
        }

        $bounds = $transactionRepository->findActivityBoundsForBusinessAndCustomer($business, $customer);
        $tier = $tierService->classify(
            $cards,
            $bounds['firstTxAt'] ?? null,
            $bounds['lastTxAt'] ?? null,
        );

        return $this->render('business/customer_detail.html.twig', [
            'business' => $business,
            'customer' => $customer,
            'cards' => $cards,
            'tier' => $tier,
        ]);
    }
}
