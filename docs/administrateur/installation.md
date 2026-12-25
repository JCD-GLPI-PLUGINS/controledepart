---
title: Installation et mise à jour
parent: Guide administrateur
nav_order: 1
---

# Installation et mise à jour

## Prérequis

- GLPI 11.0. Aucun autre plugin n'est nécessaire.
- Des notifications par mail qui partent déjà de GLPI.
- La tâche automatique externe de GLPI (cron), pour le rappel des PC en attente.

## Installer

1. Copier le dossier dans `plugins/`, sous le nom exact `controledepart`.
2. **Configuration → Plugins** : **Installer**, puis **Activer**.
3. Ouvrir les réglages avec la clé à molette.

À l'installation, les niveaux sont à **1** : rien ne change tant que rien n'est réglé.

## Mettre à jour

1. Sauvegarder la base et le dossier du plugin.
2. Remplacer le dossier.
3. **Configuration → Plugins** : **Mettre à jour**, puis **Activer**.
4. Recharger la page du navigateur avec Ctrl + F5.

Les réglages, les listes, les modèles de mails modifiés et les fiches sont gardés.

## Revenir en arrière

Remettre le dossier et la base sauvegardés. Pour arrêter le contrôle sans rien perdre : **désactiver** le plugin, ou
revenir au niveau 1.

**Désinstaller** efface les fiches, l'historique et les réglages. À ne faire que pour s'en séparer.
