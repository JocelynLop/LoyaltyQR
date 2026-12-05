<?php

namespace App\Entity;

use App\Repository\BusinessRepository;
use Doctrine\Common\Collections\ArrayCollection;
use Doctrine\Common\Collections\Collection;
use Doctrine\DBAL\Types\Types;
use Doctrine\ORM\Mapping as ORM;
use Symfony\Bridge\Doctrine\Validator\Constraints\UniqueEntity;
use Symfony\Component\Security\Core\User\PasswordAuthenticatedUserInterface;
use Symfony\Component\Security\Core\User\UserInterface;

/**
 * Entidad que representa a un negocio (comercio/empresa) registrado en Loyalty QR.
 *
 * Actúa simultáneamente como:
 * 1. Usuario autenticable en el firewall principal de Symfony (`UserInterface`).
 * 2. Contenedor raíz del modelo multi-negocio (propietario de programas, clientes y tarjetas).
 * 3. Configuración visual y de marca (logotipo, colores, estilo de tarjeta, iconos y plantilla de WhatsApp).
 */
#[ORM\Entity(repositoryClass: BusinessRepository::class)]
#[ORM\UniqueConstraint(name: 'UNIQ_IDENTIFIER_EMAIL', fields: ['email'])]
#[UniqueEntity(fields: ['email'], message: 'There is already an account with this email')]
class Business implements UserInterface, PasswordAuthenticatedUserInterface
{
    /** Identificador único autoincremental del negocio. */
    #[ORM\Id]
    #[ORM\GeneratedValue]
    #[ORM\Column]
    private ?int $id = null;

    /** Correo electrónico de acceso (único en el sistema; identificador de login). */
    #[ORM\Column(length: 180)]
    private ?string $email = null;

    /**
     * Roles de seguridad asignados al negocio en Symfony.
     *
     * @var list<string>
     */
    #[ORM\Column]
    private array $roles = [];

    /**
     * Contraseña encriptada con el algoritmo configurado en `security.yaml` (`auto`).
     *
     * @var string
     */
    #[ORM\Column]
    private ?string $password = null;

    /** Nombre comercial visible en el panel, portal de clientes y tarjetas digitales. */
    #[ORM\Column(length: 255)]
    private ?string $businessName = null;

    /** Ruta pública relativa del logotipo subido (ej. `/uploads/logos/biz-3-xxxx.png`). */
    #[ORM\Column(length: 255, nullable: true)]
    private ?string $logoPath = null;

    /** Color principal de marca en formato hexadecimal (`#rrggbb`). */
    #[ORM\Column(length: 255)]
    private ?string $primaryColor = null;

    /** Color secundario o de acento en formato hexadecimal (opcional). */
    #[ORM\Column(length: 20, nullable: true)]
    private ?string $secondaryColor = null;

    /** Clave de estilo visual de la tarjeta (`gradient`, `dark`, `light`, `pattern`, `vibrant`). */
    #[ORM\Column(length: 30, options: ['default' => 'gradient'])]
    private string $cardStyle = 'gradient';

    /** Clave del icono SVG usado para los sellos completados (catálogo en `BrandThemeService::STAMP_ICONS`). */
    #[ORM\Column(length: 30, options: ['default' => 'check'])]
    private string $stampIcon = 'check';

    /** Forma geométrica de las casillas de sellos (`circle`, `rounded`, `square`, `pill`). */
    #[ORM\Column(length: 20, options: ['default' => 'circle'])]
    private string $stampShape = 'circle';

    /** Subtítulo o etiqueta breve mostrada encima del nombre del negocio en la tarjeta. */
    #[ORM\Column(length: 120, nullable: true)]
    private ?string $cardSubtitle = null;

    /** Código de país (lada) por defecto para construir enlaces `wa.me` de WhatsApp (ej. `52`). */
    #[ORM\Column(length: 6, options: ['default' => '52'])]
    private string $whatsappCountryCode = '52';

    /** Plantilla personalizada de WhatsApp para clientes inactivos (admite variables como `{cliente}`, `{sellos}`, etc.). */
    #[ORM\Column(type: Types::TEXT, nullable: true)]
    private ?string $whatsappTemplate = null;

    /** Descripción comercial breve mostrada en el portal público del programa. */
    #[ORM\Column(type: Types::TEXT, nullable: true)]
    private ?string $description = null;

    /** Información de contacto o dirección mostrada al pie del portal y listado del cliente. */
    #[ORM\Column(length: 255, nullable: true)]
    private ?string $contactInfo = null;

    /**
     * Programas de recompensa creados por este negocio.
     *
     * @var Collection<int, RewardProgram>
     */
    #[ORM\OneToMany(targetEntity: RewardProgram::class, mappedBy: 'business')]
    private Collection $rewardPrograms;

    /**
     * Tarjetas de lealtad emitidas bajo este negocio.
     *
     * @var Collection<int, LoyaltyCard>
     */
    #[ORM\OneToMany(targetEntity: LoyaltyCard::class, mappedBy: 'business')]
    private Collection $loyaltyCards;

    /**
     * Clientes registrados exclusivamente en este negocio (aislamiento multi-tenant).
     *
     * @var Collection<int, Customer>
     */
    #[ORM\OneToMany(targetEntity: Customer::class, mappedBy: 'business')]
    private Collection $customers;

    public function __construct()
    {
        $this->rewardPrograms = new ArrayCollection();
        $this->loyaltyCards = new ArrayCollection();
        $this->customers = new ArrayCollection();
    }

    public function getId(): ?int
    {
        return $this->id;
    }

    public function getEmail(): ?string
    {
        return $this->email;
    }

    public function setEmail(string $email): static
    {
        $this->email = $email;

        return $this;
    }

    /**
     * A visual identifier that represents this user.
     *
     * @see UserInterface
     */
    public function getUserIdentifier(): string
    {
        return (string) $this->email;
    }

    /**
     * @see UserInterface
     */
    public function getRoles(): array
    {
        $roles = $this->roles;
        // guarantee every user at least has ROLE_USER
        $roles[] = 'ROLE_USER';

        return array_unique($roles);
    }

    /**
     * @param list<string> $roles
     */
    public function setRoles(array $roles): static
    {
        $this->roles = $roles;

        return $this;
    }

    /**
     * @see PasswordAuthenticatedUserInterface
     */
    public function getPassword(): ?string
    {
        return $this->password;
    }

    public function setPassword(string $password): static
    {
        $this->password = $password;

        return $this;
    }

    /**
     * Ensure the session doesn't contain actual password hashes by CRC32C-hashing them, as supported since Symfony 7.3.
     */
    public function __serialize(): array
    {
        $data = (array) $this;
        $data["\0" . self::class . "\0password"] = hash('crc32c', $this->password);
        
        return $data;
    }

    #[\Deprecated]
    public function eraseCredentials(): void
    {
        // @deprecated, to be removed when upgrading to Symfony 8
    }

    public function getBusinessName(): ?string
    {
        return $this->businessName;
    }

    public function setBusinessName(string $businessName): static
    {
        $this->businessName = $businessName;

        return $this;
    }

    public function getLogoPath(): ?string
    {
        return $this->logoPath;
    }

    public function setLogoPath(?string $logoPath): static
    {
        $this->logoPath = $logoPath;

        return $this;
    }

    public function getPrimaryColor(): ?string
    {
        return $this->primaryColor;
    }

    public function setPrimaryColor(string $primaryColor): static
    {
        $this->primaryColor = $primaryColor;

        return $this;
    }

    public function getSecondaryColor(): ?string
    {
        return $this->secondaryColor;
    }

    public function setSecondaryColor(?string $secondaryColor): static
    {
        $this->secondaryColor = $secondaryColor;

        return $this;
    }

    public function getCardStyle(): string
    {
        return $this->cardStyle ?: 'gradient';
    }

    public function setCardStyle(string $cardStyle): static
    {
        $this->cardStyle = $cardStyle;

        return $this;
    }

    public function getStampIcon(): string
    {
        return $this->stampIcon ?: 'check';
    }

    public function setStampIcon(string $stampIcon): static
    {
        $this->stampIcon = $stampIcon;

        return $this;
    }

    public function getStampShape(): string
    {
        return $this->stampShape ?: 'circle';
    }

    public function setStampShape(string $stampShape): static
    {
        $this->stampShape = $stampShape;

        return $this;
    }

    public function getCardSubtitle(): ?string
    {
        return $this->cardSubtitle;
    }

    public function setCardSubtitle(?string $cardSubtitle): static
    {
        $this->cardSubtitle = $cardSubtitle;

        return $this;
    }

    public function getWhatsappCountryCode(): string
    {
        return $this->whatsappCountryCode ?: '52';
    }

    public function setWhatsappCountryCode(string $whatsappCountryCode): static
    {
        $this->whatsappCountryCode = $whatsappCountryCode;

        return $this;
    }

    public function getWhatsappTemplate(): ?string
    {
        return $this->whatsappTemplate;
    }

    public function setWhatsappTemplate(?string $whatsappTemplate): static
    {
        $this->whatsappTemplate = $whatsappTemplate;

        return $this;
    }

    public function getDescription(): ?string
    {
        return $this->description;
    }

    public function setDescription(?string $description): static
    {
        $this->description = $description;

        return $this;
    }

    public function getContactInfo(): ?string
    {
        return $this->contactInfo;
    }

    public function setContactInfo(?string $contactInfo): static
    {
        $this->contactInfo = $contactInfo;

        return $this;
    }

    /**
     * @return Collection<int, RewardProgram>
     */
    public function getRewardPrograms(): Collection
    {
        return $this->rewardPrograms;
    }

    public function addRewardProgram(RewardProgram $rewardProgram): static
    {
        if (!$this->rewardPrograms->contains($rewardProgram)) {
            $this->rewardPrograms->add($rewardProgram);
            $rewardProgram->setBusiness($this);
        }

        return $this;
    }

    public function removeRewardProgram(RewardProgram $rewardProgram): static
    {
        if ($this->rewardPrograms->removeElement($rewardProgram)) {
            // set the owning side to null (unless already changed)
            if ($rewardProgram->getBusiness() === $this) {
                $rewardProgram->setBusiness(null);
            }
        }

        return $this;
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
            $loyaltyCard->setBusiness($this);
        }

        return $this;
    }

    public function removeLoyaltyCard(LoyaltyCard $loyaltyCard): static
    {
        if ($this->loyaltyCards->removeElement($loyaltyCard)) {
            // set the owning side to null (unless already changed)
            if ($loyaltyCard->getBusiness() === $this) {
                $loyaltyCard->setBusiness(null);
            }
        }

        return $this;
    }

    /**
     * @return Collection<int, Customer>
     */
    public function getCustomers(): Collection
    {
        return $this->customers;
    }

    public function addCustomer(Customer $customer): static
    {
        if (!$this->customers->contains($customer)) {
            $this->customers->add($customer);
            $customer->setBusiness($this);
        }

        return $this;
    }

    public function removeCustomer(Customer $customer): static
    {
        if ($this->customers->removeElement($customer)) {
            if ($customer->getBusiness() === $this) {
                $customer->setBusiness(null);
            }
        }

        return $this;
    }
}
