---
title: Contrôler un PC
parent: Guide utilisateur
nav_order: 1
---

# Contrôler un PC

## 1. Le numéro et le client

**Gestion → Contrôle départ → Nouveau contrôle**, ou **Nouveau contrôle** dans l'onglet du ticket.

![Nouveau contrôle, première page](../images/nouveau.png)

1. **Scanner** le numéro de série. Avec une douchette, la page suivante s'ouvre toute seule dès que le client est choisi.
2. **PC neuf** ou **SAV**.
3. PC neuf : le **client**, et le **bon de commande** s'il y en a un. Le nombre de PC de la commande est facultatif : quand
   il est rempli, la demande part toute seule au dernier PC.
4. SAV : le numéro du **ticket**. Il est déjà rempli depuis l'onglet du ticket.

**Le PC n'a pas de numéro ?** Cocher **PC sans numéro**. Le plugin en donne un, à imprimer et à coller sur le PC.

« 0000000 » ou « To be filled by O.E.M. » ne sont pas de vrais numéros : relire l'étiquette.

## 2. La liste

![La liste de points](../images/liste.png)

Répondre à chaque point : **OK**, **Défaut** ou **Non applicable**. Rien n'est coché d'avance. Un défaut demande une phrase.

Pour un SAV, dire aussi si le **PC a été ouvert**.

Puis :

| Bouton | Effet |
|---|---|
| **Demander la validation** | Les responsables sont prévenus |
| **Enregistrer et passer au PC suivant** | Même client, même commande : il ne reste qu'à scanner le PC suivant |

Un point en **défaut** ? Le contrôle est gardé, mais aucune demande ne part. Corriger, puis **Refaire le contrôle** depuis la fiche.

## Dans le rapport d'atelier

Avec le plugin RP, pas besoin d'ouvrir ce plugin pour un SAV : la même liste s'affiche dans le **rapport d'atelier**, pour chaque
PC de la partie **Matériel**. **Génération du PDF** enregistre le contrôle et prévient les responsables. Le PDF imprime le
résultat.

- **PC sans numéro lisible** : aller d'abord dans l'onglet **Contrôle départ** du ticket, **Nouveau contrôle**, et cocher **PC sans
  numéro**. Le numéro donné revient ensuite dans le rapport. Pas d'onglet sur ce ticket ? Passer par **Gestion → Contrôle départ →
  Nouveau contrôle**.
- **Numéro corrigé** sur la fiche ou dans le rapport : l'autre suit.

La fenêtre du rapport d'intervention montre aussi la liste d'un PC pas encore contrôlé, avec **Demander la validation**.

L'administrateur choisit les rapports contrôlés : la carte peut donc manquer dans l'un des deux. Pas de liste dans le rapport
d'atelier ? Faire un **Nouveau contrôle**.

## Les autres sorties

- **Rendu en l'état** (devis refusé, non réparable) : liste courte, validée comme les autres.
- **Envoi chez le constructeur** : pas de liste ni de validation. **Enregistrer** note l'envoi sur la fiche. Au retour, **Refaire le
  contrôle** : le PC ne se rend pas au client avant.

## Le PC est refusé

Un mail donne le PC en défaut et le motif. Corriger, puis **Refaire le contrôle** : la demande repart toute seule.

Dans un lot de PC neufs, un seul PC refusé fait recontrôler **tout le lot**. Dans un ticket, seul ce PC est à refaire.

## Le ticket ne se résout pas

Un PC du ticket n'est pas encore validé : le message donne le lien vers sa fiche. Si le ticket ne concerne aucun PC,
l'onglet **Contrôle départ** propose **Aucun matériel concerné**. La réponse peut s'annuler.

Le ticket le dit en haut de la solution, avant d'écrire. Un texte refusé n'est pas perdu : il revient à l'ouverture suivante.

Deux tickets **fusionnés** : les PC passent sur le ticket gardé.
