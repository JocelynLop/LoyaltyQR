<?php

namespace App\Tests\Functional;

use App\Entity\Business;
use App\Entity\Customer;
use App\Entity\CustomerDevice;
use App\Entity\RewardProgram;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;
use Symfony\Component\PasswordHasher\Hasher\UserPasswordHasherInterface;

/**
 * Portal del QR (`/p/{token}`) con un WhatsApp que YA existe: el nombre debe coincidir con
 * el registrado para entrar, y los datos del cliente nunca se sobrescriben. Regresión del
 * robo de cuenta detectado en QA (con solo el teléfono se entraba y se cambiaba el nombre).
 *
 * Usa `loyalty_qr_test` (ver `CriticalFlowsTest` para la convención de aislamiento).
 */
class CustomerPortalIdentityTest extends WebTestCase
{
    private KernelBrowser $client;
    private EntityManagerInterface $em;

    protected function setUp(): void
    {
        $this->client = static::createClient();
        $this->em = static::getContainer()->get(EntityManagerInterface::class);

        $conn = $this->em->getConnection();
        $conn->executeStatement('SET FOREIGN_KEY_CHECKS=0');
        foreach (['customer_device', 'stamp_transaction', 'loyalty_card', 'reward_program', 'customer', 'business'] as $table) {
            $conn->executeStatement("TRUNCATE TABLE {$table}");
        }
        $conn->executeStatement('SET FOREIGN_KEY_CHECKS=1');

        static::getContainer()->get('cache.rate_limiter')->clear();
    }

    public function testExistingPhoneWithDifferentNameIsRejectedAndDataUntouched(): void
    {
        $program = $this->createProgram($this->createBusiness('identidad-a@example.com'));
        $victim = $this->createCustomer('5530000001', 'Beto Real', null);

        $this->submitPortal($program, ['name' => 'Impostor', 'phone' => '5530000001', 'email' => 'impostor@example.com']);

        $this->assertResponseIsSuccessful();
        $this->assertStringContainsString('ya está registrado con otro nombre', (string) $this->client->getResponse()->getContent());
        $this->assertNull($this->client->getCookieJar()->get('lq_customer_device'), 'No debe abrirse sesión.');

        $this->em->clear();
        $reloaded = $this->em->getRepository(Customer::class)->find($victim->getId());
        $this->assertSame('Beto Real', $reloaded->getName());
        $this->assertNull($reloaded->getEmail(), 'Tampoco debe poder asignarle un correo.');
        $this->assertSame(0, $this->em->getRepository(CustomerDevice::class)->count([]));
    }

    public function testExistingPhoneWithMatchingNameLogsInWithoutOverwritingData(): void
    {
        $program = $this->createProgram($this->createBusiness('identidad-b@example.com'));
        $customer = $this->createCustomer('5530000002', 'María López', 'maria@example.com');

        // Mismo nombre escrito distinto (sin tilde, minúsculas) + formato de teléfono distinto.
        $this->submitPortal($program, ['name' => 'maria lopez', 'phone' => '553 000 0002', 'email' => 'otro@example.com']);

        $this->assertResponseRedirects();
        $this->assertNotNull($this->client->getCookieJar()->get('lq_customer_device'));

        $this->em->clear();
        $reloaded = $this->em->getRepository(Customer::class)->find($customer->getId());
        $this->assertSame('María López', $reloaded->getName(), 'El nombre registrado no se reemplaza.');
        $this->assertSame('maria@example.com', $reloaded->getEmail(), 'El correo existente no se reemplaza.');
    }

    public function testExistingCustomerOnlyGetsEmptyFieldsFilled(): void
    {
        $program = $this->createProgram($this->createBusiness('identidad-c@example.com'));
        $customer = $this->createCustomer('5530000003', 'Caro Díaz', null);

        $this->submitPortal($program, ['name' => 'Caro Díaz', 'phone' => '5530000003', 'email' => 'caro@example.com']);
        $this->assertResponseRedirects();

        $this->em->clear();
        $this->assertSame('caro@example.com', $this->em->getRepository(Customer::class)->find($customer->getId())->getEmail());
    }

    public function testRepeatedNameMismatchesAreRateLimited(): void
    {
        $program = $this->createProgram($this->createBusiness('identidad-d@example.com'));
        $this->createCustomer('5530000004', 'Dani Real', null);

        $messages = [];
        for ($i = 0; $i < 6; $i++) {
            $this->submitPortal($program, ['name' => 'Intento ' . $i, 'phone' => '5530000004']);
            $messages[] = (string) $this->client->getResponse()->getContent();
        }

        $this->assertStringContainsString('ya está registrado con otro nombre', $messages[0]);
        $this->assertStringContainsString('Demasiados intentos', $messages[5]);
    }

    /** @param array<string, string> $fields */
    private function submitPortal(RewardProgram $program, array $fields): void
    {
        $crawler = $this->client->request('GET', '/p/' . $program->getQrToken());
        $form = $crawler->selectButton('Obtener mi tarjeta')->form();
        foreach ($fields as $name => $value) {
            $form[$name] = $value;
        }
        $this->client->submit($form);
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
        $business->setAskEmail('optional');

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

    private function createCustomer(string $phone, string $name, ?string $email): Customer
    {
        $customer = new Customer();
        $customer->setName($name);
        $customer->setPhone($phone);
        if ($email !== null) {
            $customer->setEmail($email);
        }

        $this->em->persist($customer);
        $this->em->flush();

        return $customer;
    }
}
