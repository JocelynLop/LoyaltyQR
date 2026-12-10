<?php

namespace App\Controller\Admin;

use App\Repository\AdminUserRepository;
use App\Security\AdminAuthenticator;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Bundle\SecurityBundle\Security;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\PasswordHasher\Hasher\UserPasswordHasherInterface;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Security\Http\Authentication\AuthenticationUtils;

/**
 * Login/logout del panel admin (`/admin/login`, `/admin/logout`), firewall `admin`.
 * Mismo patrón que `SecurityController`, pero sin ningún `#[IsGranted]` (debe ser pública).
 */
class AdminSecurityController extends AbstractController
{
    private const MIN_PASSWORD_LENGTH = 6;

    #[Route('/admin/login', name: 'app_admin_login')]
    public function login(AuthenticationUtils $authenticationUtils): Response
    {
        if ($this->getUser()) {
            return $this->redirectToRoute('app_admin_dashboard');
        }

        $error = $authenticationUtils->getLastAuthenticationError();
        $lastUsername = $authenticationUtils->getLastUsername();

        return $this->render('admin/login.html.twig', [
            'last_username' => $lastUsername,
            'error' => $error,
        ]);
    }

    #[Route('/admin/logout', name: 'app_admin_logout')]
    public function logout(): void
    {
        throw new \LogicException('Esta ruta es interceptada por el firewall "admin" de security.yaml.');
    }

    /**
     * Pantalla de alta de contraseña para un `AdminUser` que todavía no tiene una
     * (ver `AdminAuthenticator::onAuthenticationFailure()`, que redirige aquí guardando
     * el correo en sesión). Al completarse, loguea directo y redirige al panel.
     */
    #[Route('/admin/configurar-password', name: 'app_admin_set_password', methods: ['GET', 'POST'])]
    public function setPassword(
        Request $request,
        AdminUserRepository $adminUserRepository,
        UserPasswordHasherInterface $passwordHasher,
        EntityManagerInterface $em,
        Security $security,
    ): Response {
        $email = $request->getSession()->get(AdminAuthenticator::SETUP_EMAIL_SESSION_KEY);
        if (!$email) {
            return $this->redirectToRoute('app_admin_login');
        }

        $admin = $adminUserRepository->findOneByEmailCaseInsensitive($email);
        if (!$admin || $admin->isPasswordSet()) {
            // La cuenta ya no existe o ya se configuró en otra pestaña/intento: no dejar
            // reusar este estado de sesión para evitar confusión.
            $request->getSession()->remove(AdminAuthenticator::SETUP_EMAIL_SESSION_KEY);

            return $this->redirectToRoute('app_admin_login');
        }

        $error = null;

        if ($request->isMethod('POST')) {
            $password = (string) $request->request->get('password');
            $confirm = (string) $request->request->get('password_confirm');

            if (!$this->isCsrfTokenValid('admin_set_password', (string) $request->request->get('_token'))) {
                $error = 'La sesión del formulario expiró. Intenta nuevamente.';
                // Misma regla que `BusinessSecurityController::isValidPassword()`, duplicada
                // a propósito (ver nota equivalente en `AdminAccountController`).
            } elseif (mb_strlen($password) < self::MIN_PASSWORD_LENGTH || preg_match('/\d/', $password) !== 1) {
                $error = sprintf('La contraseña debe tener al menos %d caracteres e incluir al menos un número.', self::MIN_PASSWORD_LENGTH);
            } elseif ($password !== $confirm) {
                $error = 'Las contraseñas no coinciden.';
            } else {
                $admin->setPassword($passwordHasher->hashPassword($admin, $password));
                $em->flush();
                $request->getSession()->remove(AdminAuthenticator::SETUP_EMAIL_SESSION_KEY);

                return $security->login($admin, AdminAuthenticator::class, 'admin');
            }
        }

        return $this->render('admin/set_password.html.twig', [
            'email' => $email,
            'error' => $error,
        ]);
    }
}
