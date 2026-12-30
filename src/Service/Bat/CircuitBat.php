<?php

declare(strict_types=1);

namespace App\Service\Bat;

use App\Entity\Bat;
use App\Entity\BatImage;
use App\Entity\BatVisuel;
use App\Entity\Service;
use App\Entity\User;
use App\Exception\BatException;
use Doctrine\DBAL\LockMode;
use Doctrine\ORM\EntityManagerInterface;

/**
 * Circuit d'une fiche BAT. Seul endroit où son statut change :
 *
 *   Commercial → Infographie → Chef infographie → Client → Coordonnateur
 *   → Comptabilité → Digitale (impression) → Déco-Pub (livraison)
 *
 * Tout renvoi ramène à l'infographie ; une nouvelle version (visuels et couleurs) repasse
 * toutes les validations, accord du client compris. Seule l'infographie prépare les versions.
 */
class CircuitBat
{
    /** Étapes franchies d'un simple « valider » : statut => [statut suivant, trace]. */
    private const VALIDATIONS = [
        Bat::STATUT_ATTENTE_CHEF       => [Bat::STATUT_ATTENTE_CLIENT, 'Visa infographie'],
        Bat::STATUT_ATTENTE_COORDON    => [Bat::STATUT_ATTENTE_COMPTA, 'Certifié par le coordonnateur'],
        Bat::STATUT_ATTENTE_COMPTA     => [Bat::STATUT_ATTENTE_IMPRESSION, 'Visa comptabilité : bon pour impression'],
        Bat::STATUT_ATTENTE_IMPRESSION => [Bat::STATUT_ATTENTE_LIVRAISON, 'Imprimé'],
        Bat::STATUT_ATTENTE_LIVRAISON  => [Bat::STATUT_LIVRE, 'Livré'],
    ];

    /** Étapes d'où la fiche peut repartir à l'infographie. La comptabilité, elle, signale un problème. */
    private const RENVOIS = [
        Bat::STATUT_ATTENTE_CHEF       => 'Renvoyé par le chef infographie',
        Bat::STATUT_ATTENTE_CLIENT     => 'Modification demandée par le client',
        Bat::STATUT_ATTENTE_COORDON    => 'Renvoyé par le coordonnateur',
        Bat::STATUT_ATTENTE_IMPRESSION => 'Renvoyé par Digitale',
    ];

    public function __construct(
        private readonly EntityManagerInterface $em,
        private readonly DroitsBat $droits,
        private readonly FichiersBat $fichiers,
    ) {
    }

    public static function peutEtreValide(string $statut): bool
    {
        return isset(self::VALIDATIONS[$statut]);
    }

    public static function peutEtreRenvoye(string $statut): bool
    {
        return isset(self::RENVOIS[$statut]);
    }

    /** Numérote et enregistre une nouvelle fiche. */
    public function creer(Bat $bat, User $commercial): void
    {
        if (!$this->droits->peutCreer($commercial)) {
            throw new BatException('Seul le service commercial crée des fiches BAT.');
        }

        $connexion = $this->em->getConnection();
        if ((int) $connexion->executeQuery("SELECT GET_LOCK('dispromalt_bat_numero', 5)")->fetchOne() !== 1) {
            throw new BatException('Une autre fiche est en cours d\'enregistrement. Recommencez.');
        }

        try {
            $annee = (int) $bat->getCreatedAt()->format('Y');
            $dernier = (int) $this->em->createQuery('SELECT MAX(b.sequence) FROM ' . Bat::class . ' b WHERE b.annee = :annee')
                ->setParameter('annee', $annee)->getSingleScalarResult();
            $bat->numeroter($annee, $dernier + 1);
            $bat->setCommercial($commercial);
            $bat->passerA(Bat::STATUT_A_TRAITER, $commercial, 'Fiche créée');
            $this->em->persist($bat);
            $this->em->flush();
        } finally {
            $connexion->executeQuery("SELECT RELEASE_LOCK('dispromalt_bat_numero')")->fetchOne();
        }
    }

    public function prendre(Bat $bat, User $user): void
    {
        $this->agir($bat, $user, Bat::STATUT_A_TRAITER, function () use ($bat, $user): void {
            $bat->setInfographe($user);
            $bat->setInfographieDebut(new \DateTimeImmutable());
            $bat->ajouterVisuel(new BatVisuel($bat, 1));
            $bat->passerA(Bat::STATUT_EN_COURS, $user, 'Pris en charge par l\'infographie');
        });
    }

    /**
     * Ajoute un visuel au brouillon de l'infographie.
     *
     * @param array{support?: ?string, taille?: ?string, emplacement?: ?string, quantite?: ?string} $textes
     */
    public function ajouterImage(Bat $bat, User $user, mixed $fichier, array $textes): void
    {
        $this->preparer($bat, $user, function (BatVisuel $brouillon) use ($fichier, $textes): string {
            if (count($brouillon->getImages()) >= BatVisuel::MAX_IMAGES) {
                throw new BatException(sprintf('%d visuels au maximum par fiche.', BatVisuel::MAX_IMAGES));
            }
            $nom = $this->fichiers->enregistrerApercu($fichier);
            try {
                $this->decrire($brouillon->ajouterImage($nom), $textes);
            } catch (\Throwable $e) {
                $this->fichiers->supprimer($nom);
                throw $e;
            }

            return $nom;
        });
    }

    /** @param array{support?: ?string, taille?: ?string, emplacement?: ?string, quantite?: ?string} $textes */
    public function decrireImage(Bat $bat, User $user, int $image, array $textes): void
    {
        $this->preparer($bat, $user, fn (BatVisuel $b) => $this->decrire($this->image($b, $image), $textes));
    }

    /** Le fichier reste : une version déjà envoyée peut encore l'afficher. */
    public function retirerImage(Bat $bat, User $user, int $image): void
    {
        $this->preparer($bat, $user, fn (BatVisuel $b) => $b->retirerImage($this->image($b, $image)));
    }

    public function monterImage(Bat $bat, User $user, int $image): void
    {
        $this->preparer($bat, $user, fn (BatVisuel $b) => $b->monterImage($this->image($b, $image)));
    }

    /** @param array{0: ?string, 1: ?string, 2: ?string, 3: ?string} $cmjn */
    public function ajouterCouleur(Bat $bat, User $user, string $hex, ?string $pantone, array $cmjn): void
    {
        $this->preparer($bat, $user, fn (BatVisuel $b) => $b->ajouterCouleur($hex, $pantone, $cmjn));
    }

    public function retirerCouleur(Bat $bat, User $user, int $couleur): void
    {
        $this->preparer($bat, $user, function (BatVisuel $b) use ($couleur): void {
            $b->retirerCouleur($b->getCouleur($couleur) ?? throw new BatException('Cette couleur n\'est plus sur la fiche.'));
        });
    }

    /** Envoie le brouillon au chef ; celui du chef lui-même n'attend pas son propre visa. */
    public function deposerVisuel(Bat $bat, User $user, ?string $travail): void
    {
        if (!isset(Bat::TRAVAUX[$travail ?? ''])) {
            throw new BatException('Indiquez le travail effectué.');
        }

        $this->preparer($bat, $user, function (BatVisuel $brouillon) use ($bat, $user, $travail): void {
            $brouillon->envoyer($user);
            $nombre = count($brouillon->getImages());
            $bat->setInfographe($user);
            $bat->setInfographieFin(new \DateTimeImmutable());
            $bat->setTravail($travail);
            $bat->setMotifRejet(null);
            $chef  = $this->droits->estChefInfographie($user);
            $trace = sprintf('Version %d envoyée (%d visuel%s)', $brouillon->getVersion(), $nombre, $nombre > 1 ? 's' : '');
            $bat->passerA($chef ? Bat::STATUT_ATTENTE_CLIENT : Bat::STATUT_ATTENTE_CHEF, $user, $chef ? $trace . ', visa infographie' : $trace);
        });
    }

    /** Modifie le brouillon de l'infographie, sous verrou, à l'étape « visuel en préparation ». */
    private function preparer(Bat $bat, User $user, callable $action): void
    {
        $this->agir($bat, $user, Bat::STATUT_EN_COURS, function () use ($bat, $action): ?string {
            $brouillon = $bat->getBrouillon();
            if ($brouillon === null) {
                $brouillon = new BatVisuel($bat, $bat->getDerniereVersion() + 1, $bat->getVisuel());
                $bat->ajouterVisuel($brouillon);
            }
            $resultat = $action($brouillon);

            return is_string($resultat) ? $resultat : null;
        });
    }

    private function image(BatVisuel $brouillon, int $id): BatImage
    {
        return $brouillon->getImage($id) ?? throw new BatException('Ce visuel n\'est plus sur la fiche.');
    }

    /** @param array{support?: ?string, taille?: ?string, emplacement?: ?string, quantite?: ?string} $textes */
    private function decrire(BatImage $image, array $textes): void
    {
        $image->decrire($textes['support'] ?? null, $textes['taille'] ?? null, $textes['emplacement'] ?? null, $textes['quantite'] ?? null);
    }

    /** Accord recueilli sur place : signature au doigt, ou photo de la fiche signée. */
    public function accorderClient(Bat $bat, User $user, int $version, string $nomClient, string $signature, mixed $papier): void
    {
        $nomClient = trim($nomClient);
        if ($nomClient === '' || mb_strlen($nomClient) > 180) {
            throw new BatException('Indiquez le nom de la personne qui valide pour le client.');
        }

        $this->agir($bat, $user, Bat::STATUT_ATTENTE_CLIENT, function () use ($bat, $user, $version, $nomClient, $signature, $papier): string {
            $visuel = $bat->getVisuel();
            if ($visuel === null || $visuel->getVersion() !== $version) {
                throw new BatException('Le visuel a changé entre-temps. Montrez la nouvelle version au client.');
            }

            if ($papier !== null) {
                $mode = BatVisuel::ACCORD_PAPIER;
                $nom  = $this->fichiers->enregistrer($papier);
            } else {
                $mode = BatVisuel::ACCORD_SIGNATURE;
                $nom  = $this->fichiers->enregistrerSignature($signature);
            }
            $visuel->accorder($mode, $nomClient, $nom, $user);
            $bat->passerA(Bat::STATUT_ATTENTE_COORDON, $user, sprintf('Accord du client (version %d) : %s', $version, mb_substr($nomClient, 0, 130)));

            return $nom;
        });
    }

    /** Lien de validation à envoyer au client par WhatsApp ou e-mail ; un nouveau lien remplace l'ancien. */
    public function creerLienClient(Bat $bat, User $user): void
    {
        $this->agir($bat, $user, Bat::STATUT_ATTENTE_CLIENT, function () use ($bat, $user): void {
            $visuel = $bat->getVisuel() ?? throw new BatException('Aucune version à montrer au client.');
            $visuel->creerLien();
            $bat->tracer($user, sprintf('Lien de validation créé pour le client (version %d)', $visuel->getVersion()));
        });
    }

    /** Le client signe lui-même, depuis le lien : la fiche part au coordonnateur. */
    public function accorderEnLigne(BatVisuel $visuel, string $nomClient, string $signature): void
    {
        $nomClient = $this->nomClient($nomClient);
        $bat = $visuel->getBat();
        $this->verrouiller($bat, function () use ($bat, $visuel, $nomClient, $signature): string {
            $this->exigerLien($bat, $visuel);
            $nom = $this->fichiers->enregistrerSignature($signature);
            $visuel->accorder(BatVisuel::ACCORD_LIEN, $nomClient, $nom, 'le client, par le lien envoyé');
            $bat->passerA(Bat::STATUT_ATTENTE_COORDON, null, sprintf('Accord du client en ligne (version %d) : %s', $visuel->getVersion(), mb_substr($nomClient, 0, 120)));

            return $nom;
        });
    }

    /** Le client demande une modification depuis le lien : la fiche retourne à l'infographie. */
    public function refuserEnLigne(BatVisuel $visuel, string $nomClient, string $motif): void
    {
        $nomClient = $this->nomClient($nomClient);
        $motif = trim($motif);
        if ($motif === '') {
            throw new BatException('Décrivez la modification souhaitée.');
        }
        $motif = $this->motif(mb_substr($nomClient, 0, 60) . ' : ' . $motif);
        $bat = $visuel->getBat();
        $this->verrouiller($bat, function () use ($bat, $visuel, $motif): void {
            $this->exigerLien($bat, $visuel);
            $visuel->fermerLien();
            $bat->setMotifRejet($motif);
            $bat->ajouterVisuel(new BatVisuel($bat, $bat->getDerniereVersion() + 1, $visuel));
            $bat->passerA(Bat::STATUT_EN_COURS, null, self::RENVOIS[Bat::STATUT_ATTENTE_CLIENT] . ' (en ligne)', $motif);
        });
    }

    private function exigerLien(Bat $bat, BatVisuel $visuel): void
    {
        if (!$bat->lienClientOuvert($visuel)) {
            throw new BatException('Ce lien n\'est plus valide. Contactez votre commercial Dispromalt.');
        }
    }

    private function nomClient(string $nom): string
    {
        $nom = trim($nom);
        if ($nom === '' || mb_strlen($nom) > 180) {
            throw new BatException('Indiquez votre nom.');
        }

        return $nom;
    }

    /**
     * @param string   $etape   statut affiché à l'utilisateur au moment du clic
     * @param int|null $atelier à la certification : atelier d'impression choisi par le coordonnateur
     */
    public function valider(Bat $bat, User $user, string $etape, ?int $atelier = null): void
    {
        [$suivant, $trace] = self::VALIDATIONS[$etape] ?? throw new BatException('Action impossible à cette étape.');

        $this->agir($bat, $user, $etape, function () use ($bat, $user, $etape, $atelier, $suivant, $trace): void {
            if ($etape === Bat::STATUT_ATTENTE_COORDON) {
                $choisi = $this->atelier($atelier);
                $bat->setAtelier($choisi);
                if ($choisi !== null) {
                    $trace .= ' — impression : ' . $choisi->getNom();
                }
            }
            $bat->passerA($suivant, $user, $trace);
        });
    }

    /** Le coordonnateur confie la fiche à un autre atelier, tant qu'elle n'est pas imprimée. Rend vrai si l'atelier a changé. */
    public function changerAtelier(Bat $bat, User $user, int $atelier): bool
    {
        $change = false;
        $this->verrouiller($bat, function () use ($bat, $user, $atelier, &$change): void {
            if (!$this->droits->peutChangerAtelier($user, $bat)) {
                throw new BatException('L\'atelier ne peut plus être changé.');
            }
            $choisi = $this->atelier($atelier) ?? throw new BatException('Choisissez l\'atelier d\'impression.');
            if ($bat->getAtelier()?->getId() !== $choisi->getId()) {
                $bat->setAtelier($choisi);
                $bat->tracer($user, 'Impression confiée à ' . $choisi->getNom());
                $change = true;
            }
        });

        return $change;
    }

    /** Atelier choisi parmi ceux proposés ; un seul atelier se choisit tout seul, aucun laisse la fiche sans atelier. */
    private function atelier(?int $id): ?Service
    {
        $ateliers = $this->droits->ateliers();
        if (count($ateliers) <= 1) {
            return $ateliers[0] ?? null;
        }
        foreach ($ateliers as $a) {
            if ($a->getId() === $id) {
                return $a;
            }
        }

        throw new BatException('Choisissez l\'atelier d\'impression (' . implode(' ou ', array_map(static fn (Service $s) => $s->getNom(), $ateliers)) . ').');
    }

    public function renvoyer(Bat $bat, User $user, string $etape, string $motif): void
    {
        $trace = self::RENVOIS[$etape] ?? throw new BatException('Action impossible à cette étape.');
        $motif = $this->motif($motif);

        $this->agir($bat, $user, $etape, function () use ($bat, $user, $trace, $motif): void {
            $bat->setMotifRejet($motif);
            // L'infographe repart de la version refusée et n'y change que ce qu'il faut.
            $bat->ajouterVisuel(new BatVisuel($bat, $bat->getDerniereVersion() + 1, $bat->getVisuel()));
            $bat->passerA(Bat::STATUT_EN_COURS, $user, $trace, $motif);
        });
    }

    /**
     * L'infographie reprend sa version envoyée pour la corriger, avant la certification du coordonnateur.
     * Comme un renvoi : la version suivante repasse le chef infographie et l'accord du client.
     *
     * @param string $etape statut affiché à l'utilisateur au moment du clic
     */
    public function reprendre(Bat $bat, User $user, string $etape, string $motif): void
    {
        $motif = $this->motif($motif);
        $this->verrouiller($bat, function () use ($bat, $user, $etape, $motif): void {
            if ($bat->getStatut() !== $etape) {
                throw new BatException('Cette fiche a déjà avancé : ' . $bat->getStatutLibelle() . '.');
            }
            if (!$this->droits->peutReprendre($user, $etape)) {
                throw new BatException('Cette fiche ne peut plus être reprise par l\'infographie.');
            }
            $bat->setMotifRejet($motif);
            $bat->ajouterVisuel(new BatVisuel($bat, $bat->getDerniereVersion() + 1, $bat->getVisuel()));
            $bat->passerA(Bat::STATUT_EN_COURS, $user, Bat::TRACE_REPRISE, $motif);
        });
    }

    /** Problème de paiement : la fiche reste à la comptabilité, l'accord du client est gardé. */
    public function signaler(Bat $bat, User $user, string $motif): void
    {
        $motif = $this->motif($motif);
        $this->agir($bat, $user, Bat::STATUT_ATTENTE_COMPTA, fn () => $bat->tracer($user, 'Problème signalé par la comptabilité', $motif));
    }

    public function annuler(Bat $bat, User $user, string $motif): void
    {
        $motif = $this->motif($motif);
        $this->verrouiller($bat, function () use ($bat, $user, $motif): void {
            if (!$this->droits->peutAnnuler($user, $bat)) {
                throw new BatException('Cette fiche ne peut plus être annulée.');
            }
            $bat->setMotifRejet($motif);
            $bat->passerA(Bat::STATUT_ANNULE, $user, 'Fiche annulée', $motif);
        });
    }

    private function agir(Bat $bat, User $user, string $etape, callable $action): void
    {
        $this->verrouiller($bat, function () use ($bat, $user, $etape, $action): ?string {
            if ($bat->getStatut() !== $etape) {
                throw new BatException('Cette fiche a déjà avancé : ' . $bat->getStatutLibelle() . '.');
            }
            if (!$this->droits->peutTraiter($user, $etape, $bat)) {
                throw new BatException('Cette étape ne relève pas de votre service.');
            }

            return $action();
        });
    }

    /**
     * Relit la fiche sous verrou : deux clics simultanés ne franchissent pas deux fois une étape.
     * L'action rend le nom du fichier qu'elle a écrit, effacé si l'enregistrement échoue.
     */
    private function verrouiller(Bat $bat, callable $action): void
    {
        $connexion = $this->em->getConnection();
        $connexion->beginTransaction();
        $fichier = null;
        try {
            $this->em->refresh($bat, LockMode::PESSIMISTIC_WRITE);
            $fichier = $action();
            $this->em->flush();
            $connexion->commit();
        } catch (\Throwable $e) {
            if ($connexion->isTransactionActive()) {
                $connexion->rollBack();
            }
            if (is_string($fichier)) {
                $this->fichiers->supprimer($fichier);
            }
            throw $e;
        }
    }

    private function motif(string $motif): string
    {
        $motif = trim($motif);
        if ($motif === '') {
            throw new BatException('Le motif est obligatoire.');
        }

        return mb_substr($motif, 0, 500);
    }
}
