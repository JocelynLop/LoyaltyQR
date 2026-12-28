<?php

namespace App\Controller\Business;

use App\Entity\Business;
use App\Repository\BusinessRepository;
use App\Repository\PaymentSettingsRepository;
use App\Repository\RewardProgramRepository;
use App\Service\PlanLimitService;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\File\Exception\FileException;
use Symfony\Component\HttpFoundation\File\UploadedFile;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\PasswordHasher\Hasher\UserPasswordHasherInterface;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Security\Http\Attribute\IsGranted;

/**
 * "Cuenta" del negocio (`/dashboard/cuenta`): cambiar usuario/contraseña/clave de
 * recuperación (exige la contraseña ACTUAL para cualquier cambio, mismo criterio que
 * `AdminAccountController`), ver su plan y vencimiento, y subir el comprobante de pago
 * de su suscripción para que el admin lo revise (`Admin\SubscriptionController`).
 */
#[IsGranted('ROLE_BUSINESS')]
class BusinessAccountController extends AbstractController
{
    private const MIN_PASSWORD_LENGTH = 6;

    /**
     * Dos pestañas server-rendered sobre la misma ruta (`?tab=account|subscription`, igual
     * que `.lq-tabs` en otras secciones). El `POST` de ambas pestañas llega aquí mismo,
     * distinguido por el campo oculto `form_name` (`credentials` vs `proof`): la de
     * credenciales se valida inline, la de comprobante de pago delega en `handleProofUpload()`.
     */
    #[Route('/dashboard/cuenta', name: 'app_business_account', methods: ['GET', 'POST'])]
    public function index(
        Request $request,
        BusinessRepository $businessRepository,
        PaymentSettingsRepository $paymentSettingsRepository,
        RewardProgramRepository $programRepository,
        PlanLimitService $planLimitService,
        UserPasswordHasherInterface $passwordHasher,
        EntityManagerInterface $em,
    ): Response {
        /** @var Business $business */
        $business = $this->getUser();

        $error = null;

        if ($request->isMethod('POST')) {
            $formName = (string) $request->request->get('form_name');

            if ($formName === 'proof') {
                $error = $this->handleProofUpload($request, $business, $em);
                if ($error === null) {
                    $this->addFlash('success', 'Comprobante enviado. El administrador lo revisará pronto.');

                    return $this->redirectToRoute('app_business_account', ['tab' => 'subscription']);
                }
            } else {
                if (!$this->isCsrfTokenValid('business_account_update', (string) $request->request->get('_token'))) {
                    $error = 'Token de seguridad inválido.';
                } else {
                    $username = trim((string) $request->request->get('username'));
                    $currentPassword = (string) $request->request->get('current_password');
                    $newPassword = (string) $request->request->get('password');
                    $newPasswordConfirm = (string) $request->request->get('password_confirm');
                    $newKey = mb_strtoupper(trim((string) $request->request->get('recovery_key')));
                    $newKeyConfirm = mb_strtoupper(trim((string) $request->request->get('recovery_key_confirm')));

                    if ($username === '') {
                        $error = 'El usuario no puede estar vacío.';
                    } elseif (!$passwordHasher->isPasswordValid($business, $currentPassword)) {
                        $error = 'La contraseña actual no es correcta.';
                    } elseif ($newPassword !== '' && !BusinessSecurityController::isValidPassword($newPassword)) {
                        $error = sprintf('La nueva contraseña debe tener al menos %d caracteres e incluir al menos un número.', self::MIN_PASSWORD_LENGTH);
                    } elseif ($newPassword !== $newPasswordConfirm) {
                        $error = 'Las contraseñas nuevas no coinciden.';
                    } elseif ($newKey !== '' && !BusinessSecurityController::isValidRecoveryKey($newKey)) {
                        $error = 'La nueva clave de recuperación debe tener 4 caracteres combinando letras y números.';
                    } elseif ($newKey !== $newKeyConfirm) {
                        $error = 'La nueva clave de recuperación no coincide en ambos campos.';
                    } else {
                        $existing = $businessRepository->findOneByUsernameCaseInsensitive($username);
                        if ($existing !== null && $existing->getId() !== $business->getId()) {
                            $error = 'Ya existe otro negocio con ese usuario.';
                        } else {
                            $business->setUsername($username);
                            if ($newPassword !== '') {
                                $business->setPassword($passwordHasher->hashPassword($business, $newPassword));
                            }
                            if ($newKey !== '') {
                                $business->setRecoveryKeyHash(password_hash($newKey, PASSWORD_DEFAULT));
                                $business->setFailedKeyAttempts(0);
                                $business->setAccountLocked(false);
                            }
                            $em->flush();

                            $this->addFlash('success', 'Tu cuenta se actualizó correctamente.');

                            return $this->redirectToRoute('app_business_account');
                        }
                    }
                }
            }
        }

        $tab = $request->query->get('tab') === 'subscription' ? 'subscription' : 'account';

        return $this->render('business/account.html.twig', [
            'business' => $business,
            'paymentSettings' => $paymentSettingsRepository->getOrCreate(),
            'error' => $error,
            'tab' => $tab,
            'usage' => [
                'programs' => $programRepository->countActiveByBusiness($business),
                'customers' => $planLimitService->countCustomers($business),
            ],
        ]);
    }

    private function handleProofUpload(Request $request, Business $business, EntityManagerInterface $em): ?string
    {
        if (!$this->isCsrfTokenValid('business_payment_proof', (string) $request->request->get('_token'))) {
            return 'Token de seguridad inválido.';
        }

        /** @var UploadedFile|null $file */
        $file = $request->files->get('proofFile');
        if (!$file instanceof UploadedFile || !$file->isValid()) {
            return 'Selecciona un archivo de imagen o PDF válido.';
        }

        $allowedMimes = [
            'image/png' => 'png',
            'image/jpeg' => 'jpg',
            'image/webp' => 'webp',
            'application/pdf' => 'pdf',
        ];
        $mime = $file->getMimeType();
        if (!isset($allowedMimes[$mime])) {
            return 'El comprobante debe ser una imagen (PNG, JPG, WEBP) o un PDF.';
        }
        if ($file->getSize() > 5 * 1024 * 1024) {
            return 'El comprobante no debe pesar más de 5 MB.';
        }

        // Fuera de public/: el comprobante solo lo sirve el admin (Admin\SubscriptionController::proof).
        $uploadDir = (string) $this->getParameter('app.payment_proofs_dir');
        if (!is_dir($uploadDir)) {
            mkdir($uploadDir, 0775, true);
        }

        $newFilename = sprintf('biz-%d-%s.%s', $business->getId(), bin2hex(random_bytes(8)), $allowedMimes[$mime]);
        try {
            $file->move($uploadDir, $newFilename);
        } catch (FileException) {
            return 'No pudimos guardar el comprobante.';
        }

        $business->setPaymentProof($newFilename, new \DateTimeImmutable());
        $em->flush();

        return null;
    }
}
