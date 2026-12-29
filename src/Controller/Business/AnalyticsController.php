<?php

namespace App\Controller\Business;

use App\Entity\Business;
use App\Entity\Customer;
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
 * Rendimiento (2026-12-27): todos los totales se calculan con agregaciones SQL
 * (`LoyaltyCardRepository::findAnalyticsForBusiness()` y
 * `StampTransactionRepository::findDailyStampAndRedeemTotals()`). Antes se cargaban todas las
 * tarjetas y todos los movimientos del periodo como entidades (con 20,000 clientes y
 * "365 días" eran ~9 s); el resultado mostrado es idéntico.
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

        $tomorrowStart = $todayStart->modify('+1 day');
        $aggregates = $cardRepository->findAnalyticsForBusiness($business, $periodStart, $tomorrowStart);
        $dailyTotals = $transactionRepository->findDailyStampAndRedeemTotals($business, $periodStart, $tomorrowStart);

        // --- KPIs históricos (desde siempre, no solo el periodo elegido) ---
        $totalRedeemedAllTime = $aggregates['totals']['redeemed'];
        $readyNowCount = $aggregates['totals']['readyNow'];
        $completedCycles = $totalRedeemedAllTime + $readyNowCount;
        $redemptionRate = $completedCycles > 0 ? $totalRedeemedAllTime / $completedCycles : null;

        // --- Series diarias del periodo elegido (días sin actividad en 0) ---
        $dateKeys = [];
        for ($i = 0; $i < $days; $i++) {
            $dateKeys[] = $periodStart->modify("+{$i} days")->format('Y-m-d');
        }

        $newCardsByDay = [];
        $stampsByDay = [];
        $redeemsByDay = [];
        foreach ($dateKeys as $key) {
            $newCardsByDay[$key] = $aggregates['newCardsByDay'][$key] ?? 0;
            $stampsByDay[$key] = $dailyTotals[$key]['stamps'] ?? 0;
            $redeemsByDay[$key] = $dailyTotals[$key]['redeems'] ?? 0;
        }

        // --- Programas con más tarjetas emitidas (top 6) ---
        $topPrograms = $aggregates['topPrograms'];

        // --- Segmentación (solo si el negocio pide ese dato) ---
        $showSexChart = $business->getAskSex() !== 'off';
        $sexCounts = ['Mujer' => 0, 'Hombre' => 0, 'Otro' => 0, 'No especificado' => 0];
        if ($showSexChart) {
            foreach ($aggregates['sexCounts'] as $row) {
                // El registro guarda `F`/`M`/`O` (antes este match esperaba `female`/`male` y todos
                // los clientes caían en "Otro"); `normalizeSex()` acepta ambos formatos.
                $label = match (Customer::normalizeSex($row['sex'])) {
                    'F' => 'Mujer',
                    'M' => 'Hombre',
                    'O' => 'Otro',
                    default => ($row['sex'] === null || trim($row['sex']) === '') ? 'No especificado' : 'Otro',
                };
                $sexCounts[$label] += $row['total'];
            }
        }

        $showBirthdateChart = $business->getAskBirthdate() !== 'off';
        $birthMonthCounts = array_fill(1, 12, 0);
        if ($showBirthdateChart) {
            foreach ($aggregates['birthMonthCounts'] as $month => $total) {
                $birthMonthCounts[$month] = $total;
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
            'totalCustomers' => $aggregates['totals']['customers'],
            'totalCardsIssued' => $aggregates['totals']['cards'],
            'stampsInPeriod' => array_sum($stampsByDay),
            'redeemsInPeriod' => array_sum($redeemsByDay),
            'redemptionRate' => $redemptionRate,
            'showSexChart' => $showSexChart,
            'showBirthdateChart' => $showBirthdateChart,
            'hasPrograms' => count($topPrograms) > 0,
            'hasCards' => $aggregates['totals']['cards'] > 0,
            'chartDataJson' => json_encode(
                $chartPayload,
                JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT,
            ),
        ]);
    }
}
