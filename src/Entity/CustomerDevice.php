<?php

namespace App\Entity;

use App\Repository\CustomerDeviceRepository;
use Doctrine\ORM\Mapping as ORM;

/**
 * Dispositivo recordado de un cliente: respalda la cookie de larga duración que le evita
 * volver a autenticarse cada vez (vía `CustomerDeviceAuthenticator`).
 *
 * Patrón selector+validador (igual que un "remember me" clásico, no el de Symfony porque
 * `Customer` no tiene contraseña): la cookie guarda `selector:validador` en claro; `selector`
 * se busca tal cual en BD (indexado, no es secreto) y solo entonces se compara el hash del
 * validador recibido contra `validatorHash`. Así una fuga de la tabla nunca entrega cookies
 * utilizables, y la búsqueda nunca compara contraseñas en texto plano contra toda la tabla.
 */
#[ORM\Entity(repositoryClass: CustomerDeviceRepository::class)]
class CustomerDevice
{
    #[ORM\Id]
    #[ORM\GeneratedValue]
    #[ORM\Column]
    private ?int $id = null;

    #[ORM\ManyToOne]
    #[ORM\JoinColumn(nullable: false, onDelete: 'CASCADE')]
    private ?Customer $customer = null;

    /** Parte pública del token (va en la cookie en claro; único, indexado). */
    #[ORM\Column(length: 64, unique: true)]
    private ?string $selector = null;

    /** Hash SHA-256 de la parte secreta del token (nunca se guarda en claro). */
    #[ORM\Column(length: 64)]
    private ?string $validatorHash = null;

    #[ORM\Column]
    private ?\DateTimeImmutable $createdAt = null;

    #[ORM\Column(nullable: true)]
    private ?\DateTimeImmutable $lastUsedAt = null;

    #[ORM\Column]
    private ?\DateTimeImmutable $expiresAt = null;

    /** Informativo (qué navegador/dispositivo es), para que el cliente pueda identificarlos si algún día los lista. */
    #[ORM\Column(length: 255, nullable: true)]
    private ?string $userAgent = null;

    public function __construct()
    {
        $this->createdAt = new \DateTimeImmutable();
    }

    public function getId(): ?int
    {
        return $this->id;
    }

    public function getCustomer(): ?Customer
    {
        return $this->customer;
    }

    public function setCustomer(?Customer $customer): static
    {
        $this->customer = $customer;

        return $this;
    }

    public function getSelector(): ?string
    {
        return $this->selector;
    }

    public function setSelector(string $selector): static
    {
        $this->selector = $selector;

        return $this;
    }

    public function getValidatorHash(): ?string
    {
        return $this->validatorHash;
    }

    public function setValidatorHash(string $validatorHash): static
    {
        $this->validatorHash = $validatorHash;

        return $this;
    }

    public function getCreatedAt(): ?\DateTimeImmutable
    {
        return $this->createdAt;
    }

    public function getLastUsedAt(): ?\DateTimeImmutable
    {
        return $this->lastUsedAt;
    }

    public function touch(): static
    {
        $this->lastUsedAt = new \DateTimeImmutable();

        return $this;
    }

    public function getExpiresAt(): ?\DateTimeImmutable
    {
        return $this->expiresAt;
    }

    public function setExpiresAt(\DateTimeImmutable $expiresAt): static
    {
        $this->expiresAt = $expiresAt;

        return $this;
    }

    public function isExpired(): bool
    {
        return $this->expiresAt < new \DateTimeImmutable();
    }

    public function getUserAgent(): ?string
    {
        return $this->userAgent;
    }

    public function setUserAgent(?string $userAgent): static
    {
        $this->userAgent = $userAgent;

        return $this;
    }
}
