<?php

namespace App\Tests\Functional;

use App\Entity\Business;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;
use Symfony\Component\PasswordHasher\Hasher\UserPasswordHasherInterface;

/**
 * Pruebas de `/dashboard/personalizacion` tras el rediseño de autoguardado (sin botón "Guardar"):
 * vista previa fija arriba (`custom-preview-col`) antes del formulario que hace scroll (`custom-form-col`),
 * y envíos AJAX (`X-Requested-With: XMLHttpRequest`) que responden JSON en vez de flash + redirect.
 *
 * Usa `loyalty_qr_test` (ver `CriticalFlowsTest` para la convención de aislamiento).
 */
class BusinessCustomizationTest extends WebTestCase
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

    public function testPageShowsPreviewBeforeFormAndNoSaveButton(): void
    {
        $business = $this->createBusiness('negocio-preview@example.com');
        $this->client->loginUser($business);

        $this->client->request('GET', '/dashboard/personalizacion');
        $this->assertResponseIsSuccessful();

        $content = (string) $this->client->getResponse()->getContent();
        $previewPos = strpos($content, 'custom-preview-col');
        $formPos = strpos($content, 'custom-form-col');
        $this->assertNotFalse($previewPos);
        $this->assertNotFalse($formPos);
        $this->assertLessThan($formPos, $previewPos, 'La vista previa debe aparecer antes del formulario en el DOM.');
        $this->assertStringNotContainsString('Guardar personalización', $content);
        $this->assertStringContainsString('id="customSaveStatus"', $content);
    }

    public function testNonAjaxSubmitRedirectsWithFlashAndPersistsChanges(): void
    {
        $business = $this->createBusiness('negocio-noajax@example.com');
        $this->client->loginUser($business);

        $crawler = $this->client->request('GET', '/dashboard/personalizacion');
        $form = $crawler->filter('form#customForm')->form([
            'businessName' => 'Café Renombrado',
        ]);
        $this->client->submit($form);

        $this->assertResponseRedirects('/dashboard/personalizacion');

        $reloaded = $this->em->getRepository(Business::class)->find($business->getId());
        $this->assertSame('Café Renombrado', $reloaded->getBusinessName());
    }

    public function testAjaxSubmitReturnsJsonWithoutRedirectAndPersistsChanges(): void
    {
        $business = $this->createBusiness('negocio-ajax@example.com');
        $this->client->loginUser($business);

        $crawler = $this->client->request('GET', '/dashboard/personalizacion');
        $form = $crawler->filter('form#customForm')->form([
            'cardSubtitle' => 'Club VIP',
        ]);
        $this->client->submit($form, [], ['HTTP_X_REQUESTED_WITH' => 'XMLHttpRequest']);

        $this->assertResponseIsSuccessful();
        $this->assertResponseFormatSame('json');
        $data = json_decode((string) $this->client->getResponse()->getContent(), true);
        $this->assertTrue($data['ok']);

        $reloaded = $this->em->getRepository(Business::class)->find($business->getId());
        $this->assertSame('Club VIP', $reloaded->getCardSubtitle());
    }

    public function testAjaxSubmitWithInvalidCsrfReturnsJsonError(): void
    {
        $business = $this->createBusiness('negocio-ajaxcsrf@example.com');
        $this->client->loginUser($business);

        $this->client->request(
            'POST',
            '/dashboard/personalizacion',
            ['_token' => 'token-invalido', 'businessName' => 'No debería guardarse'],
            [],
            ['HTTP_X_REQUESTED_WITH' => 'XMLHttpRequest'],
        );

        $this->assertResponseStatusCodeSame(422);
        $data = json_decode((string) $this->client->getResponse()->getContent(), true);
        $this->assertFalse($data['ok']);
        $this->assertArrayHasKey('error', $data);
    }

    public function testPhotoCardStyleCanBeSelectedAndPersisted(): void
    {
        $business = $this->createBusiness('negocio-photo@example.com');
        $this->client->loginUser($business);

        $crawler = $this->client->request('GET', '/dashboard/personalizacion');
        $form = $crawler->filter('form#customForm')->form([
            'cardStyle' => 'photo',
        ]);
        $this->client->submit($form);
        $this->assertResponseRedirects('/dashboard/personalizacion');

        $reloaded = $this->em->getRepository(Business::class)->find($business->getId());
        $this->assertSame('photo', $reloaded->getCardStyle());

        $this->client->request('GET', '/dashboard/personalizacion');
        $this->assertResponseIsSuccessful();
        // TODO: solo verifica que se aplique la clase del estilo "photo"; no verifica el
        // fix de esta sesión (que la franja de fotos ya no reemplaza el degradado de marca
        // con `!important` — ver customer-portal.css). Cubrir eso requeriría inspeccionar
        // el CSS computado, no solo el HTML renderizado.
        $this->assertStringContainsString('loyalty-hero loyalty-hero--photo', (string) $this->client->getResponse()->getContent());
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
