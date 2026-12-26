---
title: Vérifier et valider
parent: Guide utilisateur
nav_order: 2
---

# Vérifier et valider

Un mail prévient qu'un PC ou un lot attend. Son bouton **ouvre** la fiche, il ne valide rien.

La page **À vérifier** montre tout ce qui attend, le plus ancien en premier. **Scanner** un numéro de série, un bon de
commande ou un bon de livraison ouvre directement la fiche ou le lot.

## Un PC

![Une fiche à vérifier](../images/fiche.png)

Regarder le PC, puis **Valider** ou **Refuser**. Un refus demande un motif ; le technicien le reçoit par mail.
S'il n'a pas de compte GLPI relié, la page le dit : le prévenir directement.

Un responsable qui a préparé le PC lui-même coche une petite liste : le PC est validé aussitôt et marqué
**auto-validé**. S'il y a un autre responsable, **Faire vérifier par un collègue** reste possible.

## Un lot de PC neufs

![Un lot à vérifier](../images/lot.png)

- Le serveur choisit les PC à regarder, **au hasard** : 2 au moins, ou 10 % du lot. Les PC ouverts ou déjà refusés
  s'ajoutent toujours. Personne ne peut relancer le tirage.
- Cocher chaque PC regardé. **Valider** s'active quand tout est coché, et valide **tout le lot**.
- **Un défaut** : le lot entier est refusé et sera recontrôlé.

**La demande part** quand le nombre de PC prévu est atteint, ou avec **Lot terminé**. **Vérifier les PC déjà prêts** permet
de ne pas attendre : les PC suivants seront à vérifier à part.

**Livraison en plusieurs fois** : **Sortir du lot**, sur la fiche du PC. Il se valide alors seul.

## Plusieurs PC dans un ticket

Chaque PC **ouvert** est regardé. Pour un PC non ouvert, la liste du technicien suffit : il est validé dans le même clic.
Un PC prêt se valide aussi seul, sur sa fiche, sans attendre les autres du ticket.

## Forcer un départ

![Forcer un départ](../images/forcer.png)

Le PC doit partir sans validation : **Forcer le départ**, avec un motif et une phrase. Les autres responsables sont
prévenus, et le départ est compté à part dans le suivi.

**Le PC n'a pas encore de fiche ?** **Nouveau contrôle**, scanner son numéro, puis **Forcer le départ** en bas de la liste. La fiche est
créée en même temps, sans réponses.

## Les autres actions

| Action | Quand |
|---|---|
| **Annuler la validation** | Un doute après coup. Le PC est de nouveau à vérifier |
| **Fermer sans départ** | Le PC reste sur place, est mis au rebut… |
| **Fermer : PC remplacé** | Parti chez le constructeur, qui a rendu un autre PC. Celui-ci a sa propre fiche |
| **Annuler le départ** | Client absent : le PC est revenu. Il reprend son état d'avant |
| **Corriger le client**, **le numéro** | Une erreur de saisie. Changer le numéro demande un nouveau contrôle. Sur la page d'un lot, **Corriger le client** vaut pour tous ses PC |

Tout est gardé dans l'onglet **Historique** : qui, quand, quoi, pourquoi.
