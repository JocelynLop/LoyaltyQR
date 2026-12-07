<?php

namespace App\Security;

use App\Entity\Business;
use Symfony\Component\Security\Core\Exception\CustomUserMessageAccountStatusException;
use Symfony\Component\Security\Core\User\UserCheckerInterface;
use Symfony\Component\Security\Core\User\UserInterface;

/**
 * Verificador de estado de cuenta del firewall `main`, registrado como `user_checker`
 * de `security.yaml`. Corre en `checkPreAuth()`, ANTES de validar la contraseña, y para
 * cualquier passport (login normal por formulario Y re-autenticación por la cookie
 * `remember_me`) — por eso es el lugar correcto para bloquear negocios suspendidos o
 * con la suscripción vencida, a diferencia de un chequeo manual solo dentro de
 * `BusinessAuthenticator::authenticate()`, que no se ejecuta en el camino de remember_me.
 *
 * No cubre una sesión PHP ya activa en el momento en que el administrador suspende el
 * negocio a mitad de sesión: para ese caso existe además `BusinessAccessSubscriber`.
 */
class BusinessUserChecker implements UserCheckerInterface
{
    public function checkPreAuth(UserInterface $user): void
    {
        if (!$user instanceof Business) {
            return;
        }

        if ($user->isAccessBlocked()) {
            throw new CustomUserMessageAccountStatusException(
                'Tu cuenta está suspendida o tu suscripción venció. Contacta al administrador.',
            );
        }
    }

    public function checkPostAuth(UserInterface $user): void
    {
        // Sin verificación adicional tras autenticar.
    }
}
