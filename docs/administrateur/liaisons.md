---
title: Liaisons
parent: Guide administrateur
nav_order: 4
---

# Liaisons

![Les outils reliés](../images/reglages_liaisons.png)

Aucune liaison n'est obligatoire. Pour chaque outil, la page donne son état, ce qu'il apporte, quoi faire, et **ce qui n'est pas
bloqué en attendant**.

| Outil | Ce qu'il apporte |
|---|---|
| **RP** | Le contrôle se fait dans le rapport d'atelier ; le rapport d'intervention attend la validation |
| **Gestion** | La signature d'un bon de livraison attend la validation et enregistre le départ |
| **Socle** | Les contrôles des PC neufs arrivent tout seuls |
| **Kiosque** | Un colis scanné au départ est arrêté si un PC n'est pas validé |

RP et Gestion se relient tout seuls dès que leur version est assez récente : **RP 3.3.12** et **Gestion 1.8.12**. Rien à régler.

## Ce qui est contrôlé avec RP et Gestion

| Geste | Niveau 3 | Niveau 4 |
|---|---|---|
| Rapport d'intervention signé, bon signé, tablette | Averti et compté | Refusé tant que le PC n'est pas validé |
| Demande de signature à distance | Avertie et comptée | Refusée. Plusieurs bons : ceux qui sont prêts partent |
| « Signé = Oui » depuis la liste des bons | Averti et compté | Ce bon reste non signé, les autres passent |
| Signature hors ligne reçue plus tard, transporteur, bon ajouté déjà signé | Noté, alerte | Noté, alerte. **Jamais refusé** |
| Rapport d'atelier, prise en charge, hotline, rapport sans signature | Rien | Rien |

Quand RP est actif, **Il part en livraison** attend que tous les PC du ticket soient validés pour créer la tâche.

## Relier Socle

1. Dans Socle, activer le module « Contrôle avant livraison ».
2. Dans GLPI, créer une clé **Socle**. Elle n'est montrée qu'**une seule fois** : la copier tout de suite.
3. Dans Socle, coller la clé et l'adresse affichée.
4. Tester la liaison dans Socle.
5. Dans Socle, choisir « Valider dans GLPI ».

**Techniciens de Socle** : relier chaque identifiant à un compte GLPI. Quand l'identifiant est le même, le plugin le propose ;
l'administrateur confirme.

## Les clés

Une clé par poste. Une clé perdue ne se retrouve pas : la **révoquer**, puis en créer une autre. Seule son empreinte est gardée
dans GLPI.
