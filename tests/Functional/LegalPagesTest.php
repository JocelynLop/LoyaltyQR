<?php

namespace App\Tests\Functional;

use App\Entity\Business;
use App\Entity\PaymentSettings;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;
use Symfony\Component\PasswordHasher\Hasher\UserPasswordHasherInterface;

/**
 * Pruebas de las páginas legales públicas (F8: `/terminos`, `/privacidad` —
 * `LegalController`) y de que el aviso de responsabilidad de pagos que el admin escribe
 * (`PaymentSettings::termsText`) realmente se muestre al negocio en `/dashboard/cuenta`
 * (antes quedaba guardado en BD pero nunca se renderizaba en ninguna vista).
 *
 * Usa `loyalty_qr_test` (ver `CriticalFlowsTest` para la convención de aislamiento).
 */
class LegalPagesTest extends WebTestCase
{
    private \Symfony\Bundle\FrameworkBundle\KernelBrowser $client;
    private EntityManagerInterface $em;

    protected function setUp(): void
    {
        $this->client = static::createClient();
        $this->em = static::getContainer()->get(EntityManagerInterface::class);

        $conn = $this->em->getConnection();
        $conn->executeStatement('SET FOREIGN_KEY_CHECKS=0');
        foreach (['stamp_transaction', 'loyalty_card', 'reward_program', 'customer', 'business', 'payment_settings'] as $table) {
            $conn->executeStatement("TRUNCATE TABLE {$table}");
        }
        $conn->executeStatement('SET FOREIGN_KEY_CHECKS=1');

        static::getContainer()->get('cache.rate_limiter')->clear();
    }

    public function testTermsPageRenders(): void
    {
        $this->client->request('GET', '/terminos');
        $this->assertResponseIsSuccessful();
        $this->assertStringContainsString('Términos de Servicio', (string) $this->client->getResponse()->getContent());
    }

    public function testPrivacyPageRenders(): void
    {
        $this->client->request('GET', '/privacidad');
        $this->assertResponseIsSuccessful();
        $this->assertStringContainsString('Aviso de Privacidad', (string) $this->client->getResponse()->getContent());
        $this->assertStringContainsString('ARCO', (string) $this->client->getResponse()->getContent());
    }

    public function testBusinessAccountPageShowsAdminConfiguredTermsText(): void
    {
        $business = $this->createBusiness('legal-cuenta@example.com');

        $settings = new PaymentSettings();
        $settings->setBankName('Banco de Prueba');
        $settings->setTermsText('jgorapx-sys no se hace responsable de pagos a cuentas distintas a las aquí publicadas.');
        $this->em->persist($settings);
        $this->em->flush();

        $this->client->loginUser($business);
        $this->client->request('GET', '/dashboard/cuenta?tab=subscription');
        $this->assertResponseIsSuccessful();

        $content = (string) $this->client->getResponse()->getContent();
        $this->assertStringContainsString(
            'jgorapx-sys no se hace responsable de pagos a cuentas distintas',
            $content,
            'El aviso de responsabilidad configurado por el admin debe mostrarse al negocio.',
        );
        $this->assertStringContainsString('/terminos', $content);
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
}
