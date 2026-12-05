<?php

namespace App\Controller;

use App\Entity\Business;
use App\Form\RegistrationFormType;
use App\Security\BusinessAuthenticator;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Bundle\SecurityBundle\Security;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\PasswordHasher\Hasher\UserPasswordHasherInterface;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Contracts\Translation\TranslatorInterface;

/**
 * Controlador de alta (registro) de nuevos negocios (`/register`).
 *
 * Procesa `RegistrationFormType`, encripta la contraseña con `UserPasswordHasherInterface`,
 * persiste la entidad `Business` en base de datos e inicia sesión automáticamente
 * en el firewall `main` usando `BusinessAuthenticator`.
 */
class RegistrationController extends AbstractController
{
    #[Route('/register', name: 'app_register')]
    public function register(Request $request, UserPasswordHasherInterface $userPasswordHasher, Security $security, EntityManagerInterface $entityManager): Response
    {
        $user = new Business();
        $form = $this->createForm(RegistrationFormType::class, $user);
        $form->handleRequest($request);

        if ($form->isSubmitted() && $form->isValid()) {
            /** @var string $plainPassword */
            $plainPassword = $form->get('plainPassword')->getData();

            // Encripta la contraseña en texto plano antes de guardar el negocio.
            $user->setPassword($userPasswordHasher->hashPassword($user, $plainPassword));

            $entityManager->persist($user);
            $entityManager->flush();

            // Autentica automáticamente al negocio recién creado y lo envía al dashboard.
            return $security->login($user, BusinessAuthenticator::class, 'main');
        }

        return $this->render('registration/register.html.twig', [
            'registrationForm' => $form,
        ]);
    }
}
