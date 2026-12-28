<?php

namespace App\Entity;

use App\Repository\CustomerRepository;
use Doctrine\Common\Collections\ArrayCollection;
use Doctrine\Common\Collections\Collection;
use Doctrine\ORM\Mapping as ORM;
use Symfony\Bridge\Doctrine\Validator\Constraints\UniqueEntity;
use Symfony\Component\Security\Core\User\UserInterface;

/**
 * Entidad que representa a un cliente, con identidad GLOBAL (ya no aislada por negocio).
 *
 * El cliente no tiene usuario ni contraseña. Su identidad es su teléfono (único en todo
 * el sistema) y, si la da, su correo. El acceso se resuelve sin contraseña por dos vías:
 * 1. Dispositivo recordado (`CustomerDevice`): cookie de larga duración (180 días)
 *    emparejada al registrarse o entrar; es la vía normal del día a día.
 * 2. Acceso directo (`/acceso`, `CustomerAuthController`): nombre completo + correo o
 *    teléfono registrado, sin enlace por correo ni vinculación en mostrador.
 *
 * La protección al canjear premios recae en el código aleatorio de 6 dígitos (5 minutos)
 * enviado por WhatsApp al teléfono registrado (`LoyaltyCard::$redeemCode`).
 *
 * Implementa `UserInterface` (no `PasswordAuthenticatedUserInterface`) para ser un
 * principal de Symfony Security real en el firewall `main`, compartido con `Business`
 * mediante un provider en cadena (ver `security.yaml` y `CustomerDeviceAuthenticator`).
 *
 * Qué datos pide cada negocio al registrar (nombre y teléfono siempre obligatorios;
 * correo, sexo y fecha de nacimiento configurables por negocio) vive en
 * `Business`, no aquí: esta entidad solo guarda el valor si se capturó.
 */
#[ORM\Entity(repositoryClass: CustomerRepository::class)]
#[ORM\UniqueConstraint(name: 'UNIQ_CUSTOMER_PHONE', fields: ['phone'])]
#[ORM\UniqueConstraint(name: 'UNIQ_CUSTOMER_EMAIL', fields: ['email'])]
#[UniqueEntity(fields: ['phone'], message: 'Ya existe un cliente con ese teléfono.')]
#[UniqueEntity(fields: ['email'], message: 'Ya existe un cliente con ese correo.', ignoreNull: true)]
class Customer implements UserInterface
{
    /** Identificador único autoincremental del cliente. */
    #[ORM\Id]
    #[ORM\GeneratedValue]
    #[ORM\Column]
    private ?int $id = null;

    /** Nombre completo del cliente. */
    #[ORM\Column(length: 255)]
    private ?string $name = null;

    /** Teléfono/WhatsApp del cliente: identidad única en todo el sistema (solo dígitos). */
    #[ORM\Column(length: 30)]
    private ?string $phone = null;

    /** Correo electrónico del cliente (opcional; utilizable como identificador en `/acceso`). */
    #[ORM\Column(length: 255, nullable: true)]
    private ?string $email = null;

    /** Sexo (campo libre, opcional; lo pide o no cada negocio al registrar). */
    #[ORM\Column(length: 20, nullable: true)]
    private ?string $sex = null;

    /** Mes de nacimiento (1-12), sin año: solo para detectar el cumpleaños, no la edad. */
    #[ORM\Column(nullable: true)]
    private ?int $birthMonth = null;

    /** Día de nacimiento (1-31). */
    #[ORM\Column(nullable: true)]
    private ?int $birthDay = null;

    /** Fecha del primer registro del cliente en el sistema (su primera tarjeta, el negocio que sea). */
    #[ORM\Column]
    private ?\DateTimeImmutable $registeredAt = null;

    /**
     * Tarjetas de lealtad del cliente en cualquier negocio (cada una ya trae su propio
     * `business`; de ahí se deriva en qué negocios está inscrito y desde cuándo).
     *
     * @var Collection<int, LoyaltyCard>
     */
    #[ORM\OneToMany(targetEntity: LoyaltyCard::class, mappedBy: 'customer', fetch: 'EXTRA_LAZY')]
    private Collection $loyaltyCards;

    public function __construct()
    {
        $this->registeredAt = new \DateTimeImmutable();
        $this->loyaltyCards = new ArrayCollection();
    }

    public function getId(): ?int
    {
        return $this->id;
    }

    public function getName(): ?string
    {
        return $this->name;
    }

    public function setName(string $name): static
    {
        $this->name = $name;

        return $this;
    }

    public function getPhone(): ?string
    {
        return $this->phone;
    }

    public function setPhone(string $phone): static
    {
        $this->phone = $phone;

        return $this;
    }

    public function getEmail(): ?string
    {
        return $this->email;
    }

    public function setEmail(?string $email): static
    {
        $this->email = $email;

        return $this;
    }

    public function getSex(): ?string
    {
        return $this->sex;
    }

    public function setSex(?string $sex): static
    {
        $this->sex = $sex;

        return $this;
    }

    public function getBirthMonth(): ?int
    {
        return $this->birthMonth;
    }

    public function getBirthDay(): ?int
    {
        return $this->birthDay;
    }

    public function setBirthDate(?int $month, ?int $day): static
    {
        $this->birthMonth = $month;
        $this->birthDay = $day;

        return $this;
    }

    public function getRegisteredAt(): ?\DateTimeImmutable
    {
        return $this->registeredAt;
    }

    /**
     * @see UserInterface
     */
    public function getUserIdentifier(): string
    {
        return (string) $this->phone;
    }

    /**
     * @see UserInterface
     */
    public function getRoles(): array
    {
        return ['ROLE_CUSTOMER'];
    }

    #[\Deprecated]
    public function eraseCredentials(): void
    {
        // @deprecated, to be removed when upgrading to Symfony 8
    }

    /**
     * @return Collection<int, LoyaltyCard>
     */
    public function getLoyaltyCards(): Collection
    {
        return $this->loyaltyCards;
    }

    public function addLoyaltyCard(LoyaltyCard $loyaltyCard): static
    {
        if (!$this->loyaltyCards->contains($loyaltyCard)) {
            $this->loyaltyCards->add($loyaltyCard);
            $loyaltyCard->setCustomer($this);
        }

        return $this;
    }

    public function removeLoyaltyCard(LoyaltyCard $loyaltyCard): static
    {
        if ($this->loyaltyCards->removeElement($loyaltyCard)) {
            if ($loyaltyCard->getCustomer() === $this) {
                $loyaltyCard->setCustomer(null);
            }
        }

        return $this;
    }
}
