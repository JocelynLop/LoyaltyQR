<?php

namespace App\Security;

use Symfony\Component\Security\Core\Exception\AuthenticationException;

/**
 * Señal interna lanzada por `AdminAuthenticator::authenticate()` cuando el correo
 * corresponde a un `AdminUser` que todavía no tiene contraseña configurada (alta
 * inicial de un administrador, ver `CreateAdminCommand`). `onAuthenticationFailure()`
 * la detecta y redirige a `app_admin_set_password` en vez de mostrar un error de
 * credenciales. Nunca se expone tal cual en la interfaz.
 */
class AdminPasswordNotSetException extends AuthenticationException
{
    public function __construct(private readonly string $email)
    {
        parent::__construct('Admin account has no password set yet.');
    }

    public function getEmail(): string
    {
        return $this->email;
    }
}
