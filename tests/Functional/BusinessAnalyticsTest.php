<?php

namespace App\Tests\Functional;

use App\Entity\Business;
use App\Entity\Customer;
use App\Entity\LoyaltyCard;
use App\Entity\RewardProgram;
use App\Entity\StampTransaction;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;
use Symfony\Component\PasswordHasher\Hasher\UserPasswordHasherInterface;

/**
 * Pruebas de Analíticas (`/dashboard/analiticas` — `Controller\Business\AnalyticsController`):
 * estado vacío sin tarjetas, agregación correcta de la serie diaria y de "top programas", y
 * que las gráficas de sexo/cumpleaños solo aparezcan si el negocio pide ese dato.
 *
 * Usa `loyalty_qr_test` (ver `CriticalFlowsTest` para la convención de aislamiento).
 */
class BusinessAnalyticsTest extends WebTestCase
{
    private \Symfony\Bundle\FrameworkBundle\KernelBrowser $client;
    private EntityManagerInterface $em;

    protected function setUp(): void
    {
        $this->client = static::createClient();
        $this->em = static::getContainer()->get(EntityManagerInterface::class);

        $conn = $this->em->getConnection();
        $conn->executeStatement('SET FOREIGN_KEY_CHECKS=0');
        foreach (['stamp_transaction', 'loyalty_card', 'reward_program', 'customer', 'business'] as $table) {
            $conn->executeStatement("TRUNCATE TABLE {$table}");
        }
        $conn->executeStatement('SET FOREIGN_KEY_CHECKS=1');

        static::getContainer()->get('cache.rate_limiter')->clear();
    }

    public function testEmptyStateWhenBusinessHasNoCards(): void
    {
        $business = $this->createBusiness('analytics-vacio@example.com');
        $this->client->loginUser($business);

        $this->client->request('GET', '/dashboard/analiticas');
        $this->assertResponseIsSuccessful();
        $this->assertStringContainsString(
            'Todavía no tienes tarjetas emitidas',
            (string) $this->client->getResponse()->getContent(),
        );
    }

    public function testDailySeriesAndTopProgramsAggregateCorrectly(): void
    {
        $business = $this->createBusiness('analytics-datos@example.com');
        $programA = $this->createProgram($business, 'Programa Café');
        $programB = $this->createProgram($business, 'Programa Postres');

        $today = new \DateTimeImmutable('today');
        $yesterday = $today->modify('-1 day');

        // Programa A: 2 tarjetas (más popular).
        $cardA1 = $this->createCard($business, $programA, $this->createCustomer('5522220001'), $today);
        $cardA2 = $this->createCard($business, $programA, $this->createCustomer('5522220002'), $yesterday);
        // Programa B: 1 tarjeta.
        $this->createCard($business, $programB, $this->createCustomer('5522220003'), $today);

        $this->addTransaction($cardA1, 'earn', 1, $today);
        $this->addTransaction($cardA1, 'earn', 1, $today);
        $this->addTransaction($cardA2, 'earn', 1, $yesterday);
        $this->addTransaction($cardA2, 'redeem', -5, $today);

        $this->client->loginUser($business);
        $this->client->request('GET', '/dashboard/analiticas?days=30');
        $this->assertResponseIsSuccessful();

        $content = (string) $this->client->getResponse()->getContent();
        $chartData = $this->extractChartData($content);

        $todayIndex = array_search($today->format('d/m'), $chartData['labels'], true);
        $yesterdayIndex = array_search($yesterday->format('d/m'), $chartData['labels'], true);
        $this->assertNotFalse($todayIndex);
        $this->assertNotFalse($yesterdayIndex);

        $this->assertSame(2, $chartData['newCards'][$todayIndex], 'Hoy se crearon 2 tarjetas (cardA1 y la del programa B).');
        $this->assertSame(1, $chartData['newCards'][$yesterdayIndex]);
        $this->assertSame(2, $chartData['stamps'][$todayIndex], 'Hoy se otorgaron 2 sellos en cardA1.');
        $this->assertSame(1, $chartData['stamps'][$yesterdayIndex]);
        $this->assertSame(1, $chartData['redeems'][$todayIndex], 'El canje de cardA2 se registró hoy.');

        $programIndex = array_search('Programa Café', $chartData['programLabels'], true);
        $this->assertNotFalse($programIndex);
        $this->assertSame(2, $chartData['programCounts'][$programIndex]);
    }

    public function testSexAndBirthdateChartsOnlyAppearWhenBusinessAsksForThem(): void
    {
        $business = $this->createBusiness('analytics-segmentos@example.com');
        $program = $this->createProgram($business, 'Programa Único');
        $this->createCard($business, $program, $this->createCustomer('5522220004'), new \DateTimeImmutable('today'));

        $this->client->loginUser($business);
        $this->client->request('GET', '/dashboard/analiticas');
        $content = (string) $this->client->getResponse()->getContent();
        $this->assertStringNotContainsString('an-sex-chart', $content, 'Por defecto el negocio no pide sexo.');
        $this->assertStringNotContainsString('an-birthdate-chart', $content, 'Por defecto el negocio no pide fecha de nacimiento.');

        $business->setAskSex('optional');
        $this->em->flush();

        $freshEm = static::getContainer()->get(EntityManagerInterface::class);
        $freshBusiness = $freshEm->getRepository(Business::class)->find($business->getId());
        $this->client->loginUser($freshBusiness);
        $this->client->request('GET', '/dashboard/analiticas');
        $content = (string) $this->client->getResponse()->getContent();
        $this->assertStringContainsString('an-sex-chart', $content);
        $this->assertStringNotContainsString('an-birthdate-chart', $content);
    }

    /** @return array{labels: list<string>, newCards: list<int>, stamps: list<int>, redeems: list<int>, programLabels: list<string>, programCounts: list<int>} */
    private function extractChartData(string $html): array
    {
        preg_match('~<script type="application/json" id="an-chart-data">(.*?)</script>~s', $html, $matches);
        $this->assertNotEmpty($matches, 'La página debe incluir el bloque JSON de datos de las gráficas.');

        return json_decode($matches[1], true, flags: JSON_THROW_ON_ERROR);
    }

    private function createBusiness(string $email): Business
    {
        $hasher = static::getContainer()->get(UserPasswordHasherInterface::class);

        $business = new Business();
        $business->setUsername((string) strstr($email, '@', true));
        $business->setEmail($email);
        $business->setBusinessName('Negocio ' . substr(md5($email), 0, 6));
        $business->setWhatsapp('2291234567');
        $business->setPassword($hasher->hashPassword($business, 'password123'));

        $this->em->persist($business);
        $this->em->flush();

        return $business;
    }

    private function createProgram(Business $business, string $title): RewardProgram
    {
        $program = new RewardProgram();
        $program->setBusiness($business);
        $program->setTitle($title);
        $program->setRewardDescription('Recompensa de prueba');
        $program->setRequiredStamps(5);
        $program->setOneStampPerDay(false);
        $program->setIsActive(true);

        $this->em->persist($program);
        $this->em->flush();

        return $program;
    }

    private function createCustomer(string $phone): Customer
    {
        $customer = new Customer();
        $customer->setName('Cliente ' . $phone);
        $customer->setPhone($phone);

        $this->em->persist($customer);
        $this->em->flush();

        return $customer;
    }

    private function createCard(Business $business, RewardProgram $program, Customer $customer, \DateTimeImmutable $createdAt): LoyaltyCard
    {
        $card = new LoyaltyCard();
        $card->setBusiness($business);
        $card->setProgram($program);
        $card->setCustomer($customer);
        $card->setCreatedAt($createdAt);
        $card->setLastActivityAt($createdAt);

        $this->em->persist($card);
        $this->em->flush();

        return $card;
    }

    private function addTransaction(LoyaltyCard $card, string $type, int $delta, \DateTimeImmutable $createdAt): void
    {
        $tx = new StampTransaction();
        $tx->setLoyaltyCard($card);
        $tx->setType($type);
        $tx->setStampsDelta($delta);
        $tx->setCreatedAt($createdAt);

        $this->em->persist($tx);
        $this->em->flush();
    }
}
