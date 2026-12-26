---
title: Accueil
nav_order: 1
permalink: /
---

# Contrôle départ

Contrôle départ vérifie qu'**aucun PC ne part sans avoir été contrôlé**, qu'il soit neuf ou réparé. Le technicien coche
une courte liste de points. Un responsable regarde, puis valide ou refuse. Sans validation, le PC ne part pas.

![La page « À vérifier »](images/averifier.png)

## Par où commencer ?

| Rôle | Page | Contenu |
|---|---|---|
| **Tout le monde** | [En 5 minutes](utilisateur/en-5-minutes.md) | L'essentiel, sur une page |
| **Technicien** | [Contrôler un PC](utilisateur/technicien.md) | Scanner, cocher, demander la validation |
| **Responsable** | [Vérifier et valider](utilisateur/responsable.md) | Valider, refuser, lots, départ forcé |
| **Accueil, livraison** | [Le départ](utilisateur/depart.md) | Savoir si un PC peut partir, enregistrer son départ |
| **Administrateur** | [Guide administrateur](administrateur/index.md) | Installer, régler, relier les autres outils |
| **Développeur** | [Documentation développeur](developpeur/index.md) | Architecture, données, tests |

## Le parcours d'un PC

```mermaid
flowchart LR
    A["Technicien<br/>coche la liste"] --> B["À vérifier"]
    B -->|"Responsable : valider"| C["Validé"]
    B -->|"Responsable : refuser"| D["Refusé"]
    D --> A
    C --> E["Parti"]
    B -.->|"Départ forcé, avec un motif"| E
```

## Quatre niveaux

Un niveau pour les PC neufs, un niveau pour les SAV, et des exceptions par client.

| Niveau | Technicien | Responsable | Départ |
|---|---|---|---|
| 1. Rapport seul | Son rapport, rien de plus | Rien | Libre |
| 2. Rapport et liste | Coche les points | Rien | Libre |
| 3. Validation | Coche les points | Valide ou refuse | Libre, avec un avertissement compté dans le suivi |
| 4. Validation et blocage | Coche les points | Valide ou refuse | Bloqué tant que ce n'est pas validé |

Le plugin marche **seul**. RP, Gestion, l'outil de déploiement Socle et un poste de scan s'y relient s'ils sont là.
