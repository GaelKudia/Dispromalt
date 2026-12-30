<?php

namespace App\Entity;

use App\Repository\ServiceRepository;
use Doctrine\Common\Collections\ArrayCollection;
use Doctrine\Common\Collections\Collection;
use Doctrine\ORM\Mapping as ORM;
use Symfony\Bridge\Doctrine\Validator\Constraints\UniqueEntity;
use Symfony\Component\Validator\Constraints as Assert;

#[ORM\Entity(repositoryClass: ServiceRepository::class)]
// Contrôle dans le formulaire, pas en base : un doublon déjà présent ferait échouer la migration.
#[UniqueEntity(fields: ['nom'], message: 'Un service porte déjà ce nom.')]
class Service
{
    /** Rôle du service dans le circuit des BAT (voir App\Service\Bat\CircuitBat). */
    public const BAT_COMMERCIAL  = 'COMMERCIAL';
    public const BAT_INFOGRAPHIE = 'INFOGRAPHIE';
    public const BAT_IMPRESSION  = 'IMPRESSION';
    public const BAT_DECO_PUB    = 'DECO_PUB';

    public const FONCTIONS_BAT = [
        self::BAT_COMMERCIAL  => 'Commercial : crée les fiches et recueille l\'accord du client',
        self::BAT_INFOGRAPHIE => 'Infographie : prépare et contrôle le visuel',
        self::BAT_IMPRESSION  => 'Digitale : imprime',
        self::BAT_DECO_PUB    => 'Déco-Pub : livre ou pose',
    ];

    #[ORM\Id]
    #[ORM\GeneratedValue]
    #[ORM\Column]
    private ?int $id = null;

    #[ORM\Column(length: 255)]
    #[Assert\NotBlank(message: 'Indiquez le nom du service.')]
    private ?string $nom = null;

    #[ORM\Column(length: 20, nullable: true)]
    private ?string $fonctionBat = null;

    /**
     * Service dont celui-ci est un sous-service (ex. Digital 1 et Digital 2 dans Numérique).
     * Le service parent voit tout ce que font ses sous-services. Un seul niveau.
     */
    #[ORM\ManyToOne(targetEntity: self::class, inversedBy: 'sousServices')]
    #[ORM\JoinColumn(nullable: true, onDelete: 'SET NULL')]
    private ?Service $parent = null;

    /** @var Collection<int, Service> */
    #[ORM\OneToMany(targetEntity: self::class, mappedBy: 'parent')]
    #[ORM\OrderBy(['nom' => 'ASC'])]
    private Collection $sousServices;

    /**
     * @var Collection<int, User>
     */
    #[ORM\OneToMany(targetEntity: User::class, mappedBy: 'service')]
    private Collection $users;

    public function __construct()
    {
        $this->users = new ArrayCollection();
        $this->sousServices = new ArrayCollection();
    }

    public function getParent(): ?Service
    {
        return $this->parent;
    }

    /** @throws \InvalidArgumentException si le rattachement ferait plus d'un niveau */
    public function setParent(?Service $parent): static
    {
        // Les sous-services de celui-ci sont contrôlés par l'appelant (la collection inverse n'est pas à jour en mémoire).
        if ($parent !== null && ($parent === $this || $parent->getParent() !== null)) {
            throw new \InvalidArgumentException('Un sous-service se rattache à un service principal, sur un seul niveau.');
        }
        $this->parent = $parent;

        return $this;
    }

    /** @return Collection<int, Service> */
    public function getSousServices(): Collection
    {
        return $this->sousServices;
    }

    public function aDesSousServices(): bool
    {
        return !$this->sousServices->isEmpty();
    }

    public function getId(): ?int
    {
        return $this->id;
    }

    public function getNom(): ?string
    {
        return $this->nom;
    }

    public function setNom(?string $nom): static
    {
        $this->nom = $nom;

        return $this;
    }

    public function getFonctionBat(): ?string
    {
        return $this->fonctionBat;
    }

    public function setFonctionBat(?string $fonctionBat): static
    {
        if ($fonctionBat !== null && !isset(self::FONCTIONS_BAT[$fonctionBat])) {
            throw new \InvalidArgumentException('Fonction BAT inconnue : ' . $fonctionBat);
        }
        $this->fonctionBat = $fonctionBat;

        return $this;
    }

    /**
     * @return Collection<int, User>
     */
    public function getUsers(): Collection
    {
        return $this->users;
    }

    public function addUser(User $user): static
    {
        if (!$this->users->contains($user)) {
            $this->users->add($user);
            $user->setService($this);
        }

        return $this;
    }

    public function removeUser(User $user): static
    {
        if ($this->users->removeElement($user)) {
            if ($user->getService() === $this) {
                $user->setService(null);
            }
        }

        return $this;
    }
}