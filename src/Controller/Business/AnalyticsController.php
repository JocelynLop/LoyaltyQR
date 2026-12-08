<?php

namespace App\Controller\Business;

use App\Entity\Business;
use App\Repository\LoyaltyCardRepository;
use App\Repository\StampTransactionRepository;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Security\Http\Attribute\IsGranted;

/**
 * Analíticas de clientes del negocio (`/dashboard/analiticas`).
 *
 * Todo se calcula en PHP a partir de las tarjetas y transacciones del negocio (igual que
 * `BusinessDashboardController::movements`), sin agregaciones SQL adicionales: el volumen
 * esperado por negocio (decenas/cientos de tarjetas) hace innecesaria esa complejidad.
 *
 * Series de tiempo (tarjetas nuevas, sellos otorgados, premios canjeados) cubren el periodo
 * elegido (`?days=30|90|365`, por defecto 30). Las tasas y totales de "Tarjetas emitidas" /
 * "Tasa de canje" son históricos (desde siempre), no del periodo, para no mezclar ambos
 * sentidos en la misma tarjeta de KPI.
 *
 * La segmentación por sexo/cumpleaños solo se muestra si el negocio la pide
 * (`Business::getAskSex()` / `getAskBirthdate()` distinto de `'off'`), porque si no la pide
 * casi todos los clientes quedarían como "no especificado" y el gráfico no aportaría nada.
 */
#[IsGranted('ROLE_BUSINESS')]
class AnalyticsController extends AbstractController
{
    private const ALLOWED_PERIODS = [30, 90, 365];

    private const MONTH_NAMES = [
        1 => 'Enero', 2 => 'Febrero', 3 => 'Marzo', 4 => 'Abril',
        5 => 'Mayo', 6 => 'Junio', 7 => 'Julio', 8 => 'Agosto',
        9 => 'Septiembre', 10 => 'Octubre', 11 => 'Noviembre', 12 => 'Diciembre',
    ];

    #[Route('/dashboard/analiticas', name: 'app_business_analytics', methods: ['GET'])]
    public function index(
        Request $request,
        LoyaltyCardRepository $cardRepository,
        StampTransactionRepository $transactionRepository,
    ): Response {
        /** @var Business $business */
        $business = $this->getUser();

        $days = $request->query->getInt('days', 30);
        if (!in_array($days, self::ALLOWED_PERIODS, true)) {
            $days = 30;
        }

        $now = new \DateTimeImmutable();
        $todayStart = $now->setTime(0, 0, 0);
        $periodStart = $todayStart->modify(sprintf('-%d days', $days - 1));

        $cards = $cardRepository->findBy(['business' => $business], ['id' => 'ASC']);
        $transactions = $transactionRepository->findByBusinessFiltered($business, $periodStart);

        // --- KPIs históricos (desde siempre, no solo el periodo elegido) ---
        $totalRedeemedAllTime = 0;
        $readyNowCount = 0;
        foreach ($cards as $card) {
            $totalRedeemedAllTime += $card->getRedeemedCount() ?? 0;
            if ($card->getStatus() === 'reward_ready') {
                $readyNowCount++;
            }
        }
        $completedCycles = $totalRedeemedAllTime + $readyNowCount;
        $redemptionRate = $completedCycles > 0 ? $totalRedeemedAllTime / $completedCycles : null;

        // --- Series diarias del periodo elegido ---
        $dateKeys = [];
        for ($i = 0; $i < $days; $i++) {
            $dateKeys[] = $periodStart->modify("+{$i} days")->format('Y-m-d');
        }

        $newCardsByDay = array_fill_keys($dateKeys, 0);
        $stampsByDay = array_fill_keys($dateKeys, 0);
        $redeemsByDay = array_fill_keys($dateKeys, 0);

        foreach ($cards as $card) {
            $key = $card->getCreatedAt()->format('Y-m-d');
            if (isset($newCardsByDay[$key])) {
                $newCardsByDay[$key]++;
            }
        }

        foreach ($transactions as $tx) {
            $key = ($tx->getCreatedAt() ?? $now)->format('Y-m-d');
            if (!isset($stampsByDay[$key])) {
                continue;
            }
            if ($tx->getType() === 'redeem') {
                $redeemsByDay[$key]++;
            } else {
                $stampsByDay[$key] += max(0, $tx->getStampsDelta() ?? 0);
            }
        }

        // --- Programas con más tarjetas emitidas ---
        $programCounts = [];
        foreach ($cards as $card) {
            $program = $card->getProgram();
            if ($program === null) {
                continue;
            }
            $pid = $program->getId();
            if (!isset($programCounts[$pid])) {
                $programCounts[$pid] = ['title' => $program->getTitle(), 'count' => 0];
            }
            $programCounts[$pid]['count']++;
        }
        usort($programCounts, static fn (array $a, array $b): int => $b['count'] <=> $a['count']);
        $topPrograms = array_slice($programCounts, 0, 6);

        // --- Segmentación (solo si el negocio pide ese dato) ---
        $uniqueCustomers = [];
        foreach ($cards as $card) {
            $customer = $card->getCustomer();
            if ($customer !== null) {
                $uniqueCustomers[$customer->getId()] = $customer;
            }
        }

        $showSexChart = $business->getAskSex() !== 'off';
        $sexCounts = ['Mujer' => 0, 'Hombre' => 0, 'Otro' => 0, 'No especificado' => 0];
        if ($showSexChart) {
            foreach ($uniqueCustomers as $customer) {
                $sex = $customer->getSex();
                $label = match ($sex) {
                    'female', 'Mujer' => 'Mujer',
                    'male', 'Hombre' => 'Hombre',
                    null, '' => 'No especificado',
                    default => 'Otro',
                };
                $sexCounts[$label]++;
            }
        }

        $showBirthdateChart = $business->getAskBirthdate() !== 'off';
        $birthMonthCounts = array_fill(1, 12, 0);
        if ($showBirthdateChart) {
            foreach ($uniqueCustomers as $customer) {
                $month = $customer->getBirthMonth();
                if ($month !== null && $month >= 1 && $month <= 12) {
                    $birthMonthCounts[$month]++;
                }
            }
        }

        $chartPayload = [
            'labels' => array_map(static fn (string $k): string => (new \DateTimeImmutable($k))->format('d/m'), $dateKeys),
            'newCards' => array_values($newCardsByDay),
            'stamps' => array_values($stampsByDay),
            'redeems' => array_values($redeemsByDay),
            'programLabels' => array_map(static fn (array $p): string => $p['title'], $topPrograms),
            'programCounts' => array_map(static fn (array $p): int => $p['count'], $topPrograms),
            'sexLabels' => array_keys($sexCounts),
            'sexCounts' => array_values($sexCounts),
            'monthLabels' => array_values(self::MONTH_NAMES),
            'monthCounts' => array_values($birthMonthCounts),
        ];

        return $this->render('business/analytics.html.twig', [
            'business' => $business,
            'days' => $days,
            'totalCustomers' => count($uniqueCustomers),
            'totalCardsIssued' => count($cards),
            'stampsInPeriod' => array_sum($stampsByDay),
            'redeemsInPeriod' => array_sum($redeemsByDay),
            'redemptionRate' => $redemptionRate,
            'showSexChart' => $showSexChart,
            'showBirthdateChart' => $showBirthdateChart,
            'hasPrograms' => count($topPrograms) > 0,
            'hasCards' => count($cards) > 0,
            'chartDataJson' => json_encode(
                $chartPayload,
                JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT,
            ),
        ]);
    }
}
