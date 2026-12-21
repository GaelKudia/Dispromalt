<?php

namespace App\Entity;

use App\Repository\JourCalendrierRepository;
use Doctrine\ORM\Mapping as ORM;

/**
 * Exception au calendrier de travail, fixée par le comptable gestionnaire :
 *  - ouvrable = false : jour chômé (jour férié décrété, fermeture…) ;
 *  - ouvrable = true  : jour travaillé exceptionnel (un samedi, ou un férié légal maintenu).
 *
 * Sans exception, la règle par défaut s'applique : lundi au vendredi,
 * hors jours fériés légaux de la RDC (CalendrierPresence::FERIES_LEGAUX).
 */
#[ORM\Entity(repositoryClass: JourCalendrierRepository::class)]
#[ORM\UniqueConstraint(name: 'uniq_jour_calendrier_jour', fields: ['jour'])]
class JourCalendrier
{
    #[ORM\Id]
    #[ORM\GeneratedValue]
    #[ORM\Column]
    private ?int $id = null;

    #[ORM\Column(type: 'date_immutable')]
    private \DateTimeImmutable $jour;

    #[ORM\Column]
    private bool $ouvrable;

    #[ORM\Column(length: 150)]
    private string $libelle;

    #[ORM\ManyToOne(targetEntity: User::class)]
    #[ORM\JoinColumn(nullable: true, onDelete: 'SET NULL')]
    private ?User $creePar = null;

    #[ORM\Column]
    private \DateTimeImmutable $createdAt;

    public function __construct(\DateTimeImmutable $jour, bool $ouvrable, string $libelle)
    {
        $this->jour = $jour->setTime(0, 0);
        $this->ouvrable = $ouvrable;
        $this->libelle = trim($libelle) !== '' ? trim($libelle) : ($ouvrable ? 'Jour travaillé' : 'Jour férié');
        $this->createdAt = new \DateTimeImmutable();
    }

    public function getId(): ?int { return $this->id; }
    public function getJour(): \DateTimeImmutable { return $this->jour; }

    public function isOuvrable(): bool { return $this->ouvrable; }
    public function setOuvrable(bool $ouvrable): static { $this->ouvrable = $ouvrable; return $this; }

    public function getLibelle(): string { return $this->libelle; }
    public function setLibelle(string $libelle): static { $this->libelle = $libelle; return $this; }

    public function getCreePar(): ?User { return $this->creePar; }
    public function setCreePar(?User $user): static { $this->creePar = $user; return $this; }

    public function getCreatedAt(): \DateTimeImmutable { return $this->createdAt; }
}
