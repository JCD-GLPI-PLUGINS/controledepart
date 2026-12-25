---
title: Contrat d'échange
parent: Documentation développeur
nav_order: 3
---

# Contrat d'échange, version 1

Pour les outils qui parlent au plugin : un serveur de déploiement (clé **Socle**) et un poste de scan au départ (clé **Kiosque**).
Les champs ne changent pas ici seuls : les autres outils doivent suivre.

| | |
|---|---|
| Adresse | `{adresse de GLPI}/plugins/controledepart/api/` |
| Format | JSON en UTF-8, dates ISO 8601 avec fuseau, HTTPS |
| Clé | `Authorization: Bearer <clé>`. En secours, si le serveur web retire cet en-tête : `X-Controledepart-Key: <clé>`. Jamais dans une adresse |
| Limites | 120 appels par minute et par clé, 256 Ko et 100 points par envoi. Sans clé reconnue, ou avec une mauvaise méthode : 30 par minute et par adresse |

| Appel | Clé | Effet |
|---|---|---|
| [`GET ping.php`](#ping) | les deux | Teste la liaison, donne les niveaux |
| [`POST controles.php`](#controles) | Socle | Envoie un contrôle terminé |
| [`POST evenements.php`](#evenements) | Socle | Signale le début d'un déploiement |
| [`GET etat.php?code=…&bl=…`](#etat) | les deux | « Ce PC peut-il partir ? » |
| [`POST sorties.php`](#sorties) | Kiosque | Enregistre un départ |
| [`GET liste.php?statut=a_verifier`](#liste) | Kiosque | PC et lots en attente |

## Règles communes

**Un envoi, un identifiant.** Chaque `POST` porte un `evenement_id` (UUID), créé une fois et repris à chaque nouvel essai.

| Reçu | Réponse |
|---|---|
| Même identifiant, mêmes valeurs | 200, la première réponse, rien n'est refait. L'ordre des champs et les espaces ne comptent pas |
| Même identifiant, autres valeurs, ou autre appel | 409 `evenement_deja_utilise` |
| Identifiant d'un envoi refusé (401, 403, 422, 429, 5xx) | Il peut resservir |

**Les dates du message décident**, jamais l'heure d'arrivée : `controle.termine_le` pour un contrôle, `date` pour un déploiement,
`emis_le` pour le client et la commande. Un contrôle, un dossier ou un déploiement plus ancien que le dernier connu est gardé dans
l'historique et répond 200 avec `applique: false`. À date égale, il est appliqué. Une avance de 10 minutes est acceptée. Un message
d'avant le dernier départ du PC reste avec cet ancien passage : il ne change rien au PC revenu depuis.

**Le code est envoyé brut.** Le plugin seul le nettoie et le reconnaît. Un faux numéro (« To be filled by O.E.M. »…) donne 422
`numero_invalide`.

**Numéros internes**, avec `numero_interne: true` : 6 à 40 lettres majuscules, chiffres et tirets. `S-<serveur>-<compteur>` pour
Socle, `G-<compteur>` pour le plugin.

**Un champ inconnu est ignoré**, des deux côtés. L'appelant vérifie seulement que `api` vaut 1.

## Ce que l'appelant doit faire

- Attendre la réponse 5 secondes au départ, 15 secondes pour Socle.
- Relire `ping` au moins toutes les heures et garder la dernière réponse connue. Un client sans numéro GLPI suit le niveau général.
- Au niveau 1, ne rien envoyer. Quand le niveau remonte, envoyer d'abord les `deploiement_demarre` manqués.
- Garder l'ordre des envois d'un même PC : un envoi bloqué retient les suivants de ce PC, pas ceux des autres. Un contrôle `nouveau`
  plus récent le remplace.
- Après un 401 `cle_absente`, essayer une fois l'en-tête `X-Controledepart-Key`, et garder celui qui marche.
- Afficher tel quel un état inconnu, sans s'arrêter.

## ping

```sh
curl -H "Authorization: Bearer $CLE" https://glpi.exemple.fr/plugins/controledepart/api/ping.php
```
```json
{
  "ok": true, "api": 1, "plugin": "1.0.0",
  "liaison": { "type": "socle", "nom": "Socle atelier" },
  "droits": ["controles", "evenements", "etat"],
  "niveaux": { "neuf": 4, "sav": 4 },
  "exceptions": [ { "glpi_entite_id": 12, "neuf": 2, "sav": 4 } ]
}
```

`exceptions` donne **toutes** les entités dont le niveau diffère du niveau général, sous-entités comprises, une ligne chacune :
comparer `glpi_entite_id` à l'identique.

## controles

```json
{
  "api": 1,
  "evenement_id": "7b0f6c2e-6f0e-4c39-9a53-0d2f6f1c8a11",
  "emis_le": "2026-12-22T17:20:02+01:00",
  "source": "socle",
  "source_version": "1.0.0",
  "equipement": { "numero_serie": "5CG0000EX1", "numero_interne": false, "marque": "HP", "modele": "Modele exemple", "type": "portable" },
  "client": { "glpi_entite_id": 12, "code": "000000", "nom": "Client exemple" },
  "commande": { "reference": "BC000000", "quantite_prevue": 10, "lot_termine": false },
  "type_sortie": "normal",
  "technicien": { "identifiant": "tech.a", "nom": "Technicien A", "authentifie": true },
  "controle": {
    "id": "987",
    "nature": "nouveau",
    "termine_le": "2026-12-22T17:20:00+01:00",
    "resultat": "conforme",
    "pc_ouvert": false,
    "points": [
      { "code": "windows_active", "libelle": "Windows activé", "obligatoire": true, "reponse": "ok", "valeur": "Oui", "commentaire": "", "auto": true }
    ]
  },
  "deploiement": { "id": "1234", "termine_le": "2026-12-22T17:05:00+01:00" }
}
```

| Champ | Valeurs | Longueur |
|---|---|---|
| `emis_le` | **obligatoire**, heure où l'envoi a été préparé | |
| `equipement.numero_serie` | **obligatoire**, code brut | 128 |
| `equipement.marque`, `.modele` | texte ou `null` | 64, 128 |
| `equipement.type` | `portable`, `fixe`, `tout_en_un`, `autre`. `null` compte comme `autre` | |
| `client.glpi_entite_id` | nombre ou `null`. 0 est l'entité racine, pas « inconnu » | |
| `client.code`, `.nom` | texte ou `null` | 64, 255 |
| `commande.reference` | texte ou `null` | 64 |
| `commande.quantite_prevue` | PC attendus dans le lot, 1 à 100 000, ou `null` | |
| `commande.lot_termine` | `true` : aucun autre PC ne viendra. Absent : `false` | |
| `type_sortie` | **obligatoire** : `normal`, `rendu_en_etat`, `envoi_constructeur` | |
| `technicien.nom` | **obligatoire** | 255 |
| `technicien.identifiant` | texte ou `null` | 128 |
| `technicien.authentifie` | `true` si le technicien s'est vraiment identifié | |
| `controle.id` | **obligatoire**, unique pour ce serveur | 64 |
| `controle.nature` | **obligatoire** : `nouveau`, `correction`, `dossier` | |
| `controle.termine_le` | **obligatoire**, heure du contrôle ou de la correction | |
| `controle.resultat` | `conforme`, `non_conforme`. **Obligatoire** sans point, sauf pour `dossier` | |
| `controle.pc_ouvert` | `true`, `false` ou `null` | |
| `controle.points[].code` | **obligatoire** : lettres, chiffres, `_`, `-` | 64 |
| `controle.points[].libelle` | **obligatoire** | 255 |
| `controle.points[].obligatoire` | **obligatoire** : `true` si un défaut sur ce point rend le PC non conforme | |
| `controle.points[].reponse` | **obligatoire** : `ok`, `defaut`, `non_applicable` | |
| `controle.points[].valeur`, `.commentaire` | texte ou `null` | 255, 1000 |
| `controle.points[].auto` | `true` si l'outil a lu la valeur lui-même | |
| `deploiement.id` | texte ou `null` | 64 |

Trop long : 422 avec le champ, rien n'est coupé en silence.

### Ce que le plugin en fait

| `nature` | Quand | Effet |
|---|---|---|
| `nouveau` | Premier contrôle, ou contrôle refait | Nouvelle demande de validation |
| `correction` | Une réponse a été corrigée | La validation est annulée |
| `dossier` | Seuls le client, la commande, la quantité ou « Lot terminé » ont changé | **La validation reste.** Points ignorés. Même `controle.id` que le contrôle concerné ; inconnu, il est traité comme `nouveau` |

- **Résultat** : un `defaut` sur un point obligatoire rend le PC non conforme. Si `resultat` et `points` se contredisent, les points
  gagnent. Non conforme : `en_preparation`, et la validation tombe. `envoi_constructeur` : pas de validation, le PC peut partir.
- **Neuf ou SAV** : fiche SAV active pour ce numéro, ou ticket ouvert avec ce numéro **et** reconnu par le réglage « Tickets
  d'atelier » : le contrôle s'ajoute à la fiche SAV, au niveau SAV. Réglage vide : seule une fiche SAV active compte. L'appelant ne
  décide rien, il lit `origine`. La fiche passe `a_verifier` quand la liste SAV **et** ce contrôle sont faits. Sinon, c'est un neuf.
  Si le SAV arrive après, la fiche devient SAV et garde le contrôle.
- **Client inconnu** : la fiche est « à compléter », jamais une erreur. Le code et le nom servent à **proposer** un client à la
  personne, jamais à le choisir.
- **Client et commande saisis dans GLPI** : seul ce qui a changé depuis le dernier envoi est appliqué. Une valeur identique, même
  `null`, ne remplace pas une saisie. Une valeur devenue `null` est retirée.
- **Client au niveau 1** : 200 ou 201 avec `niveau: 1`, `statut: null`, `fiche_id: null`. Aucune fiche n'est créée, ce n'est pas une
  erreur. Seuls l'`evenement_id`, une empreinte du contenu et la réponse sont gardés.
- **PC déjà parti** : `dossier` et `correction` vont dans l'historique, avec `applique: false`. `nouveau` crée une nouvelle fiche, sauf
  si le contrôle date d'avant le départ. Parti avant que son client soit connu : sa fiche prend le client et la commande reçus, pour
  que son lot soit complet. La quantité et « Lot terminé » comptent toujours : ils valent pour tout le lot.
- **Responsable et son propre PC** : validé d'office si `authentifie` vaut `true` **et** si un administrateur a relié et confirmé
  son identifiant à un responsable. Sinon, `a_verifier`.
- **Lot** : même client et même bon de commande. `lot_termine: true` ferme le lot au nombre de PC présents. **Sans
  `quantite_prevue`, la demande de validation part seulement avec `lot_termine: true`**, ou quand un responsable la lance dans GLPI.
- **Client ou commande corrigés** pour un lot terminé : l'outil envoie un `dossier` par PC. Le nouveau lot attend ceux qui sont encore
  dans l'ancien, environ 15 minutes au plus, pour qu'une seule demande parte.

Réponse, 201, ou 200 si rien n'a été appliqué ou si l'envoi était déjà connu :

```json
{ "ok": true, "applique": true, "fiche_id": 345, "statut": "a_verifier", "origine": "neuf", "niveau": 4, "lot_id": 12,
  "url": "https://glpi.exemple.fr/plugins/controledepart/front/passage.form.php?id=345" }
```

États : `en_preparation`, `controle`, `a_verifier`, `valide`, `refuse`, `force`, `parti`, `clos`.

## evenements

```json
{ "api": 1, "evenement_id": "0c1d6e0a-51c7-4d36-8f39-5b0a0b8f2f10", "type": "deploiement_demarre", "numero_serie": "5CG0000EX1",
  "date": "2026-12-22T18:00:00+01:00" }
```

Le PC est réinstallé : sa fiche active repasse `en_preparation`. `parti` et `clos` ne changent pas. SAV : la liste faite dans GLPI
reste, il manque seulement le nouveau contrôle. PC inconnu : `ok`, sans effet.

```json
{ "ok": true, "applique": true, "fiche_id": 345, "statut": "en_preparation" }
```

## etat

```sh
curl -H "Authorization: Bearer $CLE" "https://glpi.exemple.fr/plugins/controledepart/api/etat.php?code=BC000000"
```
```json
{
  "ok": true, "api": 1, "code": "BC000000", "reconnu_comme": "commande", "trouve": true,
  "autorise": false, "avertissement": false, "motif": "incomplet", "message": "8 PC validés sur 10.",
  "niveau": 4, "total": 10, "valides": 8, "client": "Client exemple", "comparaison_bl": "non_verifiable", "tronque": false,
  "fiches": [
    { "id": 345, "controle_id": "987", "numero_serie": "5CG0000EX1", "modele": "Modele exemple", "statut": "valide", "auto_valide": false,
      "valide_par": "Responsable A", "valide_le": "2026-12-22T17:50:00+01:00", "motif_refus": null }
  ]
}
```

**`autorise` est la seule décision à suivre.** L'appelant ne la recalcule pas. `message` s'affiche tel quel. Toujours 200 quand la
clé est bonne, même pour un code inconnu.

| Champ | Valeurs |
|---|---|
| `reconnu_comme` | `numero_serie`, `numero_interne`, `commande`, `bl`, `inconnu` |
| `motif` | `valide`, `force`, `niveau_libre`, `non_concerne`, `a_verifier`, `refuse`, `en_preparation`, `incomplet`, `inconnu`, `deja_parti`, `clos`, `ambigu`, `bl_different` |
| `avertissement` | `true` au niveau 3 quand le PC aurait été bloqué au niveau 4 |
| `comparaison_bl` | `conforme`, `different`, `non_verifiable`. Seul `different` arrête |
| `controle_id` | Dernier contrôle de Socle reçu pour cette fiche, ou `null`. Afficher « validé » seulement si c'est bien le dernier contrôle de l'outil |
| `fiches` | Toutes celles du lot, parties comprises, 500 au plus (`tronque`). `total` et `valides` ne comptent que les PC restants |

| Cas | Réponse |
|---|---|
| Code inconnu | Niveau le plus élevé des deux, neuf ou SAV ; celui de son client pour un bon connu de Gestion. Pendant la période de transition : autorisé, avec un avertissement |
| Même bon de commande chez deux clients | `ambigu` : scanner les numéros de série |
| Numéro de série d'un PC d'un lot | Répond pour ce PC. Le bon de commande répond pour tout le lot |
| `bl` présenté | Comparé aux numéros de série lus dans ce bon, connu de Gestion. Illisible, inconnu, ou PDF pas encore sur ce serveur (le poste n'attend pas son téléchargement) : `non_verifiable` |

## sorties

```json
{
  "api": 1, "evenement_id": "c8f1a7de-2f3f-4f0e-8a53-3d4d7f1b9c22", "mode": "transporteur", "codes": ["5CG0000EX1"], "sans_pc": false,
  "colis": "COLIS-EXEMPLE-1", "transporteur": "Transporteur exemple", "operateur": "Technicien A", "poste": "POSTE-STOCK",
  "date": "2026-12-22T18:10:00+01:00", "forcage": null
}
```

- `mode` : `transporteur` ou `technicien`. `codes` : numéros de série, bons de commande ou de livraison, 500 au plus ; vide
  seulement avec `sans_pc: true`. Un bon fait sortir **tous** ses PC restants. Sans PC connu, il est rattaché aux PC scannés avec
  lui, sauf s'il est au nom d'un autre client, ou s'il annonce un autre numéro alors qu'un autre bon scanné leur va : il compte
  alors pour un PC jamais contrôlé.
- `forcage` : `null`, ou `{ "par": "…", "motif": "…", "precision": "…", "date": "…", "cause": "glpi_indisponible" }`. `cause` vaut
  `glpi_indisponible` quand GLPI ne répondait pas. **Toute autre valeur, ou aucune, veut dire que la personne a passé outre un
  refus** : les responsables sont prévenus même si le PC est validé.
- Longueurs : 255 pour `colis`, `transporteur`, `operateur`, `poste`, `par` et `motif`, 1000 pour `precision`.
- Un envoi donne un seul mail par responsable, quel que soit le nombre de PC.

**Un départ a déjà eu lieu : il est toujours enregistré.**

| Cas | Ce que le plugin fait |
|---|---|
| PC non autorisé au niveau 4, ou validé seulement après son départ | Départ enregistré, responsables prévenus |
| PC non autorisé au niveau 3 | Départ enregistré, compté « aurait été bloqué », sans mail |
| Déjà parti, ou fiche fermée | Pas compté deux fois, mais noté. Forcé malgré un refus : responsables prévenus |
| Code inconnu, niveau 4 | Fiche « partie, non contrôlée », responsables prévenus |
| Code inconnu, niveau 3 ou période de transition | Fiche « partie », comptée « aurait été bloqué », sans mail |
| Code inconnu, niveau 1 ou 2 | Une ligne dans les départs, pas de fiche. Le contrôle fait avant ce départ la retrouve s'il arrive ensuite |
| Code ambigu | Aucun PC n'est choisi : une trace sur chaque fiche, responsables prévenus. Tous déjà partis : prévenus seulement si le refus a été forcé |
| Départ plus ancien que le dernier contrôle (10 minutes tolérées) | Noté, sans effet : le PC est revenu depuis. Réponse 201, `applique: true`, `enregistres: 0` |

La réponse compte les PC, pour information :

```json
{ "ok": true, "applique": true, "enregistres": 1, "deja_partis": 0, "alertes": 0 }
```

## liste

```json
{
  "ok": true, "total": 2,
  "elements": [
    { "type": "lot", "libelle": "BC000000, 10 PC", "origine": "neuf", "client": "Client exemple", "prepare_par": "Technicien A",
      "depuis": "2026-12-22T17:20:00+01:00", "url": "https://glpi.exemple.fr/plugins/controledepart/front/lot.form.php?id=12" }
  ]
}
```

Le plus ancien en premier, 50 éléments au plus. `total` donne le vrai nombre. `type` : `pc` ou `lot`.

## Erreurs

```json
{ "ok": false, "error": "champ_invalide", "message": "commande.quantite_prevue : un nombre de 1 à 100000 est attendu.", "champ": "commande.quantite_prevue" }
```

| Code | `error` | Que fait l'appelant |
|---|---|---|
| 400 | `corps_invalide`, `api_inconnue` | Alerte, cet envoi attend une correction |
| 401 | `cle_absente`, `cle_invalide` | Toute la file attend, une seule alerte |
| 403 | `droit_manquant`, `liaison_desactivee` | Toute la file attend, une seule alerte |
| 405 | `methode_invalide` | Alerte |
| 409 | `evenement_deja_utilise` | Alerte, cet envoi attend une correction |
| 413 | `corps_trop_grand` | Alerte, cet envoi attend une correction |
| 422 | `champ_invalide`, `numero_invalide`, `date_future`, avec `champ` | Alerte, cet envoi attend une correction |
| 429 | `trop_appels` | Attendre `Retry-After` secondes |
| 500, 503 | `erreur_interne`, `indisponible` | Nouvel essai |

Nouvel essai aussi sur une coupure réseau, 502 et 504.

### Quand le plugin ne répond pas

Une réponse qui n'est pas le JSON attendu veut dire que le plugin est désactivé ou que GLPI est en maintenance. **La file attend, une
seule alerte, rien n'est perdu. Ne pas suivre les redirections.** Mesuré sur GLPI 11.0.12, le 25/12/2026 :

| Situation | Code | Contenu |
|---|---|---|
| Plugin désactivé | **404** | Une page web (`text/html`), avec un cookie de session à ignorer |
| Plugin remplacé, « Mettre à jour » pas encore fait dans GLPI | **404** | La même page |
| GLPI en maintenance | **200** | Une page web (`text/html`) |

En maintenance, **le code 200 ne veut donc pas dire que l'envoi est reçu**. Un envoi est accepté seulement si la réponse est du JSON
avec `"ok": true`.

Voir aussi : [Données](donnees.md), [Tests](tests.md), [Liaisons](../administrateur/liaisons.md).
