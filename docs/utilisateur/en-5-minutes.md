---
title: En 5 minutes
parent: Guide utilisateur
nav_order: 0
---

# En 5 minutes

**La règle** : un PC, neuf ou réparé, part seulement après avoir été contrôlé, puis validé.

Tout est dans **Gestion → Contrôle départ**. Scanner un numéro de série ouvre sa fiche.

## Je suis technicien

| Situation | Ce qu'il faut faire |
|---|---|
| **PC neuf** | **Nouveau contrôle**, scanner, choisir le client et le bon de commande, répondre à la liste, **Demander la validation**. Avec un bon de commande, le mail part au dernier PC : indiquer la quantité, ou appuyer sur **Lot terminé** |
| **PC neuf préparé avec Socle** | Socle relié à GLPI : le contrôle se fait dans Socle, rien à refaire ici. Pas encore relié : **Nouveau contrôle**, comme un PC neuf |
| **SAV, avec le plugin RP** | Faire le **rapport d'atelier** comme d'habitude : la liste est dedans. Pas de liste ? **Nouveau contrôle**, comme sans RP |
| **SAV, sans RP** | Dans le ticket, onglet **Contrôle départ**, **Nouveau contrôle**. Pas d'onglet : **Gestion → Contrôle départ → Nouveau contrôle**, avec le numéro du ticket |
| **Un point ne va pas** | Répondre **Défaut**, corriger le PC, puis **Refaire le contrôle** |
| **PC refusé** | Le mail dit pourquoi. Corriger, puis **Refaire le contrôle** |

Un technicien ne valide jamais, même son propre PC.

## Je suis responsable

1. Un mail prévient. Son bouton ouvre le PC ou le lot.
2. **Regarder le vrai PC**, puis **Valider** ou **Refuser** avec un motif.
3. Un lot : regarder les PC choisis par le serveur, les cocher, puis valider tout le lot.

Le client attend et rien n'est validé ? Valider depuis un téléphone. En dernier recours, **Forcer le départ**, avec un motif : les autres
responsables sont prévenus.

## Je remets un PC au client

| Ce que montre l'écran | Ce que ça veut dire |
|---|---|
| **Validé** | Le PC peut partir. Faire signer comme d'habitude, le départ s'enregistre tout seul |
| **À vérifier** | Appeler un responsable. La signature s'ouvre toute seule dès qu'il valide |
| **En préparation** ou **Refusé** | Le PC retourne à l'atelier |
| **Aucun contrôle connu** | Le PC n'a jamais été contrôlé : l'atelier fait le contrôle |

Pas de signature dans GLPI ? **Enregistrer le départ**, sur la fiche.

## À retenir

- Le **papier n'autorise rien** : seul l'état dans GLPI compte.
- Au **niveau 3**, un message avertit mais le PC peut partir. Au **niveau 4**, il est bloqué.
- Une signature déjà donnée par le client n'est **jamais** perdue.

La suite : [Contrôler un PC](technicien.md), [Vérifier et valider](responsable.md), [Le départ](depart.md),
[Questions fréquentes](questions.md).
