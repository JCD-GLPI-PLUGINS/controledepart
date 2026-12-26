---
title: Guide utilisateur
nav_order: 2
has_children: true
permalink: /utilisateur/
---

# Guide utilisateur

Pressé ? Commencer par [En 5 minutes](en-5-minutes.md).

## Où se trouve le plugin

| Où | Pour quoi faire |
|---|---|
| **Gestion → Contrôle départ** | La page **À vérifier** : ouvrir un PC ou un lot en le scannant, et voir ce qui attend |
| **Gestion → Contrôle départ → Contrôles** | Tous les PC contrôlés, avec les filtres et l'export de GLPI |
| **Gestion → Contrôle départ → Lots** | Les PC d'une même commande |
| Dans un **ticket**, l'onglet **Contrôle départ** | Les PC du ticket, et le bouton **Nouveau contrôle** |
| **Gestion → Contrôle départ → Suivi** | Les chiffres, pour les personnes qui en ont le droit |

## Les mots à connaître

- **Fiche** : un PC, pour un passage à l'atelier. Le même PC qui revient dans six mois a une nouvelle fiche.
- **Contrôle** : la liste de points cochée par le technicien.
- **Validation** : l'accord du responsable.
- **Lot** : les PC neufs d'un même client et d'un même bon de commande, ou les PC d'un ticket.

## Les états d'un PC

| État | Ce que ça veut dire |
|---|---|
| **En préparation** | La liste n'est pas terminée, ou un point ne va pas |
| **Contrôlé** | La liste est terminée, aucune validation n'est demandée |
| **À vérifier** | Un responsable doit regarder |
| **Validé** | Le PC peut partir |
| **Refusé** | À corriger, puis à recontrôler. Le motif est sur la fiche |
| **Départ forcé** | Un responsable l'a laissé partir sans validation, avec un motif |
| **Parti** | Le PC est sorti |
| **Fermé** | Le PC ne partira pas (installé sur place, mis au rebut…), ou le constructeur l'a remplacé |

Les pages : [En 5 minutes](en-5-minutes.md), [Contrôler un PC](technicien.md), [Vérifier et valider](responsable.md), [Le départ](depart.md),
[Questions fréquentes](questions.md).
