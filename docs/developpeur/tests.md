---
title: Tests
parent: Documentation développeur
nav_order: 2
---

# Tests

La CI (`.github/workflows/ci.yml`) installe un vrai GLPI 12 sur une base jetable. Elle fait :

| Étape | Fichier |
|---|---|
| Syntaxe, PHP 8.3 à 8.5 | `php -l` |
| Chargement de chaque classe | `.github/ci/load_classes.php` |
| Parcours des pages et de leurs onglets, journal d'erreurs vide | `.github/ci/smoke.py` |
| Règles du plugin | `.github/ci/test_moteur.php` |
| Contrat d'échange, par de vrais appels HTTP | `.github/ci/test_api.php` |
| Mémoire dépassée : la réponse reste du JSON | `.github/ci/api_panne.php` |
| Désinstallation sans reste, puis réinstallation | dans le workflow |

## Les règles du plugin

```sh
php .github/ci/test_moteur.php /chemin/vers/glpi            # tout
php .github/ci/test_moteur.php /chemin/vers/glpi lots sav   # deux parties
```

**Sur une base d'essai seulement** : l'essai crée des clients, des tickets, des comptes et change les réglages.

| Partie | Ce qu'elle vérifie |
|---|---|
| `codes` | Nettoyage, faux numéros, recherche exacte, codes ambigus, numéros internes, code-barres |
| `niveaux` | Les quatre niveaux, les exceptions héritées, un niveau monté ou baissé en cours de route |
| `sav` | Fiche de SAV, contrôle de Socle ajouté, PC neuf devenu SAV |
| `responsable` | Qui peut valider, groupes et utilisateurs, auto-validation, remplaçants, deux validations à la suite |
| `lots` | Tirage, complément, quantité, fermeture, refus du lot entier, PC sorti du lot |
| `dossier` | Client, bon de commande et numéro corrigés |
| `depart` | Départ, départ annulé, départ non contrôlé, départ forcé, nouveau passage |
| `tickets` | Résolution bloquée (écran, solution, règle), réouverture, transfert, suppression, tickets d'atelier |
| `relance` | Rappel groupé, demande oubliée |
| `savlot` | Ticket à plusieurs PC, rapport régénéré, SAV rattaché après coup, PC inconnu forcé |
| `lots2` | Lots faits à la main, départ partiel, lots réunis, niveaux mêlés, types de matériel changés, fiche fermée qui part |
| `suppressions` | Client supprimé ou remplacé, groupe des responsables, ordinateur supprimé |
| `tickets2` | Fusion, corbeille, reprise par la tâche automatique, compteur du niveau 3, interface simplifiée |
| `recherche` | Filtres (dont « sauf »), droits sur les refus, contenu et destinataires des rappels |
| `bons` | Comparaison du numéro de série et du bon |
| `facade` | Ce que RP et Gestion appellent : un ou plusieurs PC, un ou plusieurs bons, départ, archive |
| `retours` | PC revenu du constructeur, numéro corrigé transmis, texte d'une solution refusée gardé |
| `transition` | Ticket d'atelier jamais contrôlé : vrais numéros au départ, période de transition, liens du menu |
| `suivi` | Chaque nombre du Suivi est celui de la liste qu'il ouvre ; départ compté le jour où il a lieu |
| `gestion` | Bon écrit pour un autre PC : arrêté, montré sur la fiche, puis départ forcé. Passée si Gestion n'est pas installé |
| `phrases` | Ce que disent les écrans : défaut, demande pas partie, PC dont le bon n'est pas signé |
| `relecture` | PC remplacé par le constructeur, bon sans PC, plusieurs PC dans une fenêtre, marque vidée, lot refusé en entier |
| `rapports` | Réglage « Rapports contrôlés » : ce qui attend, ce qui reste libre, les bons, le départ noté ; onglet du ticket et groupe attribué |
| `occupe` | Verrou pris par un autre : le départ est noté, puis repris une seule fois |

## Le contrat d'échange

```sh
php .github/ci/test_api.php /chemin/vers/glpi http://127.0.0.1:8088            # tout
php .github/ci/test_api.php /chemin/vers/glpi http://127.0.0.1:8088 lots sav   # deux parties
```

Il faut une base d'essai **et** ce GLPI servi à l'adresse donnée. Une partie par règle de [Contrat d'échange](api.md) :

| Partie | Ce qu'elle vérifie |
|---|---|
| `acces` | Clé absente, inconnue, révoquée, du mauvais type ; en-tête de secours ; méthode ; ni cache ni cookie |
| `ping` | Niveaux, exceptions avec les sous-entités |
| `corps`, `champs`, `numeros` | JSON abîmé, version, taille ; longueurs, valeurs, dates ; faux numéros, numéros internes |
| `une_fois` | Même envoi, contenu différent, identifiant d'un envoi refusé |
| `niveaux`, `resultat`, `nature` | Les quatre niveaux, conforme ou non, `nouveau`, `correction`, `dossier` |
| `ordre` | Messages reçus en désordre |
| `client`, `lots`, `sav` | Client inconnu, retiré, complété à la main ; quantité, lot terminé, complément ; tickets d'atelier |
| `parti`, `auto` | PC déjà parti ; validation d'office |
| `evenements` | Déploiement sur chaque état |
| `etat`, `etat_lot`, `etat_bon` | Chaque motif, transition, code ambigu, 501 PC, bon de livraison |
| `sorties`, `liste` | Départ, code inconnu, forçage, départ en retard ; les plus anciens d'abord |
| `bons`, `bons2` | Bon connu de Gestion : retrouvé par son texte, scanné avec le PC ou après, deux colis, plusieurs PC et plusieurs bons, niveau du client. Passées si Gestion est absent |
| `ancien`, `ordre2`, `passages2` | Message d'un ancien passage, clé USB en retard, contrôle reçu avant la liste d'un nouveau ticket d'atelier ; contrôles à la même heure |
| `dossier` | Dossier trop ancien, numéro corrigé dans GLPI, PC déjà parti |
| `constructeur` | Envoi chez le constructeur, retour |
| `lots2`, `lots3` | Client ou commande corrigés sur un lot terminé, un PC à la fois ; PC revenu, sorti du lot ou parti avant son contrôle ; lot terminé auquel il manque un PC |
| `sorties2` | Refus passé outre, validé après son départ, un seul mail par envoi, transition |
| `longueurs`, `proposer` | Longs commentaires, lettres qui doublent en majuscules ; clients proposés, écrans de la fiche et du lot |
| `limites`, `journal` | Trop d'appels, plugin occupé ; aucune clé ni donnée dans le journal |

## Avant de livrer

- Monter `PLUGIN_CONTROLEDEPART_ASSETS_REV` si un fichier de `public/` change.
- Un gabarit Twig modifié après une livraison se **renomme** : en production, GLPI garde l'ancien, déjà compilé, sous le même nom.
- Vérifier au navigateur les pages touchées, en thème clair, en thème sombre et à la largeur d'un téléphone.
