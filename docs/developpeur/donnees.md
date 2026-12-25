---
title: Données
parent: Documentation développeur
nav_order: 1
---

# Données

Toutes les tables sont décrites dans `inc/schema.class.php`, avec le préfixe `glpi_plugin_controledepart_`.

| Table | Contenu |
|---|---|
| `passages` | Une fiche par PC et par passage. `code_actif` porte le numéro tant que la fiche est active, `NULL` ensuite. Sa clé unique garantit une seule fiche active par numéro |
| `controles`, `reponses` | Les contrôles terminés, et leurs réponses avec le libellé du moment |
| `evenements` | L'historique |
| `lots`, `tirages` | Les lots, et les PC à regarder tirés au hasard. Un tirage ne change plus |
| `listes`, `points`, `motifs` | Les réglages des listes et des motifs de refus |
| `exceptions`, `remplacants` | Niveaux par client, remplaçants des responsables |
| `sorties` | Les départs, autorisés ou non, annulés ou non |
| `bons` | Les bons de livraison rattachés. `auto` : rattaché par la lecture du PDF, et non à la main |
| `tickets` | « Aucun matériel concerné » |
| `numeros` | Compteur des numéros internes `G-000001` |
| `liaisons`, `correspondances` | Clés (empreinte SHA-256 seulement), techniciens de Socle |
| `envois`, `appels` | Envois déjà reçus, et nombre d'appels par minute |
| `reprises` | Changements de ticket et départs à refaire : la tâche automatique les reprend quand le moteur était occupé ou en panne. `donnees` : le départ à reprendre, en JSON |
| `averifiers` | Une **vue** : ce que montre la page « À vérifier » |

## Réglages

`glpi_configs`, contexte `plugin:controledepart`. Les valeurs d'origine sont dans `PluginControledepartConfig::DEFAULTS`.

## Changer le schéma

Ajouter la colonne dans `tables()`, monter la version du plugin, et écrire la mise à jour de façon rejouable. Une installation neuve
et une mise à jour doivent donner la même base.
