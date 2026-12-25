---
title: Dépannage
parent: Guide administrateur
nav_order: 5
---

# Dépannage

| Ce qui se passe | À vérifier |
|---|---|
| Le menu **Contrôle départ** n'apparaît pas | Le droit **Contrôles : Lecture** du profil, puis se reconnecter |
| Personne ne peut valider | **Réglages → Responsables** : la ligne « Responsables aujourd'hui » |
| Les niveaux 3 et 4 sont refusés | Aucun responsable n'est choisi |
| Aucun mail | Les notifications de GLPI sont actives, le compte a une adresse, le modèle est actif dans **Configuration → Notifications** |
| Pas de rappel | La tâche automatique `relance`, et l'heure : le rappel attend les heures d'ouverture du calendrier de l'entité |
| Un ticket ne se résout pas | L'onglet **Contrôle départ** du ticket donne le PC en cause |
| Un PC est chez le mauvais client | **Corriger le client ou le modèle**, sur la fiche |
| « Client à compléter » | L'outil relié a envoyé un client inconnu de GLPI : un responsable le choisit sur la page du lot ou de la fiche |

Une panne du plugin n'arrête jamais le travail du client : le départ est accepté et marqué **non contrôlé**, et les responsables
sont prévenus. Le détail est dans `files/_log/php-errors.log`.
