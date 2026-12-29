<?php

namespace App\Tests\Functional;

use App\Entity\Business;
use App\Entity\Customer;
use App\Entity\LoyaltyCard;
use App\Entity\RewardProgram;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;
use Symfony\Component\PasswordHasher\Hasher\UserPasswordHasherInterface;

/**
 * Pruebas de las secciones "Programas" y "Clientes" del panel de negocio, separadas del
 * resumen (`/dashboard`) a partir de la reestructuración que movió la cuadrícula de
 * programas a `/dashboard/programas` y añadió `/dashboard/clientes` (lista, gráficas
 * -reutilizando `AnalyticsController`- y configuración de qué datos pedir al registro).
 *
 * Usa `loyalty_qr_test` (ver `CriticalFlowsTest` para la convención de aislamiento).
 */
class BusinessClientsAndProgramsTest extends WebTestCase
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
    }

    public function testDashboardNoLongerShowsProgramsGridButProgramsPageDoes(): void
    {
        $business = $this->createBusiness('negocio-programas@example.com');
        $this->createProgram($business);
        $this->client->loginUser($business);

        $this->client->request('GET', '/dashboard');
        $this->assertResponseIsSuccessful();
        $dashboardContent = (string) $this->client->getResponse()->getContent();
        $this->assertStringNotContainsString('Programas de Recompensa', $dashboardContent);
        $this->assertStringContainsString('/dashboard/programas', $dashboardContent);

        $this->client->request('GET', '/dashboard/programas');
        $this->assertResponseIsSuccessful();
        $programsContent = (string) $this->client->getResponse()->getContent();
        $this->assertStringContainsString('Programas de Recompensa', $programsContent);
        $this->assertStringContainsString('dash-qr-frame--lg', $programsContent);
    }

    public function testSummaryCountsOnlyActivePrograms(): void
    {
        $business = $this->createBusiness('conteo-programas@example.com');
        $this->createProgram($business);
        $archived = $this->createProgram($business);
        $archived->setIsActive(false);
        $this->em->flush();
        $this->client->loginUser($business);

        $this->client->request('GET', '/dashboard/live-data');
        $json = json_decode((string) $this->client->getResponse()->getContent(), true, 512, JSON_THROW_ON_ERROR);
        $this->assertSame(1, $json['stats']['programs'], 'Los programas archivados no cuentan en el resumen.');

        $crawler = $this->client->request('GET', '/dashboard');
        $this->assertSame('1', trim($crawler->filter('[data-live-stat="programs"]')->text()));
    }

    public function testClientsListShowsCustomerWithLinkToDetail(): void
    {
        $business = $this->createBusiness('negocio-clientes@example.com');
        $program = $this->createProgram($business);
        $card = $this->createCardWithCustomer($business, $program, 'cliente-detalle@example.com');

        $this->client->loginUser($business);
        $this->client->request('GET', '/dashboard/clientes');
        $this->assertResponseIsSuccessful();

        $content = (string) $this->client->getResponse()->getContent();
        $this->assertStringContainsString($card->getCustomer()->getName(), $content);
        $this->assertStringContainsString('/dashboard/clientes/' . $card->getCustomer()->getId(), $content);
    }

    public function testClientDetailPageShowsRegistrationDataAndCards(): void
    {
        $business = $this->createBusiness('negocio-detalle@example.com');
        $program = $this->createProgram($business);
        $card = $this->createCardWithCustomer($business, $program, 'cliente-ficha@example.com');

        $this->client->loginUser($business);
        $this->client->request('GET', '/dashboard/clientes/' . $card->getCustomer()->getId());
        $this->assertResponseIsSuccessful();

        $content = (string) $this->client->getResponse()->getContent();
        $this->assertStringContainsString($card->getCustomer()->getPhone(), $content);
        $this->assertStringContainsString($program->getTitle(), $content);
        $this->assertStringContainsString('Cliente Nuevo', $content);
    }

    public function testClientsListShowsAndFiltersNewFrequentAndLoyalTiersPerBusiness(): void
    {
        $business = $this->createBusiness('negocio-niveles@example.com');
        $otherBusiness = $this->createBusiness('negocio-otro@example.com');
        $program = $this->createProgram($business);
        $otherProgram = $this->createProgram($otherBusiness);

        $now = new \DateTimeImmutable();

        $newCard = $this->createCardWithCustomer($business, $program, 'nuevo@example.com', 'Cliente Reciente');
        $newCard->setCreatedAt($now->modify('-10 days'));
        $newCard->setLastActivityAt($now);

        $frequentCard = $this->createCardWithCustomer($business, $program, 'frecuente@example.com', 'Cliente Frecuente');
        $frequentCard->setCreatedAt($now->modify('-45 days'));
        $frequentCard->setLastActivityAt($now);

        $loyalCard = $this->createCardWithCustomer($business, $program, 'leal@example.com', 'Cliente Leal');
        $loyalCard->setCreatedAt($now->modify('-4 months'));
        $loyalCard->setLastActivityAt($now);

        // El mismo cliente Leal se inscribe hoy en otro negocio: en el otro negocio debe ser Nuevo.
        $otherCard = new LoyaltyCard();
        $otherCard->setBusiness($otherBusiness);
        $otherCard->setProgram($otherProgram);
        $otherCard->setCustomer($loyalCard->getCustomer());
        $otherCard->setCreatedAt($now);
        $otherCard->setLastActivityAt($now);
        $this->em->persist($otherCard);

        $this->em->flush();

        $this->client->loginUser($business);
        $this->client->request('GET', '/dashboard/clientes');
        $this->assertResponseIsSuccessful();
        $allContent = (string) $this->client->getResponse()->getContent();
        $this->assertStringContainsString('Nuevos (1)', $allContent);
        $this->assertStringContainsString('Frecuentes (1)', $allContent);
        $this->assertStringContainsString('Leales (1)', $allContent);
        $this->assertStringContainsString('dash-pill--tier-new', $allContent);
        $this->assertStringContainsString('dash-pill--tier-frequent', $allContent);
        $this->assertStringContainsString('dash-pill--tier-loyal', $allContent);

        // Filtrar solo Leales
        $this->client->request('GET', '/dashboard/clientes?tier=loyal');
        $this->assertResponseIsSuccessful();
        $loyalContent = (string) $this->client->getResponse()->getContent();
        $this->assertStringContainsString('Cliente Leal', $loyalContent);
        $this->assertStringNotContainsString('Cliente Reciente', $loyalContent);
        $this->assertStringNotContainsString('Cliente Frecuente', $loyalContent);

        // Filtrar solo Frecuentes
        $this->client->request('GET', '/dashboard/clientes?tier=frequent');
        $this->assertResponseIsSuccessful();
        $frequentContent = (string) $this->client->getResponse()->getContent();
        $this->assertStringContainsString('Cliente Frecuente', $frequentContent);
        $this->assertStringNotContainsString('Cliente Leal', $frequentContent);

        // En el otro negocio, el mismo cliente aparece como Nuevo, no Leal
        $this->client->loginUser($otherBusiness);
        $this->client->request('GET', '/dashboard/clientes');
        $this->assertResponseIsSuccessful();
        $otherContent = (string) $this->client->getResponse()->getContent();
        $this->assertStringContainsString('Nuevos (1)', $otherContent);
        $this->assertStringContainsString('Leales (0)', $otherContent);
    }

    /**
     * 404, no 403: `CustomerController::detail()` ni siquiera revela que el cliente existe
     * para otro negocio (ver comentario del método) — un negocio nunca debe poder confirmar
     * por este camino si un cliente ajeno existe en el sistema.
     */
    public function testClientDetailPageIsNotFoundForCustomerOfAnotherBusiness(): void
    {
        $businessA = $this->createBusiness('negocio-a@example.com');
        $businessB = $this->createBusiness('negocio-b@example.com');
        $programB = $this->createProgram($businessB);
        $cardB = $this->createCardWithCustomer($businessB, $programB, 'cliente-ajeno@example.com');

        $this->client->loginUser($businessA);
        $this->client->request('GET', '/dashboard/clientes/' . $cardB->getCustomer()->getId());
        $this->assertResponseStatusCodeSame(404);
    }

    public function testUpdatingRegistrationSettingsPersistsAskFields(): void
    {
        $business = $this->createBusiness('negocio-config@example.com');
        $this->client->loginUser($business);

        $crawler = $this->client->request('GET', '/dashboard/clientes?tab=settings');
        $this->assertResponseIsSuccessful();

        $form = $crawler->selectButton('Guardar')->form([
            'ask_email' => 'required',
            'ask_sex' => 'optional',
            'ask_birthdate' => 'off',
        ]);
        $this->client->submit($form);
        $this->assertResponseRedirects('/dashboard/clientes?tab=settings');

        $reloaded = $this->em->getRepository(Business::class)->find($business->getId());
        $this->assertSame('required', $reloaded->getAskEmail());
        $this->assertSame('optional', $reloaded->getAskSex());
        $this->assertSame('off', $reloaded->getAskBirthdate());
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

    private function createCardWithCustomer(
        Business $business,
        RewardProgram $program,
        string $email,
        string $name = 'Cliente de prueba',
    ): LoyaltyCard {
        $customer = new Customer();
        $customer->setName($name);
        $customer->setPhone(str_pad((string) (crc32($email) % 10000000000), 10, '5', STR_PAD_LEFT));
        $customer->setEmail($email);
        $this->em->persist($customer);

        $card = new LoyaltyCard();
        $card->setBusiness($business);
        $card->setCustomer($customer);
        $card->setProgram($program);
        $this->em->persist($card);

        $this->em->flush();

        return $card;
    }
}
