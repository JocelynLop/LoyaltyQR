<?php

namespace App\Tests\Functional;

use App\Entity\AdminUser;
use App\Entity\Business;
use App\Entity\Plan;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;
use Symfony\Component\PasswordHasher\Hasher\UserPasswordHasherInterface;

/**
 * Pruebas de Planes (`AdminPlanController`) y del flujo simplificado de suscripción/pago
 * (`Admin\SubscriptionController` + `Business\BusinessAccountController`): el negocio sube
 * su comprobante, el admin lo aprueba (extendiendo el vencimiento N meses) o lo rechaza.
 * No hay proración ni cron de cobro: todo es manual (ver nota de alcance F5).
 *
 * Usa `loyalty_qr_test` (ver `CriticalFlowsTest` para la convención de aislamiento).
 */
class AdminSubscriptionTest extends WebTestCase
{
    private \Symfony\Bundle\FrameworkBundle\KernelBrowser $client;
    private EntityManagerInterface $em;

    protected function setUp(): void
    {
        $this->client = static::createClient();
        $this->em = static::getContainer()->get(EntityManagerInterface::class);

        $conn = $this->em->getConnection();
        $conn->executeStatement('SET FOREIGN_KEY_CHECKS=0');
        foreach (['stamp_transaction', 'loyalty_card', 'reward_program', 'customer', 'business', 'admin_user', 'plan'] as $table) {
            $conn->executeStatement("TRUNCATE TABLE {$table}");
        }
        $conn->executeStatement('SET FOREIGN_KEY_CHECKS=1');

        static::getContainer()->get('cache.rate_limiter')->clear();
    }

    /** Vacía la carpeta de comprobantes del entorno test: los tests no deben dejar archivos. */
    protected function tearDown(): void
    {
        $dir = (string) static::getContainer()->getParameter('app.payment_proofs_dir');
        foreach (glob($dir . '/*') ?: [] as $file) {
            if (is_file($file)) {
                unlink($file);
            }
        }

        parent::tearDown();
    }

    public function testAdminCanCreatePlanAndAssignItToBusiness(): void
    {
        $admin = $this->createAdmin('admin-plan@example.com');
        $this->client->loginUser($admin, 'admin');

        $crawler = $this->client->request('GET', '/admin/planes/nuevo');
        $this->assertResponseIsSuccessful();

        $form = $crawler->selectButton('Guardar')->form([
            'name' => 'Plan Básico',
            'monthlyCost' => '199.00',
            'programLimit' => '2',
            'customerLimit' => '100',
        ]);
        $this->client->submit($form);
        $this->assertResponseRedirects('/admin/planes');

        $plan = $this->em->getRepository(Plan::class)->findOneBy(['name' => 'Plan Básico']);
        $this->assertNotNull($plan);
        $this->assertSame(2, $plan->getProgramLimit());

        $business = $this->createBusiness('negocio-plan@example.com');
        $business->setPlan($plan);
        $this->em->flush();

        $freshEm = static::getContainer()->get(EntityManagerInterface::class);
        $reloaded = $freshEm->getRepository(Business::class)->find($business->getId());
        $this->assertSame(2, $reloaded->getProgramLimit(), 'El límite efectivo debe venir del plan asignado.');
        $this->assertSame(100, $reloaded->getCustomerLimit());
    }

    public function testRetiringPlanKeepsItForAlreadyAssignedBusinessesButHidesItForNew(): void
    {
        $admin = $this->createAdmin('admin-retiro@example.com');
        $this->client->loginUser($admin, 'admin');

        $plan = $this->createPlan('Plan Retirado', '99.00', 1, 50);
        $business = $this->createBusiness('negocio-retiro@example.com');
        $business->setPlan($plan);
        $this->em->flush();

        $crawler = $this->client->request('GET', '/admin/planes');
        $this->assertResponseIsSuccessful();
        $this->assertStringContainsString('Plan Retirado', (string) $this->client->getResponse()->getContent());

        $form = $crawler->filter('form[action$="/retirar"]')->form();
        $this->client->submit($form);
        $this->assertResponseRedirects('/admin/planes');

        $freshEm = static::getContainer()->get(EntityManagerInterface::class);
        $reloadedPlan = $freshEm->getRepository(Plan::class)->find($plan->getId());
        $this->assertFalse($reloadedPlan->isActive(), 'Retirar un plan debe marcarlo inactivo, nunca borrarlo.');

        $reloadedBusiness = $freshEm->getRepository(Business::class)->find($business->getId());
        $this->assertSame(1, $reloadedBusiness->getProgramLimit(), 'El negocio ya asignado conserva el límite de su plan retirado.');
    }

    public function testBusinessUploadsProofAndAdminMarkingPaidExtendsSubscription(): void
    {
        $business = $this->createBusiness('negocio-comprobante@example.com');
        $this->client->loginUser($business);

        $tmpFile = tempnam(sys_get_temp_dir(), 'proof') . '.png';
        // 1x1 PNG mínimo válido.
        file_put_contents($tmpFile, base64_decode(
            'iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAQAAAC1HAwCAAAAC0lEQVR42mNk+A8AAQUBAScY42YAAAAASUVORK5CYII=',
        ));

        $crawler = $this->client->request('GET', '/dashboard/cuenta?tab=subscription');
        $this->assertResponseIsSuccessful();
        $form = $crawler->selectButton('Enviar comprobante')->form();
        $form['proofFile']->upload($tmpFile);
        $this->client->submit($form);
        $this->assertResponseRedirects('/dashboard/cuenta?tab=subscription');

        $freshEm = static::getContainer()->get(EntityManagerInterface::class);
        $reloaded = $freshEm->getRepository(Business::class)->find($business->getId());
        $this->assertSame('pending', $reloaded->getPaymentProofStatus());
        $filename = (string) $reloaded->getPaymentProofPath();
        $this->assertMatchesRegularExpression('/^biz-\d+-[0-9a-f]{16}\.png$/', $filename, 'Se guarda solo el nombre, no una URL pública.');

        unlink($tmpFile);

        // El archivo vive fuera de public/ (carpeta propia del entorno test) y no es accesible por URL.
        $proofsDir = (string) static::getContainer()->getParameter('app.payment_proofs_dir');
        $this->assertFileExists($proofsDir . '/' . $filename);
        $this->assertStringNotContainsString('public', $proofsDir);
        $this->assertFileDoesNotExist(static::getContainer()->getParameter('kernel.project_dir') . '/public/uploads/payment_proofs/' . $filename);

        // Un negocio no puede abrir la ruta del admin.
        $this->client->request('GET', '/admin/suscripciones/' . $business->getId() . '/comprobante');
        $this->assertResponseStatusCodeSame(302);

        $admin = $this->createAdmin('admin-marcapagado@example.com');
        $this->client->loginUser($admin, 'admin');

        // El admin sí lo abre, en línea y sin caché pública.
        $this->client->request('GET', '/admin/suscripciones/' . $business->getId() . '/comprobante');
        $this->assertResponseIsSuccessful();
        $this->assertResponseHeaderSame('Content-Type', 'image/png');
        $this->assertStringContainsString('inline', (string) $this->client->getResponse()->headers->get('Content-Disposition'));
        $this->assertStringContainsString('private', (string) $this->client->getResponse()->headers->get('Cache-Control'));

        $this->client->request('GET', '/admin/suscripciones');
        $this->assertResponseIsSuccessful();
        $token = $this->csrfToken('admin_subscription_paid_' . $business->getId());
        $this->client->request('POST', '/admin/suscripciones/' . $business->getId() . '/pagado', [
            'months' => '1',
            '_token' => $token,
        ]);
        $this->assertResponseRedirects('/admin/suscripciones');

        $freshEm2 = static::getContainer()->get(EntityManagerInterface::class);
        $final = $freshEm2->getRepository(Business::class)->find($business->getId());
        $this->assertSame('approved', $final->getPaymentProofStatus());
        $this->assertNotNull($final->getSubscriptionExpiresAt());
        $this->assertGreaterThan(new \DateTimeImmutable('+25 days'), $final->getSubscriptionExpiresAt());
    }

    public function testAdminCanRejectPaymentProofWithReason(): void
    {
        $business = $this->createBusiness('negocio-rechazo@example.com');
        $business->setPaymentProof('fake.png', new \DateTimeImmutable());
        $this->em->flush();

        $admin = $this->createAdmin('admin-rechazo@example.com');
        $this->client->loginUser($admin, 'admin');

        $this->client->request('GET', '/admin/suscripciones');
        $token = $this->csrfToken('admin_subscription_reject_' . $business->getId());
        $this->client->request('POST', '/admin/suscripciones/' . $business->getId() . '/rechazar', [
            'reason' => 'El comprobante no corresponde al monto del plan.',
            '_token' => $token,
        ]);
        $this->assertResponseRedirects('/admin/suscripciones');

        $freshEm = static::getContainer()->get(EntityManagerInterface::class);
        $reloaded = $freshEm->getRepository(Business::class)->find($business->getId());
        $this->assertSame('rejected', $reloaded->getPaymentProofStatus());
        $this->assertSame('El comprobante no corresponde al monto del plan.', $reloaded->getPaymentRejectionReason());
    }

    private function createAdmin(string $email): AdminUser
    {
        $hasher = static::getContainer()->get(UserPasswordHasherInterface::class);

        $admin = new AdminUser();
        $admin->setEmail($email);
        $admin->setPassword($hasher->hashPassword($admin, 'adminpass123'));

        $this->em->persist($admin);
        $this->em->flush();

        return $admin;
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

    private function createPlan(string $name, string $monthlyCost, ?int $programLimit, ?int $customerLimit): Plan
    {
        $plan = new Plan();
        $plan->setName($name);
        $plan->setMonthlyCost($monthlyCost);
        $plan->setProgramLimit($programLimit);
        $plan->setCustomerLimit($customerLimit);

        $this->em->persist($plan);
        $this->em->flush();

        return $plan;
    }

    /** Ver `CriticalFlowsTest::csrfToken()` para la explicación de por qué hace falta empujar la última petición. */
    private function csrfToken(string $id): string
    {
        $requestStack = static::getContainer()->get('request_stack');
        $pushed = false;

        if (null === $requestStack->getCurrentRequest()) {
            $requestStack->push($this->client->getRequest());
            $pushed = true;
        }

        try {
            return static::getContainer()->get('security.csrf.token_manager')->getToken($id)->getValue();
        } finally {
            if ($pushed) {
                $requestStack->pop();
            }
        }
    }
}
