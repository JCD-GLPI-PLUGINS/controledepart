---
title: Dépannage
parent: Guide administrateur
nav_order: 5
---

# Dépannage

| Ce qui se passe | À vérifier |
|---|---|
| Le menu **Contrôle départ** n'apparaît pas | Le droit **Contrôles : Lecture** du profil, puis se reconnecter |
| Personne ne peut valider, ou « Aucun responsable actif » | **Réglages → Responsables** : la ligne « Responsables aujourd'hui ». Un compte désactivé ou un groupe vidé n'y est plus |
| Le groupe des responsables ne se supprime pas | C'est le dernier : en choisir un autre dans **Réglages → Responsables**, puis recommencer |
| Les niveaux 3 et 4 sont refusés | Aucun responsable n'est choisi |
| Aucun mail | Les notifications de GLPI sont actives, le compte a une adresse, le modèle est actif dans **Configuration → Notifications** |
| Pas de rappel | La tâche automatique `relance`, et l'heure : le rappel attend les heures d'ouverture du calendrier de l'entité |
| Un ticket ne se résout pas | L'onglet **Contrôle départ** du ticket donne le PC en cause |
| Un ticket « En attente » ne se résout plus tout seul | Un de ses PC n'est pas validé : le délai automatique de GLPI est arrêté pour ce ticket, et c'est écrit dans son historique |
| Un client a été supprimé de GLPI | Ses PC passent au client choisi en remplacement. Sans remplacement, ils sont « à compléter », avec l'ancien nom sur la fiche |
| Un PC est chez le mauvais client | **Corriger le client ou le modèle**, sur la fiche |
| La carte n'apparaît pas dans RP ou Gestion | Leur version (**Réglages → Liaisons**), puis Ctrl+F5 dans le navigateur |
| La signature reste fermée après la validation | Attendre 10 secondes, ou recharger. Un autre PC du même envoi attend peut-être : la carte le nomme |
| « Contrôle départ est occupé » | Un autre enregistrement dure trop longtemps. Le départ est repris par la tâche automatique `relance`. Fréquent : regarder si elle tourne en mode CLI |
| Un bon est « non vérifiable » | Aucun numéro de série lisible dans son PDF (image, polices spéciales). Il ne bloque pas pour cette raison |
| La tâche de livraison ne se crée pas | Un PC du ticket n'est pas validé. Elle se crée à la dernière validation |
| « Client à compléter » | L'outil relié a envoyé un client inconnu de GLPI : un responsable le choisit sur la page du lot ou de la fiche |

## Si le plugin tombe en panne

| Ce que fait la personne | Ce qui se passe |
|---|---|
| Elle signe un bon ou un rapport, connectée | La signature est **refusée** : « Contrôle départ ne répond pas, prévenir un administrateur ». Rien n'est enregistré, la saisie reste à l'écran |
| Elle a signé hors ligne, et l'envoi se fait plus tard | La signature est **toujours acceptée**. Le départ est noté **non contrôlé** et les responsables sont prévenus |
| Elle rouvre, déplace ou fusionne un ticket | Le ticket s'enregistre. Ses PC sont mis à jour quelques minutes plus tard, par la tâche automatique |

Pour travailler en attendant : désactiver le plugin, ou passer les niveaux à 3. Le détail de la panne est dans
`files/_log/php-errors.log`.
