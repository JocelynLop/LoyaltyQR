<?php

namespace App\Tests\Functional;

use App\Entity\Business;
use App\Entity\Customer;
use App\Entity\CustomerDevice;
use App\Entity\LoyaltyCard;
use App\Entity\RewardProgram;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Bundle\FrameworkBundle\Test\MailerAssertionsTrait;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;
use Symfony\Component\PasswordHasher\Hasher\UserPasswordHasherInterface;

/**
 * Pruebas del acceso directo de clientes (`/acceso` con nombre + correo o teléfono, sin
 * enlace por correo) y de la revocación del dispositivo recordado al cerrar sesión.
 *
 * Usa `loyalty_qr_test` (ver `CriticalFlowsTest` para la convención de aislamiento).
 */
class CustomerAccessTest extends WebTestCase
{
    use MailerAssertionsTrait;

    private \Symfony\Bundle\FrameworkBundle\KernelBrowser $client;
    private EntityManagerInterface $em;

    protected function setUp(): void
    {
        $this->client = static::createClient();
        $this->em = static::getContainer()->get(EntityManagerInterface::class);

        $conn = $this->em->getConnection();
        $conn->executeStatement('SET FOREIGN_KEY_CHECKS=0');
        foreach (
            ['customer_device', 'stamp_transaction', 'loyalty_card', 'reward_program', 'customer', 'business'] as $table
        ) {
            $conn->executeStatement("TRUNCATE TABLE {$table}");
        }
        $conn->executeStatement('SET FOREIGN_KEY_CHECKS=1');

        static::getContainer()->get('cache.rate_limiter')->clear();
    }

    public function testLoginWithNameAndEmailLogsInDirectlyWithoutSendingEmail(): void
    {
        $business = $this->createBusiness('cafe-acceso@example.com', 'password123');
        $program = $this->createProgram($business, requiredStamps: 5);
        $customer = $this->createCustomer('5511110000', 'maria@example.com', 'María López');
        $this->createCard($business, $program, $customer);

        $crawler = $this->client->request('GET', '/acceso');
        $this->assertResponseIsSuccessful();

        // Acepta diferencias de mayúsculas/tildes en el nombre y entra directo sin mandar correo.
        $form = $crawler->selectButton('Entrar a mis tarjetas')->form([
            'name' => 'maria lopez',
            'identifier' => 'MARIA@example.com',
        ]);
        $this->client->submit($form);
        $this->assertResponseRedirects('/mi-tarjeta');
        self::assertEmailCount(0);

        $deviceCookie = $this->client->getCookieJar()->get('lq_customer_device');
        $this->assertNotNull($deviceCookie, 'El acceso directo debe emitir la cookie de dispositivo recordado.');

        $this->client->followRedirect();
        $this->assertResponseIsSuccessful();
        $content = (string) $this->client->getResponse()->getContent();
        $this->assertStringContainsString('Salir', $content);
        $this->assertStringContainsString($business->getBusinessName(), $content);
        $this->assertStringContainsString($program->getTitle(), $content);

        $deviceCount = $this->em->getRepository(CustomerDevice::class)->count(['customer' => $customer]);
        $this->assertSame(1, $deviceCount);
    }

    public function testLoginWithNameAndPhoneLogsInDirectly(): void
    {
        $business = $this->createBusiness('barber-acceso@example.com', 'password123');
        $program = $this->createProgram($business, requiredStamps: 4);
        $customer = $this->createCustomer('2291234567', null, 'Carlos Ruiz');
        $this->createCard($business, $program, $customer);

        $crawler = $this->client->request('GET', '/acceso');
        $form = $crawler->selectButton('Entrar a mis tarjetas')->form([
            'name' => 'Carlos Ruiz',
            'identifier' => '229-123-4567',
        ]);
        $this->client->submit($form);
        $this->assertResponseRedirects('/mi-tarjeta');

        $this->client->followRedirect();
        $this->assertResponseIsSuccessful();
        $this->assertStringContainsString($business->getBusinessName(), (string) $this->client->getResponse()->getContent());
    }

    public function testLoginWithWrongNameIsRejected(): void
    {
        $this->createCustomer('5511110002', 'cliente@example.com', 'Ana Torres');

        $crawler = $this->client->request('GET', '/acceso');
        $form = $crawler->selectButton('Entrar a mis tarjetas')->form([
            'name' => 'Otro Nombre',
            'identifier' => 'cliente@example.com',
        ]);
        $this->client->submit($form);

        $this->assertResponseIsSuccessful();
        $this->assertStringContainsString('No encontramos una cuenta', (string) $this->client->getResponse()->getContent());
        $this->assertNull($this->client->getCookieJar()->get('lq_customer_device'));
    }

    public function testLegacyMagicLinkAndCounterLinkRoutesRedirectCleanly(): void
    {
        $this->client->request('GET', '/acceso/confirmar/' . str_repeat('a', 64));
        $this->assertResponseRedirects('/acceso');

        $this->client->request('GET', '/acceso/vincular');
        $this->assertResponseRedirects('/acceso');

        $business = $this->createBusiness('negocio-legado@example.com', 'password123');
        $this->client->loginUser($business);
        $this->client->request('GET', '/dashboard/vincular-cliente');
        $this->assertResponseRedirects('/dashboard/clientes');
    }

    public function testLogoutRevokesDeviceSoOldCookieNoLongerAuthenticates(): void
    {
        $business = $this->createBusiness('negocio-logout@example.com', 'password123');
        $program = $this->createProgram($business, requiredStamps: 5);

        $crawler = $this->client->request('GET', '/p/' . $program->getQrToken());
        $form = $crawler->selectButton('Obtener mi tarjeta')->form();
        $form['name'] = 'Cliente Logout';
        $form['phone'] = '5511110006';
        $this->client->submit($form);
        $this->assertResponseRedirects();

        $deviceCookieBefore = $this->client->getCookieJar()->get('lq_customer_device');
        $this->assertNotNull($deviceCookieBefore);

        $this->client->request('GET', '/logout');

        $this->client->getCookieJar()->set($deviceCookieBefore);
        $this->client->request('GET', '/mi-tarjeta');
        $this->assertResponseIsSuccessful();
        $this->assertStringContainsString('Necesitas iniciar sesión', (string) $this->client->getResponse()->getContent());
    }

    private function createBusiness(string $email, string $plainPassword): Business
    {
        $hasher = static::getContainer()->get(UserPasswordHasherInterface::class);

        $business = new Business();
        $business->setUsername((string) strstr($email, '@', true));
        $business->setEmail($email);
        $business->setBusinessName('Negocio ' . substr(md5($email), 0, 6));
        $business->setWhatsapp('2291234567');
        $business->setPrimaryColor('#1e3a8a');
        $business->setPassword($hasher->hashPassword($business, $plainPassword));

        $this->em->persist($business);
        $this->em->flush();

        return $business;
    }

    private function createProgram(Business $business, int $requiredStamps): RewardProgram
    {
        $program = new RewardProgram();
        $program->setBusiness($business);
        $program->setTitle('Programa ' . substr(md5(uniqid('', true)), 0, 6));
        $program->setRewardDescription('Recompensa de prueba');
        $program->setRequiredStamps($requiredStamps);
        $program->setOneStampPerDay(false);
        $program->setIsActive(true);

        $this->em->persist($program);
        $this->em->flush();

        return $program;
    }

    private function createCustomer(string $phone, ?string $email, string $name): Customer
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
