---
title: Réglages
parent: Guide administrateur
nav_order: 4
---

# Réglages

**Configuration → Plugins**, clé à molette. Une section par sujet, chacune avec son bouton **Sauvegarder**.

## Niveaux

![Les niveaux](../images/reglages_niveaux.png)

- Un niveau pour les **PC neufs**, un pour les **SAV**.
- **Exceptions par client** : elles valent aussi pour ses sous-entités.
- **Baisser** un niveau libère tout de suite les PC en attente. Le **monter** ne concerne que les nouveaux PC.

**Commencer au niveau 3** : tout fonctionne, rien n'est bloqué. Le suivi compte les PC qui « auraient été bloqués ». Quand ce
nombre est bas et que les PC préparés avant sont partis, passer au niveau 4. Voir [Mise en service](mise-en-service.md).

**Période de transition** : avertir au lieu de bloquer un PC jamais contrôlé, jusqu'à une date : code inconnu au poste de scan, ou
ticket d'atelier sans aucun contrôle. Un PC qui a une fiche suit son niveau.

## Responsables

Un ou plusieurs groupes de GLPI. **Remplaçants** : une personne, jusqu'à une date incluse. La page montre qui est responsable
aujourd'hui.

## Listes

![Une liste de points](../images/reglages_listes.png)

Libellé, obligatoire ou non, ordre, activé ou non. Une liste vaut pour tous les types d'appareil, sauf si une liste est créée
pour un type précis. Au-delà de 7 points, un avertissement le signale : une liste longue finit par être cochée sans regarder.

Changer une liste ne change pas les contrôles déjà faits.

## Motifs de refus

Les choix proposés au responsable. **Précision obligatoire** demande une phrase en plus.

## Lots et rappel

- PC à regarder dans un lot de neufs : un minimum, ou un pourcentage s'il donne plus, ou tous.
- Rappel aux responsables après 2 heures d'attente, pendant les heures du calendrier de l'entité. Un seul mail pour tout ce qui
  attend. Un responsable limité à certains clients ne reçoit que les leurs.

## Matériel et tickets

- **Matériel concerné** : un type décoché ne demande pas de validation. Le contrôle est gardé. Les PC en attente suivent aussitôt.
- **Libellé du client** : le nom de l'entité, son commentaire, ou les deux.
- **Faux numéros de série** : ceux à refuser en plus de la liste d'origine, un par ligne.
- **Tickets d'atelier** (facultatif) : les groupes ou les catégories de tickets de l'atelier. Remplir ce réglage permet de
  reconnaître un SAV **avant même son rapport d'atelier**. Vide, un PC n'est un SAV que s'il a déjà une fiche de SAV en cours. Un
  ticket d'atelier sans PC contrôlé demande de faire le contrôle, ou de répondre **Aucun matériel concerné**.

## Feuille

La feuille « Bon à partir », avec un nom et un logo au choix. Désactivée par défaut.

## Mails

Cinq mails : demande de validation, refus, rappel, départ forcé, départ non contrôlé. Les textes, les destinataires et l'arrêt
d'un mail se règlent dans **Configuration → Notifications**. Les modèles sont neutres : le logo et le nom de la société s'ajoutent
dans chaque modèle.

La carte dit si chaque modèle est à jour. Un modèle modifié n'est jamais remplacé tout seul : **Reprendre le nouveau modèle** le
fait sur demande.
