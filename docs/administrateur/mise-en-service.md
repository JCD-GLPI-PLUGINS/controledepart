---
title: Mise en service
parent: Guide administrateur
nav_order: 2
---

# Mise en service

**Le principe** : deux semaines au **niveau 3**, où rien n'est bloqué, puis le **niveau 4**.

## 1. Installer

Hors des heures d'atelier : la mise à jour coupe les signatures quelques minutes.

1. **Sauvegarder** la base et les dossiers `plugins/rp`, `plugins/gestion` et `files/_plugins`.
2. Copier les nouveaux dossiers : `rp` 3.4.0, `gestion` 1.9.0, `controledepart` 1.0.0.
3. **Configuration → Plugins** : **Mettre à jour** puis **Activer** « Rapport » (RP), puis « Gestion signature PDF » (Gestion).
4. **Installer** puis **Activer** « Contrôle départ ».
5. **RP Auto**, s'il est installé : GLPI l'a désactivé pendant la mise à jour de RP. L'**activer** de nouveau.
6. Dans le navigateur, sur chaque poste et chaque tablette : **Ctrl + F5**.

**Contrôle, avant de continuer** :

| Vérifier | Où |
|---|---|
| Les plugins sont tous **Activés**, RP Auto compris | Configuration → Plugins |
| La tâche **RpautoMail** de RP Auto est là, et programmée | Configuration → Actions automatiques |
| Un rapport d'intervention et un bon se signent comme avant | Un ticket d'essai |

**RpautoMail manque ?** D'anciennes mises à jour de Gestion pouvaient l'effacer. Sur le serveur, dans le dossier de GLPI, puis
**Activer** RP Auto :

```sh
sudo -u www-data php bin/console plugin:install rpauto --force --username=glpi
```

Les niveaux sont à 1 : rien n'a changé pour les techniciens, et le menu **Contrôle départ** n'apparaît pas encore.

## 2. Régler

**Configuration → Générale**, onglet **Contrôle départ**.

| Réglage | Conseil |
|---|---|
| **Responsables** | Groupes ou utilisateurs : au moins deux personnes, pour les absences |
| [Droits](droits.md) | Techniciens : Lecture, Saisir. Responsables : Lecture, Saisir, Corriger, Suivi |
| **Listes** | 7 points au plus. Relire avec un technicien |
| **Rapports contrôlés** | La hotline fait aussi des rapports d'intervention : décocher **Rapport d'intervention**. Dans RP, ne pas donner **Rapport d'intervention → Créer** aux comptes de l'atelier : ils ne seraient plus arrêtés |
| **Tickets d'atelier** | Le groupe attribué ou les catégories de l'atelier, pour reconnaître un SAV avant son rapport |
| [Liaisons](liaisons.md) | Socle et le poste de scan peuvent se relier plus tard |

## 3. Deux semaines au niveau 3

1. Onglet **Niveaux** : **3** pour les PC neufs et pour les SAV.
2. **Période de transition** : la mettre jusqu'à deux semaines après le passage prévu au niveau 4. Un PC préparé avant la mise en
   service n'a pas de fiche. Celui d'un ticket d'atelier, ou scanné au poste de scan, pourra encore partir, avec un avertissement.
3. **Essayer un mail**, à deux :
   - une personne qui n'est pas responsable fait un contrôle d'essai, sans bon de commande, puis **Demander la validation** ;
   - un responsable reçoit le mail, ouvre la fiche, puis **Fermer sans départ**.
4. **Prévenir l'équipe**, avec la page [En 5 minutes](../utilisateur/en-5-minutes.md). Dire si Socle est déjà relié. Chacun se
   déconnecte puis se reconnecte une fois : sinon, le menu n'apparaît pas.

Chaque semaine, regarder **Suivi** (en haut des pages de Contrôle départ), sur 7 jours :

| Chiffre | Ce qu'il dit |
|---|---|
| **Auraient été bloqués** | Des PC partent sans validation. Ouvrir la liste pour voir lesquels et pourquoi. Ceux partis avec un rapport d'intervention non contrôlé y sont, mais le niveau 4 ne les arrêtera pas |
| **Délai moyen de validation** | Trop long : ajouter un responsable ou un remplaçant |
| **Défauts fréquents** | Un point toujours en défaut : corriger la préparation, ou reformuler le point |

**Ce que le suivi ne voit pas** : un PC neuf **jamais saisi**. Son bon se signe sans avertissement, à tous les niveaux, car rien ne dit
qu'il existe. Avant le niveau 4, comparer les bons signés de la semaine avec la liste des contrôles.

## 4. Passer au niveau 4

Quand « Auraient été bloqués » est proche de zéro sur la dernière semaine :

1. Onglet **Niveaux** : **4**. Possible d'abord pour les neufs seulement, ou pour les SAV seulement.
2. Un client qui ne doit jamais attendre : une **exception** à son nom, au niveau 2 ou 3.
3. Les PC dont le contrôle a commencé au niveau 3 y restent : ils ne sont pas bloqués.
4. Rappeler aux responsables le bouton **Forcer le départ**.

## Revenir en arrière

Du plus simple au plus fort. Commencer par le premier.

| Geste | Effet | Ce qui est gardé |
|---|---|---|
| **Niveau 3** | Plus rien n'est bloqué, **tout de suite**, même pour les PC en attente | Tout |
| **Niveau 1** | Le plugin ne demande plus rien | Tout |
| **Désactiver** le plugin, ou plugin en panne | RP et Gestion marchent comme sans lui. Socle et le poste de scan gardent leurs envois et attendent | Tout |
| **Retour complet** : anciens dossiers et base sauvegardée | GLPI comme avant l'installation | **Perdu** : tout ce qui a été fait dans GLPI depuis la sauvegarde |

**Plugin en panne** : changer le niveau ne suffit pas, le **désactiver**.

**Désactiver** : fermer et rouvrir les fenêtres de signature déjà ouvertes. À la réactivation, un PC signé pendant l'arrêt est encore
« À vérifier » : le valider, puis **Enregistrer le départ**.

**Retour complet**, dans cet ordre :

1. Configuration → Plugins : **Désinstaller** Contrôle départ. Sans cela, ses fiches resteraient dans la base.
2. Retirer le dossier `controledepart`, remettre les anciens `rp`, `gestion` et `files/_plugins`.
3. Recharger la base sauvegardée.
4. **Activer** les plugins qui ne le sont plus, RP Auto compris.

**Ne pas choisir « Désinstaller »** pour un simple arrêt : les fiches et l'historique seraient effacés.
