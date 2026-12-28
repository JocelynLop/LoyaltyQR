<?php

namespace App\Controller\Business;

use App\Entity\Business;
use App\Entity\Customer;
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
    /** Clientes por página en la pestaña `list`. */
    public const PER_PAGE = 50;

    /**
     * Pestaña `list`: una fila por cliente del negocio (un cliente puede tener varias
     * tarjetas, de distintos programas), paginada de `PER_PAGE` en `PER_PAGE`.
     *
     * Rendimiento (2026-12-27): ya no se hidratan todas las tarjetas como entidades.
     * `findCustomerSummariesForBusiness()` devuelve en UNA consulta las filas ya agrupadas por
     * cliente con las fechas que necesita el nivel (alta de su primera tarjeta y primer
     * movimiento), y `classifyFromDates()` aplica la misma regla que `classify()`. El buscador
     * (`q`) sigue filtrando en PHP porque también busca por la etiqueta del nivel
     * ("Nuevo", "Frecuente", "Leal"), que no existe en la base de datos. Los títulos de
     * programa solo se consultan para los clientes de la página visible.
     */
    #[Route('/dashboard/clientes', name: 'app_business_clients', methods: ['GET'])]
    public function list(
        Request $request,
        LoyaltyCardRepository $cardRepository,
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

        $page = max(1, $request->query->getInt('page', 1));
        $now = new \DateTimeImmutable();

        $rows = [];
        foreach ($cardRepository->findCustomerSummariesForBusiness($business) as $summary) {
            $rows[] = [
                // Arreglo con las mismas claves que leía la plantilla de la entidad Customer.
                'customer' => [
                    'id' => $summary['customerId'],
                    'name' => $summary['name'],
                    'phone' => $summary['phone'],
                    'email' => $summary['email'],
                    'registeredAt' => $summary['registeredAt'],
                ],
                'cardCount' => $summary['cardCount'],
                'programTitles' => [],
                'tier' => $tierService->classifyFromDates($summary['firstCardAt'], $summary['firstTxAt'], $now),
            ];
        }

        if ($search !== '') {
            $needle = mb_strtolower($search);
            $rows = array_values(array_filter($rows, static function (array $row) use ($needle): bool {
                $customer = $row['customer'];
                $haystack = mb_strtolower(
                    $customer['name'] . ' ' . $customer['phone'] . ' ' . $customer['email'] . ' ' . $row['tier']['label'],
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

        $totalCount = count($rows);
        $totalPages = max(1, (int) ceil($totalCount / self::PER_PAGE));
        $page = min($page, $totalPages);
        $rows = array_slice($rows, ($page - 1) * self::PER_PAGE, self::PER_PAGE);

        $titles = $cardRepository->findProgramTitlesByCustomer(
            $business,
            array_map(static fn (array $row): int => $row['customer']['id'], $rows),
        );
        foreach ($rows as $i => $row) {
            $rows[$i]['programTitles'] = $titles[$row['customer']['id']] ?? [];
        }

        return $this->render('business/customers.html.twig', [
            'business' => $business,
            'tab' => $tab,
            'rows' => $rows,
            'search' => $search,
            'tierFilter' => $tierFilter,
            'tierCounts' => $tierCounts,
            'totalCount' => $totalCount,
            'pagination' => [
                'page' => $page,
                'totalPages' => $totalPages,
                'total' => $totalCount,
                'perPage' => self::PER_PAGE,
            ],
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

        // Filtra por negocio en SQL (`idx_card_business_customer`): nunca tarjetas de otro negocio.
        $cards = $cardRepository->findBy(['business' => $business, 'customer' => $customer], ['id' => 'DESC']);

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
        );

        return $this->render('business/customer_detail.html.twig', [
            'business' => $business,
            'customer' => $customer,
            'cards' => $cards,
            'tier' => $tier,
        ]);
    }
}
