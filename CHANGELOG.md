# Journal des modifications

## 1.0.0

Première version.

- Une fiche par PC et par passage, une seule active par numéro de série.
- Listes de points par type d'appareil, pour les PC neufs et les SAV.
- Validation ou refus par un responsable : des groupes, des utilisateurs, ou les deux. Un PC préparé par un responsable demande sa
  petite liste.
- Lots de PC neufs, avec des PC à regarder tirés au hasard par le serveur.
- Quatre niveaux, avec des exceptions par client et une période de transition.
- Départ forcé avec un motif, même pour un PC sans fiche ; départ annulé ; fiche fermée sans départ.
- Ticket : il ne se résout pas tant qu'un de ses PC n'est pas validé (niveau 4). Les PC suivent un ticket rouvert, transféré ou fusionné.
- Client ou groupe supprimé de GLPI : aucun PC orphelin, et toujours un responsable.
- Avec **RP** 3.4.0 : la liste se remplit dans le rapport d'atelier, le rapport d'intervention attend la validation, la tâche de
  livraison se crée quand tous les PC du ticket sont validés.
- **Rapports contrôlés**, au choix : rapport d'atelier, rapport d'intervention, ou les deux. La hotline peut donc signer ses rapports
  d'intervention sans carte ni attente. Un bon signé avec eux reste contrôlé.
- L'onglet du ticket peut n'apparaître que sur les tickets d'atelier : groupes attribués, ou catégories.
- Avec **Gestion** 1.9.0 : un bon ne se signe que si son PC est validé, sur place, sur tablette ou à distance. Le départ
  s'enregistre tout seul. Hors ligne et transporteur : jamais bloqués, toujours tracés.
- Outils reliés, avec une clé par outil : un serveur de déploiement envoie ses contrôles et ses réinstallations, un poste de scan
  demande si un colis peut partir et enregistre le départ. Client inconnu : proposé, jamais choisi tout seul.
- Mails : demande, refus, rappel groupé, départ forcé, départ non contrôlé.
- Suivi, historique complet, feuilles à imprimer (numéro interne, « Bon à partir »).
