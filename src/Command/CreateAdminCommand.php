<?php

namespace App\Command;

use App\Entity\AdminUser;
use App\Repository\AdminUserRepository;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Output\OutputInterface;
use Symfony\Component\Console\Style\SymfonyStyle;
use Symfony\Component\PasswordHasher\Hasher\UserPasswordHasherInterface;

/**
 * Crea el primer `AdminUser` del panel `/admin`, o resetea su contraseña si el
 * correo ya existe. No hay registro público de administradores ni, al no haber
 * mailer real en este entorno, un flujo de "olvidé mi contraseña" para el propio
 * admin — este comando cubre ambos casos (alta y recuperación) con el mismo flujo.
 *
 * La contraseña puede dejarse vacía (Enter sin escribir nada): el admin queda
 * creado sin contraseña utilizable, y `AdminAuthenticator` lo detecta en el
 * primer intento de login y lo manda a `/admin/configurar-password` para que la
 * elija ahí mismo, en vez de que este comando se la dicte.
 *
 * Uso: php bin/console app:admin:create
 */
#[AsCommand(name: 'app:admin:create', description: 'Crea un administrador del panel /admin, o resetea su contraseña si ya existe')]
class CreateAdminCommand extends Command
{
    public function __construct(
        private readonly EntityManagerInterface $em,
        private readonly AdminUserRepository $adminUserRepository,
        private readonly UserPasswordHasherInterface $passwordHasher,
    ) {
        parent::__construct();
    }

    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        $io = new SymfonyStyle($input, $output);

        $email = trim((string) $io->ask('Correo electrónico del administrador'));
        if ($email === '') {
            $io->error('El correo no puede estar vacío.');

            return Command::FAILURE;
        }

        $existing = $this->adminUserRepository->findOneByEmailCaseInsensitive($email);

        if ($existing !== null) {
            if (!$io->confirm(sprintf('Ya existe un administrador con "%s". ¿Restablecer su contraseña?', $email), false)) {
                $io->writeln('Cancelado.');

                return Command::SUCCESS;
            }
            $admin = $existing;
        } else {
            $name = trim((string) $io->ask('Nombre (opcional)', ''));
            $admin = new AdminUser();
            $admin->setEmail($email);
            if ($name !== '') {
                $admin->setName($name);
            }
        }

        $password = (string) $io->askHidden('Contraseña (mínimo 6 caracteres, o vacía para configurarla en el primer login)');
        if ($password !== '' && mb_strlen($password) < 6) {
            $io->error('La contraseña debe tener al menos 6 caracteres (o déjala vacía).');

            return Command::FAILURE;
        }

        $admin->setPassword($password === '' ? '' : $this->passwordHasher->hashPassword($admin, $password));

        if ($existing === null) {
            $this->em->persist($admin);
        }
        $this->em->flush();

        $io->success(sprintf('Administrador "%s" %s correctamente.', $email, $existing === null ? 'creado' : 'actualizado'));
        if ($password === '') {
            $io->note('Sin contraseña configurada: se le pedirá crear una al intentar entrar por primera vez en /admin/login.');
        }

        return Command::SUCCESS;
    }
}
