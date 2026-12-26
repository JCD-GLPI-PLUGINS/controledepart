---
title: Dépannage
parent: Guide administrateur
nav_order: 6
---

# Dépannage

| Ce qui se passe | À vérifier |
|---|---|
| Le menu **Contrôle départ** n'apparaît pas | Le droit **Contrôles : Lecture** du profil, puis se reconnecter |
| Personne ne peut valider, ou « Aucun responsable actif » | **Réglages → Responsables** : la ligne « Responsables aujourd'hui ». Un compte désactivé ou un groupe vidé n'y est plus |
| Le groupe des responsables ne se supprime pas | Sans lui, plus personne ne pourrait valider : choisir un autre groupe, ou un utilisateur, dans **Réglages → Responsables**, puis recommencer |
| Les niveaux 3 et 4 sont refusés | Aucun responsable n'est choisi |
| Aucun mail | Les notifications de GLPI sont actives, le compte a une adresse, le modèle est actif dans **Configuration → Notifications** |
| Pas de rappel | La tâche automatique `relance`, et l'heure : le rappel attend les heures d'ouverture du calendrier de l'entité |
| Un ticket ne se résout pas | L'onglet **Contrôle départ** du ticket donne le PC en cause |
| Un ticket « En attente » ne se résout plus tout seul | Un de ses PC n'est pas validé : le délai automatique de GLPI est arrêté pour ce ticket, et c'est écrit dans son historique |
| Un client a été supprimé de GLPI | Ses PC passent au client choisi en remplacement. Sans remplacement, ils sont « à compléter », avec l'ancien nom sur la fiche |
| Un PC est chez le mauvais client | **Corriger le client ou le modèle**, sur la fiche |
| La carte n'apparaît pas dans RP ou Gestion | Leur version (**Réglages → Liaisons**), les cases de **Matériel → Rapports contrôlés**, puis Ctrl+F5 dans le navigateur |
| La hotline est arrêtée sur ses rapports d'intervention | Décocher **Rapport d'intervention** dans **Matériel → Rapports contrôlés** |
| L'onglet **Contrôle départ** manque sur un ticket | Le droit **Contrôles : Lecture** du profil, et le niveau SAV de ce client : au niveau 1, pas d'onglet. Sinon, **Matériel → Tickets d'atelier** est rempli, et ce ticket n'est ni attribué à ces groupes, ni dans ces catégories |
| La signature reste fermée après la validation | Attendre 10 secondes, ou recharger. Un autre PC du même envoi attend peut-être : la carte le nomme |
| « Contrôle départ est occupé » | Un autre enregistrement dure trop longtemps. Le départ est repris par la tâche automatique `relance`. Fréquent : regarder si elle tourne en mode CLI |
| Un bon est « non vérifiable » | Aucun numéro de série lisible dans son PDF (image, polices spéciales), ou PDF pas encore sur le serveur. Il ne bloque pas pour cette raison |
| La tâche de livraison ne se crée pas | Au niveau 4, un PC du ticket n'est pas validé : elle se crée à la dernière validation. Un PC noté chez le constructeur attend un nouveau contrôle, à tous les niveaux |
| « Client à compléter » | L'outil relié a envoyé un client inconnu de GLPI : un responsable le choisit, par **Compléter le client** sur la page du lot, ou **Corriger le client ou le modèle** sur la fiche |
| Un PC attend, mais aucun responsable n'a reçu de demande | Son lot n'est pas complet, ou son bon de commande est arrivé sans quantité : sur la page du lot, **Lot terminé** ou **Vérifier les PC déjà prêts** |

## Un outil relié n'envoie plus rien

L'outil garde ses envois et réessaie : rien n'est perdu. **Réglages → Liaisons** montre la dernière visite de chaque clé, et
`files/_log/controledepart.log` donne chaque refus, sauf `trop_appels` : l'heure, le nom de la clé, l'appel et la raison. Ni clé ni contenu n'y sont écrits.

| Ce que dit l'outil | Quoi faire |
|---|---|
| `cle_absente` | Coller la clé dans l'outil. Si elle y est, le serveur web retire l'en-tête `Authorization` : l'outil essaie alors l'en-tête de secours |
| `cle_invalide`, `liaison_desactivee` | Créer une autre clé et la coller dans l'outil |
| `droit_manquant` | La clé est d'un autre type : une clé **Socle** ne sert pas au kiosque, et inversement |
| `champ_invalide`, `numero_invalide`, `date_future` | Le message nomme le champ. `date_future` : régler l'heure du poste |
| `evenement_deja_utilise` | L'outil a repris un identifiant pour un autre contenu : c'est un défaut de l'outil |
| `trop_appels` | Plus de 120 appels en une minute avec la même clé, ou plus de 30 essais avec une mauvaise clé depuis la même adresse : vérifier d'abord la clé. L'outil attend tout seul |
| `indisponible` | Un autre enregistrement était en cours. L'outil réessaie tout seul |
| `erreur_interne` | Une panne : le détail est dans `files/_log/php-errors.log` |
| Une page web, ou 404 | Le plugin est désactivé, sa mise à jour n'est pas faite, ou GLPI est en maintenance |

## Si le plugin tombe en panne

| Ce que fait la personne | Ce qui se passe |
|---|---|
| Elle signe un bon ou un rapport, connectée | La signature est **refusée** : « Contrôle départ ne répond pas, prévenir un administrateur ». Rien n'est enregistré, la saisie reste à l'écran |
| Elle a signé hors ligne, et l'envoi se fait plus tard | La signature est **toujours acceptée**. Le départ est noté **non contrôlé** et les responsables sont prévenus |
| Elle rouvre, déplace ou fusionne un ticket | Le ticket s'enregistre. Ses PC sont mis à jour quelques minutes plus tard, par la tâche automatique |

Pour travailler en attendant : **désactiver le plugin**. Changer le niveau ne suffit pas quand il est en panne. Le détail de la panne
est dans `files/_log/php-errors.log`.
