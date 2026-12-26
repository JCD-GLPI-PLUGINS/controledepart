---
title: Le départ
parent: Guide utilisateur
nav_order: 3
---

# Le départ

## Ce PC peut-il partir ?

Scanner son numéro dans **Gestion → Contrôle départ**. La première ligne de la fiche répond : il peut partir, ou non, et
pourquoi.

## Le client signe dans GLPI

Avec RP ou Gestion, il n'y a rien de plus à faire : le départ s'enregistre **tout seul** quand le client signe le rapport
d'intervention ou le bon de livraison.

- Rapport d'intervention sans carte **Contrôle départ** : aucun PC à contrôler sur ce ticket, ou l'administrateur ne fait pas
  contrôler ce rapport. Un bon signé avec lui reste contrôlé.
- PC pas encore validé : la signature est fermée, et la fenêtre dit pourquoi. Elle s'ouvre toute seule dès la validation, sans
  perdre la saisie.
- Rapport et bon ensemble : un seul contrôle, avant d'enregistrer l'un ou l'autre. Décocher un bon laisse son PC sur place : les
  autres se signent.
- PC revenu du constructeur : refaire le contrôle avant de le rendre.
- Signature déjà donnée hors ligne, ou départ par transporteur : **toujours accepté**. Au niveau 4, le départ d'un PC pas validé est
  noté « non contrôlé » et les responsables sont prévenus.

Ne font **pas** partir le PC : le rapport d'atelier, la fiche de prise en charge, le rapport hotline, un rapport sans signature du
client.

## Enregistrer le départ à la main

**Enregistrer le départ** sur la fiche, puis choisir : remis au client ou livré par un technicien, ou remis à un
transporteur. La fiche est alors terminée.

## Le bon de livraison

**Rattacher un bon de livraison** relie un bon à la fiche, ou à tous les PC du lot. Un PC peut en avoir plusieurs. Scanner
ensuite le numéro du bon ouvre directement le PC ou le lot.

Avec Gestion, le bon se rattache tout seul quand le numéro de série du PC est écrit dessus. Un numéro de série **différent** entre
le bon et la fiche arrête le départ : vérifier l'étiquette, puis corriger. Le bon est juste malgré tout ? Un responsable choisit
**Forcer** sur la fiche. Un bon sans numéro lisible est « non vérifiable » et n'arrête rien.

## La feuille « Bon à partir »

Facultative, si l'administrateur l'a activée : une feuille A4 avec le numéro du PC et son code-barres, à imprimer depuis la
fiche d'un PC validé. **Le papier n'autorise rien** : seul l'état de la fiche compte.
