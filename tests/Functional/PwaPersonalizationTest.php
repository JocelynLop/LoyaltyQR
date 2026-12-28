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
 * Pruebas del manifest/icono PWA personalizado por negocio (`PwaController` +
 * `PwaIconService`): color e icono de marca en el manifest, el icono generado con GD
 * (logotipo centrado o iniciales de respaldo), el `ETag`/304, y que las vistas de cliente
 * enlacen el manifest del negocio correcto (o el genérico cuando no hay uno en contexto).
 *
 * Requiere la extensión PHP GD (ver corrección de esta sesión: estaba deshabilitada en
 * `php.ini` y rompía también la descarga de QR en PNG de `RewardProgramController`).
 *
 * Usa `loyalty_qr_test` (ver `CriticalFlowsTest` para la convención de aislamiento).
 */
class PwaPersonalizationTest extends WebTestCase
{
    private \Symfony\Bundle\FrameworkBundle\KernelBrowser $client;
    private EntityManagerInterface $em;

    /** @var list<string> Rutas absolutas de logos de prueba a borrar en tearDown. */
    private array $testLogoFiles = [];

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

    protected function tearDown(): void
    {
        foreach ($this->testLogoFiles as $file) {
            if (is_file($file)) {
                unlink($file);
            }
        }
        parent::tearDown();
    }

    public function testManifestReflectsBusinessNameAndBrandColor(): void
    {
        $business = $this->createBusiness('pwa-manifest@example.com', 'Café Aroma', '#ff0000');

        $this->client->request('GET', '/negocio/' . $business->getId() . '/manifest.webmanifest');
        $this->assertResponseIsSuccessful();

        $manifest = json_decode((string) $this->client->getResponse()->getContent(), true, flags: JSON_THROW_ON_ERROR);

        $this->assertStringContainsString('Café Aroma', $manifest['name']);
        $this->assertSame('#ff0000', $manifest['theme_color']);
        $this->assertSame('#ff0000', $manifest['background_color']);
        $this->assertStringContainsString('/negocio/' . $business->getId() . '/cliente', $manifest['start_url']);
        $this->assertCount(2, $manifest['icons']);
        $this->assertStringContainsString('/negocio/' . $business->getId() . '/icon-192.png', $manifest['icons'][0]['src']);
        $this->assertStringContainsString('/negocio/' . $business->getId() . '/icon-512.png', $manifest['icons'][1]['src']);
    }

    public function testBusinessWithoutColorShowsTheSameDefaultEverywhere(): void
    {
        // Negocio recién dado de alta por el admin: sin color elegido.
        $business = $this->createBusiness('pwa-sin-color@example.com', 'Sin Color', null);
        $program = $this->createProgram($business);
        $default = Business::DEFAULT_PRIMARY_COLOR;

        // Lo que ve el cliente en el portal del QR...
        $this->client->request('GET', '/p/' . $program->getQrToken());
        $this->assertStringContainsString('--lq-brand-color: ' . $default . ';', (string) $this->client->getResponse()->getContent());

        // ...el manifest de la PWA...
        $this->client->request('GET', '/negocio/' . $business->getId() . '/manifest.webmanifest');
        $manifest = json_decode((string) $this->client->getResponse()->getContent(), true, flags: JSON_THROW_ON_ERROR);
        $this->assertSame($default, $manifest['theme_color']);

        // ...y la vista previa / selector de Personalización coinciden.
        $this->client->loginUser($business);
        $crawler = $this->client->request('GET', '/dashboard/personalizacion');
        $this->assertSame($default, $crawler->filter('input[name="primaryColor"]')->attr('value'));
    }

    public function testManifestsAreServedWithManifestContentType(): void
    {
        $business = $this->createBusiness('pwa-mime@example.com', 'Café Mime', '#ff0000');

        $this->client->request('GET', '/negocio/' . $business->getId() . '/manifest.webmanifest');
        $this->assertResponseHeaderSame('Content-Type', 'application/manifest+json');

        // Manifest genérico (antes archivo estático servido como text/plain por algunos servidores).
        $this->client->request('GET', '/manifest.webmanifest');
        $this->assertResponseIsSuccessful();
        $this->assertResponseHeaderSame('Content-Type', 'application/manifest+json');
        $generic = json_decode((string) $this->client->getResponse()->getContent(), true, flags: JSON_THROW_ON_ERROR);
        $this->assertSame('Loyalty QR', $generic['short_name']);
        $this->assertSame('/mi-tarjeta', $generic['start_url']);
    }

    public function testIconWithoutLogoRendersBrandColorBackground(): void
    {
        $business = $this->createBusiness('pwa-sinlogo@example.com', 'Barbería Norte', '#112233');

        $this->client->request('GET', '/negocio/' . $business->getId() . '/icon-192.png');
        $this->assertResponseIsSuccessful();
        $this->assertSame('image/png', $this->client->getResponse()->headers->get('Content-Type'));

        $png = (string) $this->client->getResponse()->getContent();
        $tmpFile = tempnam(sys_get_temp_dir(), 'pwaicon') . '.png';
        file_put_contents($tmpFile, $png);

        $info = getimagesize($tmpFile);
        $this->assertSame(192, $info[0]);
        $this->assertSame(192, $info[1]);

        // La esquina siempre cae fuera de las iniciales centradas: debe ser el color de marca puro.
        $image = imagecreatefrompng($tmpFile);
        $rgb = imagecolorat($image, 1, 1);
        $colors = imagecolorsforindex($image, $rgb);
        $this->assertSame(0x11, $colors['red']);
        $this->assertSame(0x22, $colors['green']);
        $this->assertSame(0x33, $colors['blue']);

        imagedestroy($image);
        unlink($tmpFile);
    }

    public function testIconWithLogoCompositesWithoutError(): void
    {
        $business = $this->createBusiness('pwa-conlogo@example.com', 'Postres Luna', '#223344');

        $uploadDir = dirname(__DIR__, 2) . '/public/uploads/logos';
        if (!is_dir($uploadDir)) {
            mkdir($uploadDir, 0775, true);
        }
        $logoFilename = 'test-pwa-' . bin2hex(random_bytes(6)) . '.png';
        $logoFullPath = $uploadDir . '/' . $logoFilename;
        // PNG 1x1 válido mínimo (mismo fixture que `AdminSubscriptionTest`).
        file_put_contents($logoFullPath, base64_decode(
            'iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAQAAAC1HAwCAAAAC0lEQVR42mNk+A8AAQUBAScY42YAAAAASUVORK5CYII=',
        ));
        $this->testLogoFiles[] = $logoFullPath;

        $business->setLogoPath('/uploads/logos/' . $logoFilename);
        $this->em->flush();

        $this->client->request('GET', '/negocio/' . $business->getId() . '/icon-512.png');
        $this->assertResponseIsSuccessful();

        $png = (string) $this->client->getResponse()->getContent();
        $tmpFile = tempnam(sys_get_temp_dir(), 'pwaicon') . '.png';
        file_put_contents($tmpFile, $png);
        $info = getimagesize($tmpFile);
        $this->assertSame(512, $info[0]);
        $this->assertSame(512, $info[1]);
        unlink($tmpFile);
    }

    public function testIconSupportsEtagNotModified(): void
    {
        $business = $this->createBusiness('pwa-etag@example.com', 'Café Aroma', '#445566');

        $this->client->request('GET', '/negocio/' . $business->getId() . '/icon-192.png');
        $this->assertResponseIsSuccessful();
        $etag = $this->client->getResponse()->headers->get('ETag');
        $this->assertNotNull($etag);

        $this->client->request('GET', '/negocio/' . $business->getId() . '/icon-192.png', [], [], [
            'HTTP_IF_NONE_MATCH' => $etag,
        ]);
        $this->assertResponseStatusCodeSame(304);
    }

    public function testProgramPortalLinksToBusinessSpecificManifest(): void
    {
        $business = $this->createBusiness('pwa-portal@example.com', 'Café Aroma', '#667788');
        $program = $this->createProgram($business);

        $this->client->request('GET', '/p/' . $program->getQrToken());
        $this->assertResponseIsSuccessful();
        $content = (string) $this->client->getResponse()->getContent();

        $this->assertStringContainsString('href="/negocio/' . $business->getId() . '/manifest.webmanifest"', $content);
        $this->assertStringNotContainsString('href="/manifest.webmanifest"', $content);
        $this->assertStringContainsString('content="#667788"', $content);
    }

    public function testGlobalLookupUsesGenericManifestButScopedLookupUsesBusinessManifest(): void
    {
        $business = $this->createBusiness('pwa-lookup@example.com', 'Café Aroma', '#889900');
        $customer = $this->createCustomer('5533330001');

        $this->client->loginUser($customer);

        $this->client->request('GET', '/mi-tarjeta');
        $this->assertResponseIsSuccessful();
        $globalContent = (string) $this->client->getResponse()->getContent();
        $this->assertStringContainsString('href="/manifest.webmanifest"', $globalContent);

        $this->client->request('GET', '/negocio/' . $business->getId() . '/cliente');
        $this->assertResponseIsSuccessful();
        $scopedContent = (string) $this->client->getResponse()->getContent();
        $this->assertStringContainsString('href="/negocio/' . $business->getId() . '/manifest.webmanifest"', $scopedContent);
    }

    private function createBusiness(string $email, string $businessName, ?string $primaryColor): Business
    {
        $hasher = static::getContainer()->get(UserPasswordHasherInterface::class);

        $business = new Business();
        $business->setUsername((string) strstr($email, '@', true));
        $business->setEmail($email);
        $business->setBusinessName($businessName);
        $business->setWhatsapp('2291234567');
        $business->setPrimaryColor($primaryColor);
        $business->setPassword($hasher->hashPassword($business, 'password123'));

        $this->em->persist($business);
        $this->em->flush();

        return $business;
    }

    private function createProgram(Business $business): RewardProgram
    {
        $program = new RewardProgram();
        $program->setBusiness($business);
        $program->setTitle('Programa de prueba');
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
}
