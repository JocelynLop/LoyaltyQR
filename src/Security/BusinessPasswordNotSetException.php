<?php

namespace App\Security;

use Symfony\Component\Security\Core\Exception\AuthenticationException;

/**
 * Señal interna lanzada por `BusinessAuthenticator::authenticate()` cuando el usuario
 * corresponde a un `Business` que todavía no completó su configuración inicial (alta
 * reciente del admin, o tras un "Reiniciar acceso"). `onAuthenticationFailure()` la
 * detecta y redirige a `app_business_setup` en vez de validar una contraseña que no existe.
 * Nunca se expone tal cual en la interfaz.
 */
class BusinessPasswordNotSetException extends AuthenticationException
{
    public function __construct(private readonly string $username)
    {
        parent::__construct('Business account has no password set yet.');
    }

    public function getUsername(): string
    {
        return $this->username;
    }
}
