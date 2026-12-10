<?php

namespace App\Controller\Admin;

use App\Entity\AdminUser;
use App\Repository\AdminUserRepository;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\PasswordHasher\Hasher\UserPasswordHasherInterface;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Security\Http\Attribute\IsGranted;

/**
 * Permite al administrador autenticado actualizar su propio correo y/o contraseña
 * desde dentro del panel (`/admin/cuenta`), sin pasar por la consola. La nueva
 * contraseña es opcional en el formulario: dejarla vacía conserva la actual. La
 * contraseña ACTUAL siempre es obligatoria para guardar cualquier cambio: evita que
 * alguien que encuentre la sesión abierta cambie el correo o la contraseña de acceso.
 */
#[IsGranted('ROLE_ADMIN')]
class AdminAccountController extends AbstractController
{
    private const MIN_PASSWORD_LENGTH = 6;

    #[Route('/admin/cuenta', name: 'app_admin_account', methods: ['GET', 'POST'])]
    public function index(
        Request $request,
        AdminUserRepository $adminUserRepository,
        UserPasswordHasherInterface $passwordHasher,
        EntityManagerInterface $em,
    ): Response {
        /** @var AdminUser $admin */
        $admin = $this->getUser();

        $error = null;

        if ($request->isMethod('POST')) {
            if (!$this->isCsrfTokenValid('admin_account_update', (string) $request->request->get('_token'))) {
                $error = 'Token de seguridad inválido.';
            } else {
                $email = trim((string) $request->request->get('email'));
                $currentPassword = (string) $request->request->get('current_password');
                $newPassword = (string) $request->request->get('password');
                $newPasswordConfirm = (string) $request->request->get('password_confirm');

                if ($email === '') {
                    $error = 'El correo no puede estar vacío.';
                } elseif (!$passwordHasher->isPasswordValid($admin, $currentPassword)) {
                    $error = 'La contraseña actual no es correcta.';
                    // Misma regla que `BusinessSecurityController::isValidPassword()` (mínimo
                    // de caracteres + al menos un dígito), duplicada aquí a propósito: `AdminUser`
                    // y `Business` son dos realms de autenticación independientes, sin una base
                    // compartida de la que colgar un validador común.
                } elseif ($newPassword !== '' && (mb_strlen($newPassword) < self::MIN_PASSWORD_LENGTH || preg_match('/\d/', $newPassword) !== 1)) {
                    $error = sprintf('La nueva contraseña debe tener al menos %d caracteres e incluir al menos un número.', self::MIN_PASSWORD_LENGTH);
                } elseif ($newPassword !== $newPasswordConfirm) {
                    $error = 'Las contraseñas no coinciden.';
                } else {
                    $existing = $adminUserRepository->findOneByEmailCaseInsensitive($email);
                    if ($existing !== null && $existing->getId() !== $admin->getId()) {
                        $error = 'Ya existe otro administrador con ese correo.';
                    } else {
                        $admin->setEmail($email);
                        if ($newPassword !== '') {
                            $admin->setPassword($passwordHasher->hashPassword($admin, $newPassword));
                        }
                        $em->flush();

                        $this->addFlash('success', 'Tu cuenta se actualizó correctamente.');

                        return $this->redirectToRoute('app_admin_account');
                    }
                }
            }
        }

        return $this->render('admin/account.html.twig', [
            'admin' => $admin,
            'error' => $error,
        ]);
    }
}
