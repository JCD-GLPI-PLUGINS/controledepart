---
title: Droits
parent: Guide administrateur
nav_order: 3
---

# Droits

**Administration → Profils → Contrôle départ**

![Les droits d'un profil](../images/droits.png)

| Ligne | Case | Ce qu'elle permet |
|---|---|---|
| Contrôles | Lecture | Voir les fiches et les lots de ses clients |
| Contrôles | Saisir | Faire un contrôle, terminer un lot, enregistrer un départ autorisé |
| Contrôles | Corriger | Changer le client, le bon de commande, le modèle ou le numéro, rattacher un bon |
| Suivi | Lecture | Voir les chiffres |
| Configuration | Mettre à jour | Régler le plugin |

**Valider, refuser et forcer ne sont pas des droits de profil.** Ils viennent des **responsables**, choisis dans les
réglages : des groupes, des utilisateurs, et des remplaçants jusqu'à une date. Le droit est vérifié à chaque clic, sur le serveur.

Chacun ne voit que les PC des entités auxquelles son compte a accès.

## Réglages courants

| Profil | Contrôles | Suivi |
|---|---|---|
| Technicien | Lecture, Saisir | |
| Responsable | Lecture, Saisir, Corriger | Lecture |
| Accueil qui remet des PC | Lecture, Saisir | |
| Accueil qui consulte seulement | Lecture | |
