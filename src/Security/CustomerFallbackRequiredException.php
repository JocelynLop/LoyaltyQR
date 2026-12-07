<?php

namespace App\Security;

use Symfony\Component\Security\Core\Exception\AuthenticationException;

/**
 * Señal interna lanzada por `BusinessAuthenticator::authenticate()` cuando el
 * identificador enviado en el formulario unificado de login (`/` y `/login`) no
 * corresponde a ninguna cuenta `Business`. `onAuthenticationFailure()` la detecta y
 * reintenta la autenticación como `Customer` antes de mostrar un error al usuario.
 * Nunca se expone tal cual en la interfaz.
 */
class CustomerFallbackRequiredException extends AuthenticationException
{
    public function __construct(
        private readonly string $identifier,
        private readonly string $plainPassword,
    ) {
        parent::__construct('Identifier does not match a business account.');
    }

    public function getIdentifier(): string
    {
        return $this->identifier;
    }

    public function getPlainPassword(): string
    {
        return $this->plainPassword;
    }
}
