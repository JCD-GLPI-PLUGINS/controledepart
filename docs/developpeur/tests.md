---
title: Tests
parent: Documentation développeur
nav_order: 2
---

# Tests

La CI (`.github/workflows/ci.yml`) installe un vrai GLPI 11 sur une base jetable. Elle fait :

| Étape | Fichier |
|---|---|
| Syntaxe, PHP 8.2 à 8.5 | `php -l` |
| Chargement de chaque classe | `.github/ci/load_classes.php` |
| Parcours des pages et de leurs onglets, journal d'erreurs vide | `.github/ci/smoke.py` |
| Règles du plugin | `.github/ci/test_moteur.php` |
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
| `responsable` | Qui peut valider, auto-validation, remplaçants, deux validations à la suite |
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
| `occupe` | Verrou pris par un autre : le départ est noté, puis repris une seule fois |

## Avant de livrer

- Monter `PLUGIN_CONTROLEDEPART_ASSETS_REV` si un fichier de `public/` change.
- Un gabarit Twig modifié après une livraison se **renomme** : en production, GLPI garde l'ancien, déjà compilé, sous le même nom.
- Vérifier au navigateur les pages touchées, en thème clair, en thème sombre et à la largeur d'un téléphone.
