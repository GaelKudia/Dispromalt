---
name: circuit-validation
description: À lire AVANT toute modification des devis ou des demandes de matériel de Dispromalt (statuts, validations, tableaux de bord chef de service / coordonnateur / comptabilité / caisse, notifications, décaissement). Donne l'ordre obligatoire des validations.
---

# Circuit de validation

Règles métier fixées par le responsable du projet. Aucune étape ne peut être sautée,
ni à l'écran, ni par un appel direct à la route.

## Devis

Agent → Chef de service → Coordonnateur → Comptabilité

| Étape | Statut (`App\Entity\Devis`) | Qui agit |
|---|---|---|
| Créé | `STATUT_ATTENTE_CHEF` | Chef du service de l'agent |
| Validé chef | `STATUT_VALIDE_CHEF` | Coordonnateur |
| Validé coordonnateur | `STATUT_ATTENTE_COMPTA` | Comptabilité (aiguillage) |

Devis émis **par un chef de service** : il ne valide pas son propre devis, il part directement au
coordonnateur (créé en `STATUT_VALIDE_CHEF`).

Le chef de service peut transmettre ou rejeter. Son rejet exige un **motif**, enregistré dans le
suivi et envoyé à l'agent. Pour rejeter un devis avec un motif : `$devis->rejeter($motif)`.

Ensuite la comptabilité choisit : circuit complet (chef comptable → direction → comptabilité),
caisse, décaissement direct ou rejet.

Piège : `STATUT_ATTENTE_CHEF` vaut `'ATTENTE_CHEF_COMPTA'` en base, mais désigne le **chef de
service**. Le chef comptable, c'est `STATUT_ATTENTE_CHEF_COMPTABLE`.

## Demandes de matériel

Agent → Chef de service → Comptabilité → Stock

`En attente` → `Validé Chef` → `Validé Compta` → `Livré par le Stock`

Le **coordonnateur est seulement informé** (notification et liste en lecture seule) : il ne
valide pas. `Validé Coordon` n'est plus attribué aux demandes ; la comptabilité l'accepte
encore pour les anciennes.

## Règles à respecter

- Le chef est trouvé par le **service** du compte. Un compte sans service ne peut envoyer ni devis
  ni demande (`WorkflowNotifier::REFUS_SANS_SERVICE`), sauf le devis d'un chef de service.
- Deux services ne peuvent pas porter le même nom : l'agent et son chef se retrouveraient séparés.
- Chez le chef de service, les devis à valider les plus récents sont en premier.
- Chaque route de validation vérifie le statut précédent ET le rôle.
- La comptabilité ne voit ni ne traite un dossier avant les validations qui la précèdent.
- Un dossier en attente reste visible quelle que soit sa date (`DevisRepository::enAttente`).
  Le filtre par date ne concerne que l'historique.
- Chaque changement de statut d'un devis est tracé par `SuiviDevisListener` : toujours passer
  par `setStatut()` ou `rejeter()` + `flush()`, jamais par une requête SQL/DQL `UPDATE`.
- Au décaissement (caisse, comptabilité ou direct), l'agent est notifié avec le montant et le
  lieu de retrait (`WorkflowNotifier`).

## Argent : une seule caisse

- Un seul solde, celui de la caisse (`MouvementCaisseRepository::getSolde`), jamais de solde par rôle ou par personne.
- L'argent de la **comptabilité** (ses entrées et ses décaissements) ne vient pas de la caisse : mouvement marqué `horsCaisse`, jamais compté dans le solde ni affiché dans les mouvements de caisse. Aucune page ne parle de « solde » ou d'« argent » de la comptabilité.
- La **caisse** ne peut pas payer plus que son solde dans la devise du devis ; le devis reste en attente.
- La **comptabilité** décaisse sans dépendre de personne : le solde ne la bloque pas.
- Tout décaissement passe par `DashboardController::enregistrerDecaissement()` (verrou, une seule sortie d'argent) ; sans le verrou, rien n'est payé (`CaisseOccupeeException`).

## Avant de livrer

Adapter et lancer `tests/Integration/Controller/CircuitValidationTest.php`.
