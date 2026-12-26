---
title: Liaisons
parent: Guide administrateur
nav_order: 5
---

# Liaisons

![Les outils reliés](../images/reglages_liaisons.png)

Aucune liaison n'est obligatoire. Pour chaque outil, la page donne son état, ce qu'il apporte, quoi faire, et **ce qui n'est pas
bloqué en attendant**.

| Outil | Ce qu'il apporte |
|---|---|
| **RP** | Le contrôle se fait dans le rapport d'atelier ; le rapport d'intervention attend la validation. Se choisit dans [Rapports contrôlés](reglages.md#rapports-contrôlés) |
| **Gestion** | La signature d'un bon de livraison attend la validation et enregistre le départ |
| **Socle** | Les contrôles des PC neufs arrivent tout seuls |
| **Kiosque** | Au niveau 4, un colis scanné au départ est arrêté si un PC n'est pas validé |

RP et Gestion se relient tout seuls dès que leur version est assez récente : **RP 3.4.0** et **Gestion 1.9.0**. Rien à régler.

## Ce qui est contrôlé avec RP et Gestion

Avec les deux cases de [Rapports contrôlés](reglages.md#rapports-contrôlés), cochées au départ :

| Geste | Niveau 3 | Niveau 4 |
|---|---|---|
| Rapport d'intervention signé, bon signé, tablette | Averti et compté | Refusé tant que le PC n'est pas validé |
| Demande de signature à distance | Avertie et comptée | Refusée. Plusieurs bons : ceux qui sont prêts partent |
| « Signé = Oui » depuis la liste des bons | Averti et compté | Ce bon reste non signé, les autres passent |
| Signature hors ligne reçue plus tard, transporteur | Compté, sans mail | Noté, les responsables sont prévenus. **Jamais refusé** |
| Bon ajouté déjà signé | Rien | Noté, les responsables sont prévenus. **Jamais refusé** |
| Rapport d'atelier, prise en charge, hotline, rapport sans signature | Rien | Rien |

Quand RP est actif, **Il part en livraison** crée la tâche de livraison. Au niveau 4, elle attend que tous les PC du ticket soient
validés. Au niveau 3, elle se crée tout de suite.

## Relier Socle

1. Dans Socle, activer le module « Contrôle avant livraison ».
2. Dans GLPI, créer une clé **Socle**. Elle n'est montrée qu'**une seule fois** : la copier tout de suite.
3. Dans Socle, coller la clé et l'adresse affichée.
4. Tester la liaison dans Socle.
5. Dans Socle, choisir « Valider dans GLPI ».

**Techniciens de Socle** : relier chaque identifiant à un compte GLPI. Quand l'identifiant est le même, le plugin le propose ;
l'administrateur confirme. Un responsable relié et confirmé valide d'office ses propres PC, s'il s'est vraiment identifié dans Socle.

**Client inconnu de GLPI** : le PC arrive « à compléter », rangé dans l'« Entité des PC sans client » des réglages. **Compléter le
client** sur la page du lot, ou **Corriger le client ou le modèle** sur la fiche, montre le code et le nom envoyés par Socle et
propose les clients qui y ressemblent. Rien n'est choisi tout seul.

## Relier un poste de scan

1. Dans GLPI, créer une clé **Kiosque**, une par poste, et la coller dans l'outil avec l'adresse affichée.
2. Tester la liaison dans l'outil.

Au départ, le poste demande si le PC peut partir, puis enregistre la sortie. Un départ est **toujours** enregistré, même forcé.
Au niveau 4, si le PC n'était pas validé, les responsables sont prévenus. Au niveau 3, le départ est seulement compté (« auraient été
bloqués »).

## Les clés

Une clé par poste. Une clé perdue ne se retrouve pas : la **révoquer**, puis en créer une autre. Seule son empreinte est gardée
dans GLPI. Chaque clé ne donne que les droits de son type, et sa dernière utilisation est affichée.

Pour écrire un outil : [Contrat d'échange](../developpeur/api.md).
