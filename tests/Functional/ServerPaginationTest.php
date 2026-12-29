<?php

namespace App\Tests\Functional;

use App\Entity\Business;
use App\Entity\Customer;
use App\Entity\LoyaltyCard;
use App\Entity\RewardProgram;
use App\Entity\StampTransaction;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;
use Symfony\Component\PasswordHasher\Hasher\UserPasswordHasherInterface;

/**
 * Paginación y búsqueda en el servidor (optimización 2026-12-27): Resumen (10 tarjetas por
 * página vía `/dashboard/live-data`), Clientes e Inactivos (50 por página), y los totales de
 * Movimientos calculados en SQL. Antes estas pantallas cargaban todas las tarjetas del negocio.
 *
 * Usa `loyalty_qr_test` (ver `CriticalFlowsTest` para la convención de aislamiento).
 */
class ServerPaginationTest extends WebTestCase
{
    private KernelBrowser $client;
    private EntityManagerInterface $em;
    private int $phoneSeq = 0;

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
    }

    public function testSummaryPaginatesAndSearchesOnTheServer(): void
    {
        $business = $this->createBusiness('resumen-paginado@example.com');
        $program = $this->createProgram($business);
        $cards = [];
        for ($i = 1; $i <= 12; $i++) {
            $cards[] = $this->createCard($business, $program, sprintf('Cliente Resumen %02d', $i));
        }
        $this->em->flush();
        $this->client->loginUser($business);

        // Carga inicial: solo la página 1 (10 más recientes), pero el KPI cuenta las 12.
        $crawler = $this->client->request('GET', '/dashboard');
        $this->assertResponseIsSuccessful();
        $this->assertCount(10, $crawler->filter('#dashCardsLiveContainer tr[data-card-id]'));
        $this->assertSame('12', trim($crawler->filter('[data-live-stat="cards"]')->text()));
        $this->assertSame('2', $crawler->filter('#dashCardsLiveSection')->attr('data-total-pages'));
        $this->assertSame((string) $cards[11]->getId(), $crawler->filter('#dashCardsLiveContainer tr[data-card-id]')->first()->attr('data-card-id'));

        // Página 2: las 2 más antiguas.
        $json = $this->liveData(['page' => 2]);
        $this->assertSame(2, $json['pagination']['page']);
        $this->assertSame(12, $json['pagination']['matched']);
        $this->assertSame(12, $json['stats']['cards']);
        $this->assertSame(2, substr_count($json['cardsHtml'], '<tr data-card-id='));
        $this->assertStringContainsString('Cliente Resumen 01', $json['cardsHtml']);

        // Búsqueda: una coincidencia, aunque esté fuera de la página 1.
        $json = $this->liveData(['q' => 'Resumen 02']);
        $this->assertSame(1, $json['pagination']['matched']);
        $this->assertSame(1, $json['pagination']['totalPages']);
        $this->assertSame(1, substr_count($json['cardsHtml'], '<tr data-card-id='));
        $this->assertStringContainsString('Cliente Resumen 02', $json['cardsHtml']);

        // Sin resultados: mensaje de búsqueda, no el de "todavía no hay clientes".
        $json = $this->liveData(['q' => 'no-existe-xyz']);
        $this->assertSame(0, $json['pagination']['matched']);
        $this->assertStringContainsString('No se encontraron clientes con ese criterio', $json['cardsHtml']);

        // Página fuera de rango: se corrige a la última válida.
        $json = $this->liveData(['page' => 99]);
        $this->assertSame(2, $json['pagination']['page']);

        // La firma cambia con la página: el polling de otra página no recibe "sin cambios".
        $page1 = $this->liveData(['page' => 1]);
        $this->assertNotSame($page1['signature'], $this->liveData(['page' => 2])['signature']);
        $same = $this->liveData(['page' => 1, 'since' => $page1['signature']]);
        $this->assertFalse($same['changed']);
    }

    public function testClientsListPaginatesFiftyPerPage(): void
    {
        $business = $this->createBusiness('clientes-paginado@example.com');
        $program = $this->createProgram($business);
        for ($i = 1; $i <= 51; $i++) {
            $this->createCard($business, $program, sprintf('Cliente Lista %02d', $i));
        }
        $this->em->flush();
        $this->client->loginUser($business);

        $this->client->request('GET', '/dashboard/clientes');
        $this->assertResponseIsSuccessful();
        $content = (string) $this->client->getResponse()->getContent();
        $this->assertSame(50, substr_count($content, 'Ver información'));
        $this->assertStringContainsString('51 clientes', $content);
        $this->assertStringContainsString('Página 1 de 2', $content);
        $this->assertStringContainsString($program->getTitle(), $content);

        $this->client->request('GET', '/dashboard/clientes?page=2');
        $this->assertSame(1, substr_count((string) $this->client->getResponse()->getContent(), 'Ver información'));

        // La búsqueda filtra antes de paginar y conserva el texto en los enlaces.
        $this->client->request('GET', '/dashboard/clientes?q=Lista%2007');
        $content = (string) $this->client->getResponse()->getContent();
        $this->assertSame(1, substr_count($content, 'Ver información'));
        $this->assertStringContainsString('Cliente Lista 07', $content);
    }

    public function testInactiveCustomersPaginateAndKeepTotal(): void
    {
        $business = $this->createBusiness('inactivos-paginado@example.com');
        $program = $this->createProgram($business);
        $old = new \DateTimeImmutable('-40 days');
        for ($i = 1; $i <= 51; $i++) {
            $card = $this->createCard($business, $program, sprintf('Cliente Inactivo %02d', $i));
            $card->setCreatedAt($old);
            $card->setLastActivityAt($old);
        }
        // Una tarjeta activa (movimiento hoy) no debe contar aunque su alta sea vieja.
        $active = $this->createCard($business, $program, 'Cliente Activo');
        $active->setCreatedAt($old);
        $active->setLastActivityAt($old);
        $this->addTransaction($active, 'earn', 1, new \DateTimeImmutable());
        $this->em->flush();
        $this->client->loginUser($business);

        $this->client->request('GET', '/dashboard/inactivos?days=30');
        $this->assertResponseIsSuccessful();
        $content = (string) $this->client->getResponse()->getContent();
        $this->assertStringContainsString('Clientes encontrados (51)', $content);
        $this->assertSame(50, substr_count($content, 'inact-days-badge"'));
        $this->assertStringNotContainsString('Cliente Activo', $content);

        $this->client->request('GET', '/dashboard/inactivos?days=30&page=2');
        $this->assertSame(1, substr_count((string) $this->client->getResponse()->getContent(), 'inact-days-badge"'));

        $json = $this->liveData([]);
        $this->assertSame(51, $json['stats']['inactive']);
    }

    public function testMovementsTotalsAreComputedPerDayInSql(): void
    {
        $business = $this->createBusiness('movimientos-sql@example.com');
        $program = $this->createProgram($business);
        $card = $this->createCard($business, $program, 'Cliente Movimientos');
        $today = new \DateTimeImmutable('today 10:00');
        $this->addTransaction($card, 'earn', 1, $today);
        $this->addTransaction($card, 'earn', 2, $today->modify('+1 hour'));
        $this->addTransaction($card, 'redeem', -10, $today->modify('+2 hours'));
        $this->addTransaction($card, 'earn', 1, $today->modify('-1 day'));

        // Movimiento de otro negocio: nunca debe sumarse.
        $other = $this->createBusiness('movimientos-otro@example.com');
        $this->addTransaction($this->createCard($other, $this->createProgram($other), 'Otro'), 'earn', 5, $today);
        $this->em->flush();
        $this->client->loginUser($business);

        $crawler = $this->client->request('GET', '/dashboard/movimientos?mode=all');
        $this->assertResponseIsSuccessful();
        $stats = $crawler->filter('.dash-stat-value')->each(static fn ($n): string => trim($n->text()));
        $this->assertSame(['4', '+4', '1', '2'], array_slice($stats, 0, 4), 'Movimientos, sellos, canjes y días activos.');

        $this->client->request('GET', '/dashboard/movimientos?mode=day&day=' . $today->format('Y-m-d'));
        $crawler = $this->client->getCrawler();
        $stats = $crawler->filter('.dash-stat-value')->each(static fn ($n): string => trim($n->text()));
        $this->assertSame(['3', '+3', '1', '1'], array_slice($stats, 0, 4));
    }

    /** @param array<string, scalar> $query */
    private function liveData(array $query): array
    {
        $this->client->request('GET', '/dashboard/live-data?' . http_build_query($query));
        $this->assertResponseIsSuccessful();

        return json_decode((string) $this->client->getResponse()->getContent(), true, 512, JSON_THROW_ON_ERROR);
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

    private function createProgram(Business $business): RewardProgram
    {
        $program = new RewardProgram();
        $program->setBusiness($business);
        $program->setTitle('Programa ' . substr(md5(uniqid('', true)), 0, 6));
        $program->setRewardDescription('Recompensa de prueba');
        $program->setRequiredStamps(10);
        $program->setIsActive(true);

        $this->em->persist($program);
        $this->em->flush();

        return $program;
    }

    private function createCard(Business $business, RewardProgram $program, string $name): LoyaltyCard
    {
        $customer = new Customer();
        $customer->setName($name);
        $customer->setPhone(sprintf('55%08d', ++$this->phoneSeq));
        $this->em->persist($customer);

        $card = new LoyaltyCard();
        $card->setBusiness($business);
        $card->setCustomer($customer);
        $card->setProgram($program);
        $this->em->persist($card);
        // Flush por tarjeta para que los ids sigan el orden de alta (el Resumen ordena por id).
        $this->em->flush();

        return $card;
    }

    private function addTransaction(LoyaltyCard $card, string $type, int $delta, \DateTimeImmutable $at): void
    {
        $tx = (new StampTransaction())
            ->setLoyaltyCard($card)
            ->setType($type)
            ->setStampsDelta($delta)
            ->setCreatedAt($at);
        $this->em->persist($tx);
    }
}
