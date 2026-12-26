---
title: Documentation développeur
nav_order: 4
has_children: true
permalink: /developpeur/
---

# Documentation développeur

Plugin GLPI 11 et 12 (une branche pour chacun), clé `controledepart`. Classes à l'ancienne (`inc/xxx.class.php`, `PluginControledepartXxx`), gabarits Twig,
aucune dépendance ajoutée.

## Où se trouve quoi

| Fichier | Rôle |
|---|---|
| `inc/moteur.class.php` | **Toutes** les écritures de fiches, lots, tirages, départs. Un seul endroit décide d'un changement d'état |
| `inc/decision.class.php` | La réponse à « ce PC peut-il partir ? ». Lecture seule, une seule règle pour tous les écrans |
| `inc/code.class.php` | Reconnaissance des codes scannés, faux numéros, numéros internes, code-barres Code 128 |
| `inc/passerelle.class.php` | **La seule classe que RP et Gestion appellent** : `peutPartir`, `avantSignature`, `enregistrerSortie`, `archiver`, `carte`, `enregistrerDepuisRapport`, `pourRapport`, `etat`, `compteAtelier` |
| `inc/carte.class.php` | La carte posée dans leurs fenêtres, et l'enregistrement de ses réponses |
| `inc/liste.class.php` | Listes de points, motifs, lecture des réponses |
| `inc/config.class.php` | Réglages (`glpi_configs`, contexte `plugin:controledepart`), niveaux, exceptions |
| `inc/responsable.class.php` | Qui est responsable, aujourd'hui |
| `inc/passage.class.php` | La fiche vue par GLPI : recherche, onglets, action de masse, états |
| `inc/lot.class.php`, `inc/averifier.class.php` | Le lot, et la page « À vérifier » (une vue SQL, une ligne par PC seul ou par lot) |
| `inc/ticket.class.php` | Onglet du ticket, crochets sur `Ticket` et `ITILSolution` |
| `inc/notificationtargetpassage.class.php` | Les cinq mails |
| `inc/relance.class.php` | Tâche automatique `relance` : tickets à reprendre, demandes oubliées, puis rappel groupé |
| `inc/bon.class.php` | Bons de livraison rattachés, comparaison du numéro de série et du texte d'un bon |
| `inc/liaison.class.php`, `inc/correspondance.class.php` | Clés des outils reliés, techniciens de Socle |
| `public/api/*.php`, `inc/api.class.php` | Les six appels des outils reliés, sans session. Clé, limites, envoi reçu une seule fois, erreurs |
| `inc/message.class.php`, `inc/apierreur.class.php` | Chaque champ reçu, vérifié avant toute écriture ; un refus, avec son code et son champ |
| `inc/etat.class.php` | « Ce code peut-il partir ? » pour un poste de scan. Lecture seule |
| `inc/ecran.class.php` | Prépare les données des pages. N'écrit jamais |
| `inc/occupe.class.php` | `PluginControledepartOccupe` : le verrou n'a pas été obtenu en 10 secondes |
| `front/action.php` | Toutes les actions, en POST, une par bouton |
| `front/carte.php` | État de la carte (GET, ne change rien), `verifier`, `demander`, `sans_materiel` (POST), en JSON |
| `public/js/controledepart.js` | Confort de saisie. Aucune règle : le serveur vérifie tout |

La classe d'une fiche s'appelle `PluginControledepartPassage`, et sa table `…_passages` : GLPI déduit la classe du nom de la
table, et sa règle de singulier transforme « fiches » en « fich ».

## Les règles à garder

- **Une seule porte d'écriture** : `PluginControledepartMoteur::executer()` prend un verrou (`GET_LOCK`), ouvre une transaction,
  exécute l'action, complète les tirages, envoie les demandes devenues prêtes, valide, **puis** envoie les mails. Rien n'est envoyé
  si l'action échoue.
- Un refus prévu est une exception `PluginControledepartRefus`, dont le texte est montré tel quel. Toute autre erreur est une panne.
- L'état d'une fiche ne se change jamais par l'API de GLPI ni par une action de masse : `prepareInputForAdd` et
  `prepareInputForUpdate` refusent.
- L'historique s'ajoute, il ne se modifie pas.
- Un changement de ticket n'échoue jamais à cause du plugin : ce qui n'a pas pu suivre va dans `reprises`.
- `locales/en_GB.mo` est vide, et doit rester : sans aucun fichier de langue, GLPI cherche la traduction à chaque texte et les listes
  deviennent très lentes.
- Une adresse (GET) ne change jamais rien.
- Les appels sans session se déclarent dans `plugin_controledepart_boot()`. Dans `plugin_init_…`, c'est trop tard : GLPI a déjà
  ouvert une session.

## Les états

```mermaid
stateDiagram-v2
    [*] --> en_preparation
    [*] --> parti : code inconnu scanné au départ, niveau 3 ou 4
    en_preparation --> controle : liste finie, niveau 2
    en_preparation --> a_verifier : liste finie, niveau 3 ou 4
    a_verifier --> valide : un responsable
    a_verifier --> refuse : un responsable
    refuse --> a_verifier : contrôle refait
    a_verifier --> force : départ forcé
    refuse --> force
    en_preparation --> force
    valide --> a_verifier : validation annulée
    valide --> en_preparation : ticket rouvert, numéro corrigé
    controle --> en_preparation : PC réinstallé, ou contrôle non conforme
    a_verifier --> en_preparation : PC réinstallé, ou contrôle non conforme
    refuse --> en_preparation : PC réinstallé
    valide --> en_preparation : PC réinstallé, ou contrôle non conforme
    force --> en_preparation : PC réinstallé
    valide --> parti
    force --> parti
    controle --> parti
    parti --> valide : départ annulé
    a_verifier --> clos : fermée sans départ
```

Le niveau d'une fiche est le plus petit entre celui de sa création et celui en vigueur : baisser un niveau libère, le monter ne
bloque pas les PC déjà contrôlés.

## Crochets

| Crochet du plugin | Quand | Contenu |
|---|---|---|
| `controledepart_ticket` | Après chaque action qui touche les PC d'un ticket, une fois la base validée | `['tickets_id' => 12, 'numeros' => ['ANCIEN' => 'NOUVEAU'], 'vers' => 0]`. `numeros` : seulement ceux qui viennent d'être corrigés. `vers` : le ticket gardé, quand celui-ci vient d'y être fusionné |

## Relier un autre plugin

N'appeler que `PluginControledepartPasserelle`, après avoir vérifié que le plugin est actif et que `version()` convient. Ne jamais
lire les tables. Un `PluginControledepartRefus` porte une phrase à montrer ; toute autre exception est une panne.

```php
$sujet = ['tickets_id' => 12, 'bons' => [['numero' => 'BL0001', 'surveys_id' => 5, 'entities_id' => 3, 'texte' => '…']]];

$decision = PluginControledepartPasserelle::avantSignature($sujet, 'Signature du bon BL0001');   // avant d'écrire quoi que ce soit
if (!$decision['autorise']) { /* montrer $decision['message'], ne rien enregistrer */ }

PluginControledepartPasserelle::enregistrerSortie($sujet, ['source' => 'gestion', 'mode' => 'signature']); // la signature existe
```

| Règle | Détail |
|---|---|
| Une signature déjà donnée | Ne pas appeler `avantSignature` : appeler `enregistrerSortie`, qui accepte toujours |
| Rapport et bon ensemble | Un seul `avantSignature` avec le ticket **et** les bons |
| Bon signé seul | `'rapport' => false` : un PC du ticket qui est sur un autre bon ne l'arrête pas |
| Refus | `motifs` donne le code de chaque raison (`a_verifier`, `bl_different`, `retour_constructeur`…). À l'écran, montrer `message` |
| Demande de signature, lue plus tard par la tablette ou le client | Garder `compteAtelier()` côté serveur avec la demande, puis le redonner : `'par_atelier' => true` ou `false`. Sinon, c'est le compte connecté qui compte |
| Rapport d'intervention non contrôlé | `etat()` : `autorise` parle du PC, quel que soit le réglage. `rapports['intervention']` à faux : ce rapport se signe sans attendre, seuls les bons attendent |
| Tâche créée quand tout est prêt | `etat()` : attendre tant que `constructeur` est vrai, le PC est parti chez le constructeur et pas encore revenu |
| Numéro corrigé pendant qu'une fenêtre est ouverte | `numeros()` rend les anciens numéros du ticket et le bon |
| Moteur occupé | `enregistrerSortie` rend `plus_tard` à vrai : le départ est dans `reprises`, la tâche automatique le reprend |

Voir aussi : [Données](donnees.md), [Tests](tests.md), [Contrat d'échange](api.md) pour un outil hors de GLPI.
