<?php

namespace App\Tests\Functional;

use App\Entity\Business;
use App\Entity\Customer;
use App\Entity\LoyaltyCard;
use App\Entity\Plan;
use App\Entity\RewardProgram;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;
use Symfony\Component\PasswordHasher\Hasher\UserPasswordHasherInterface;

/**
 * Límite de clientes del plan (`Business::getCustomerLimit()`, aplicado por `PlanLimitService`
 * en el portal `/p/{token}`). Regresión del bug reportado: un plan con límite de 10 clientes
 * dejaba vincular más de 10, porque el límite se guardaba pero nunca se validaba.
 *
 * Usa `loyalty_qr_test` (ver `CriticalFlowsTest` para la convención de aislamiento).
 */
class CustomerLimitTest extends WebTestCase
{
    private KernelBrowser $client;
    private EntityManagerInterface $em;

    protected function setUp(): void
    {
        $this->client = static::createClient();
        $this->em = static::getContainer()->get(EntityManagerInterface::class);

        $conn = $this->em->getConnection();
        $conn->executeStatement('SET FOREIGN_KEY_CHECKS=0');
        foreach (
            ['customer_device', 'stamp_transaction', 'loyalty_card', 'reward_program', 'customer', 'business', 'plan'] as $table
        ) {
            $conn->executeStatement("TRUNCATE TABLE {$table}");
        }
        $conn->executeStatement('SET FOREIGN_KEY_CHECKS=1');

        static::getContainer()->get('cache.rate_limiter')->clear();
    }

    public function testPlanCustomerLimitBlocksNewCustomersOnceReached(): void
    {
        $business = $this->createBusiness('limite-plan@example.com', customerLimit: 2);
        $program = $this->createProgram($business);

        $this->registerFromPortal($program, 'Cliente Uno', '5520000001');
        $this->assertResponseRedirects();
        $this->registerFromPortal($program, 'Cliente Dos', '5520000002');
        $this->assertResponseRedirects();

        // El tercero ya no cabe: se queda en el formulario con el aviso y no se crea nada.
        $this->registerFromPortal($program, 'Cliente Tres', '5520000003');
        $this->assertResponseIsSuccessful();
        $this->assertStringContainsString('no está aceptando clientes nuevos', (string) $this->client->getResponse()->getContent());

        $this->assertSame(2, $this->em->getRepository(LoyaltyCard::class)->count(['business' => $business]));
        $this->assertNull(
            $this->em->getRepository(Customer::class)->findOneBy(['phone' => '5520000003']),
            'No debe quedar un Customer huérfano del intento rechazado.',
        );
    }

    public function testExistingCustomerOfBusinessIsNeverBlockedByLimit(): void
    {
        $business = $this->createBusiness('limite-existente@example.com', customerLimit: 1);
        $programA = $this->createProgram($business);
        $programB = $this->createProgram($business);

        $customer = $this->createCustomer('5520000010', 'Cliente Fiel');
        $this->createCard($business, $programA, $customer);

        // Negocio lleno (1/1), pero es su cliente: puede re-registrarse desde otro dispositivo...
        $this->registerFromPortal($programA, 'Cliente Fiel', '5520000010', keepSession: true);
        $this->assertResponseRedirects();

        // ...y sacar tarjeta de un segundo programa del mismo negocio (no suma al conteo).
        $this->client->request('GET', '/p/' . $programB->getQrToken());
        $this->assertResponseRedirects();

        $this->assertSame(2, $this->em->getRepository(LoyaltyCard::class)->count(['customer' => $customer]));
    }

    public function testLoggedInCustomerFromAnotherBusinessIsBlockedWhenFull(): void
    {
        $fullBusiness = $this->createBusiness('limite-lleno@example.com', customerLimit: 1);
        $fullProgram = $this->createProgram($fullBusiness);
        $this->createCard($fullBusiness, $fullProgram, $this->createCustomer('5520000020', 'Ya Ocupa'));

        $otherBusiness = $this->createBusiness('limite-otro@example.com', customerLimit: null);
        $otherProgram = $this->createProgram($otherBusiness);

        // Se registra en un negocio sin límite (queda con sesión/dispositivo recordado)...
        $this->registerFromPortal($otherProgram, 'Cliente Nuevo', '5520000021', keepSession: true);
        $this->assertResponseRedirects();

        // ...y al escanear el QR del negocio lleno ya no recibe tarjeta ni formulario.
        $this->client->request('GET', '/p/' . $fullProgram->getQrToken());
        $this->assertResponseIsSuccessful();
        $content = (string) $this->client->getResponse()->getContent();
        $this->assertStringContainsString('no está aceptando clientes nuevos', $content);
        $this->assertStringNotContainsString('Obtener mi tarjeta', $content);

        $this->assertSame(1, $this->em->getRepository(LoyaltyCard::class)->count(['business' => $fullBusiness]));
    }

    public function testCustomersOfOtherBusinessesDoNotCountTowardsLimit(): void
    {
        $other = $this->createBusiness('limite-ajeno@example.com', customerLimit: null);
        $otherProgram = $this->createProgram($other);
        for ($i = 0; $i < 3; $i++) {
            $this->createCard($other, $otherProgram, $this->createCustomer('552000003' . $i, 'Ajeno ' . $i));
        }

        $business = $this->createBusiness('limite-propio@example.com', customerLimit: 1);
        $program = $this->createProgram($business);

        $this->registerFromPortal($program, 'Primer Cliente', '5520000040');
        $this->assertResponseRedirects();
        $this->assertSame(1, $this->em->getRepository(LoyaltyCard::class)->count(['business' => $business]));
    }

    public function testAccountPageShowsCustomerUsageAgainstLimit(): void
    {
        $business = $this->createBusiness('limite-cuenta@example.com', customerLimit: 1);
        $program = $this->createProgram($business);
        $this->createCard($business, $program, $this->createCustomer('5520000050', 'Único'));

        $this->client->loginUser($business, 'main');
        $this->client->request('GET', '/dashboard/cuenta?tab=subscription');
        $this->assertResponseIsSuccessful();
        $content = (string) $this->client->getResponse()->getContent();
        $this->assertStringContainsString('1 / 1 clientes', $content);
        $this->assertStringContainsString('Llegaste al límite de clientes', $content);
    }

    public function testSuspendedBusinessDoesNotAcceptNewCustomersButKeepsExistingOnes(): void
    {
        $business = $this->createBusiness('limite-suspendido@example.com', customerLimit: null);
        $program = $this->createProgram($business);
        $this->createCard($business, $program, $this->createCustomer('5520000060', 'Cliente Previo'));
        $business->setSuspended(true);
        $this->em->flush();

        $this->registerFromPortal($program, 'Cliente Nuevo', '5520000061');
        $this->assertResponseIsSuccessful();
        $this->assertStringContainsString('no está aceptando clientes nuevos', (string) $this->client->getResponse()->getContent());
        $this->assertNull($this->em->getRepository(Customer::class)->findOneBy(['phone' => '5520000061']));

        // El cliente que ya tenía tarjeta sigue pudiendo abrirla desde el QR.
        $this->registerFromPortal($program, 'Cliente Previo', '5520000060');
        $this->assertResponseRedirects();
    }

    public function testExpiredSubscriptionDoesNotAcceptNewCustomers(): void
    {
        $business = $this->createBusiness('limite-vencido@example.com', customerLimit: null);
        $program = $this->createProgram($business);
        $business->setSubscriptionExpiresAt(new \DateTimeImmutable('-1 day'));
        $this->em->flush();

        $this->registerFromPortal($program, 'Cliente Nuevo', '5520000070');
        $this->assertResponseIsSuccessful();
        $this->assertStringContainsString('no está aceptando clientes nuevos', (string) $this->client->getResponse()->getContent());
        $this->assertSame(0, $this->em->getRepository(LoyaltyCard::class)->count(['business' => $business]));
    }

    private function registerFromPortal(RewardProgram $program, string $name, string $phone, bool $keepSession = false): void
    {
        $crawler = $this->client->request('GET', '/p/' . $program->getQrToken());
        $this->assertResponseIsSuccessful();

        $form = $crawler->selectButton('Obtener mi tarjeta')->form();
        $form['name'] = $name;
        $form['phone'] = $phone;
        $this->client->submit($form);

        // Cada registro deja al cliente logueado; se limpia para que el siguiente sea un visitante nuevo.
        if (!$keepSession && $this->client->getResponse()->isRedirect()) {
            $this->client->getCookieJar()->clear();
        }
    }

    private function createBusiness(string $email, ?int $customerLimit): Business
    {
        $hasher = static::getContainer()->get(UserPasswordHasherInterface::class);

        $business = new Business();
        $business->setUsername((string) strstr($email, '@', true));
        $business->setEmail($email);
        $business->setBusinessName('Negocio ' . substr(md5($email), 0, 6));
        $business->setWhatsapp('2291234567');
        $business->setPrimaryColor('#1e3a8a');
        $business->setPassword($hasher->hashPassword($business, 'password123'));

        if ($customerLimit !== null) {
            $plan = new Plan();
            $plan->setName('Plan ' . $customerLimit . ' ' . substr(md5($email), 0, 4));
            $plan->setMonthlyCost('99.00');
            $plan->setCustomerLimit($customerLimit);
            $this->em->persist($plan);
            $business->setPlan($plan);
        }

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
        $program->setRequiredStamps(5);
        $program->setOneStampPerDay(false);
        $program->setIsActive(true);

        $this->em->persist($program);
        $this->em->flush();

        return $program;
    }

    private function createCustomer(string $phone, string $name): Customer
    {
        $customer = new Customer();
        $customer->setName($name);
        $customer->setPhone($phone);

        $this->em->persist($customer);
        $this->em->flush();

        return $customer;
    }

    private function createCard(Business $business, RewardProgram $program, Customer $customer): LoyaltyCard
    {
        $card = new LoyaltyCard();
        $card->setBusiness($business);
        $card->setProgram($program);
        $card->setCustomer($customer);

        $this->em->persist($card);
        $this->em->flush();

        return $card;
    }
}
