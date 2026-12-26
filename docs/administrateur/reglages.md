---
title: Réglages
parent: Guide administrateur
nav_order: 4
---

# Réglages

**Configuration → Générale**, onglet **Contrôle départ** (ou la clé à molette, dans **Configuration → Plugins**).

Une rubrique par onglet, en haut : **Niveaux, Responsables, Listes, Motifs, Matériel, Mails, Feuille, Liaisons**.

**Sauvegarder** enregistre d'un coup Niveaux, Responsables, Matériel, Mails et Feuille. Les listes, les motifs et les liaisons ont
chacun leur bouton : la page demande avant de perdre un autre onglet pas encore sauvegardé. Si un réglage est refusé, elle ouvre
son onglet, garde la saisie et enregistre le reste.

## Niveaux

![Les niveaux](../images/reglages_niveaux.png)

- Un niveau pour les **PC neufs**, un pour les **SAV**.
- **Exceptions par client** : elles valent aussi pour ses sous-entités.
- **Baisser** un niveau libère tout de suite les PC en attente. Le **monter** ne concerne que les nouveaux PC.

**Commencer au niveau 3** : tout fonctionne, rien n'est bloqué. Le suivi compte les PC qui « auraient été bloqués », y compris ceux
partis avec un rapport d'intervention non contrôlé. Quand ce nombre est bas et que les PC préparés avant sont partis, passer au niveau 4. Voir [Mise en service](mise-en-service.md).

**Période de transition** : avertir au lieu de bloquer un PC jamais contrôlé, jusqu'à une date : code inconnu au poste de scan, ou
ticket d'atelier sans aucun contrôle. Un PC qui a une fiche suit son niveau.

## Responsables

![Les responsables](../images/reglages_responsables.png)

Des **groupes** de GLPI, des **utilisateurs**, ou les deux. **Remplaçants** : une personne, jusqu'à une date incluse. La page montre
qui est responsable aujourd'hui.

## Matériel

![Le matériel et les rapports contrôlés](../images/reglages_materiel.png)

- **Types concernés** : un type retiré ne demande pas de validation. Le contrôle est gardé. Les PC en attente suivent aussitôt.
- **Libellé du client** : le nom de l'entité, son commentaire, ou les deux.
- **Faux numéros de série** : ceux à refuser en plus de la liste d'origine, un par ligne.
- **Rapports contrôlés** : voir plus bas.
- **Tickets d'atelier** (facultatif) : les groupes à qui un ticket d'atelier est **attribué**, ou ses catégories. Remplir ce réglage
  permet de reconnaître un SAV **avant même son rapport d'atelier**. Vide, un PC n'est un SAV que s'il a déjà une fiche de SAV en
  cours. Un ticket d'atelier sans PC contrôlé demande de faire le contrôle, ou de répondre **Aucun matériel concerné**. Les autres
  tickets n'ont plus l'onglet **Contrôle départ**, sauf si un PC y est suivi, ou si **Aucun matériel concerné** y a été répondu.
- **Lots de PC neufs** : les PC à regarder, un minimum, ou un pourcentage s'il donne plus, ou tous.

### Rapports contrôlés

Avec le plugin RP. Deux cases, cochées au départ ; il en faut au moins une.

| Case | Ce qui est contrôlé |
|---|---|
| **Rapport d'atelier** | La liste à remplir dans ce rapport, et la signature qui suit : **Le client repart avec** |
| **Rapport d'intervention** | Tous les rapports d'intervention signés par un client, même faits par la hotline. Le « Rapport d'intervention hotline » de RP n'est jamais contrôlé |

**La hotline fait des rapports d'intervention, sans toucher aux PC ?** Décocher **Rapport d'intervention**. Elle ne voit plus de carte
et n'attend plus rien. L'atelier reste contrôlé :

- par **Le client repart avec** et **Il part en livraison**, dans le rapport d'atelier ;
- pour un compte qui a le droit **Rapport d'atelier** de RP sans avoir **Rapport d'intervention** : quelle que soit la façon d'ouvrir
  le rapport (scanner, bouton flottant, téléphone).

Un compte qui a les **deux droits** n'est arrêté que par **Le client repart avec**.

Au niveau 4, quelle que soit la case :

- un **bon de livraison** attend la validation de son PC, même signé avec un rapport d'intervention ;
- un PC suivi, signé sans être validé : son départ est noté « non contrôlé » et les responsables sont prévenus.

Au niveau 3, rien n'attend : le départ est seulement compté dans le suivi, sans mail.

## Mails

![Le modèle de chaque mail](../images/reglages_mails.png)

Cinq mails : demande de validation, refus, rappel, départ forcé, départ non contrôlé.

- **Un menu par mail** choisit son modèle, parmi tous ceux de GLPI. Celui utilisé aujourd'hui est déjà choisi.
- **Créer un modèle** ouvre l'écran de GLPI à part. Avec le type « Contrôle », GLPI y propose les balises du plugin ; elles marchent
  aussi avec un autre type. La liste est sous **Balises prises en charge**.
- Un modèle doit avoir un **texte** (onglet **Traductions de modèle**, dans GLPI). Sans texte, il est refusé : GLPI n'enverrait
  rien.
- Les modèles livrés sont neutres : le logo et le nom de la société s'ajoutent dans chaque modèle.
- Les destinataires et l'arrêt d'un mail se règlent dans **Configuration → Notifications**.
- **Rappel** aux responsables après 2 heures d'attente, pendant les heures du calendrier de l'entité. Un seul mail pour tout ce
  qui attend. Un responsable limité à certains clients ne reçoit que les leurs.

Une carte dit si chaque modèle livré est à jour. Un modèle modifié n'est jamais remplacé tout seul :
**Reprendre le nouveau modèle** le fait sur demande.

## Feuille

La feuille « Bon à partir », avec un nom et un logo au choix. Désactivée par défaut.

## Listes

![Une liste de points](../images/reglages_listes.png)

Libellé, obligatoire ou non, ordre, activé ou non. Une liste vaut pour tous les types d'appareil, sauf si une liste est créée
pour un type précis. Au-delà de 7 points, un avertissement le signale : une liste longue finit par être cochée sans regarder.

Changer une liste ne change pas les contrôles déjà faits.

## Motifs

Les choix proposés au responsable. **Précision obligatoire** demande une phrase en plus.
