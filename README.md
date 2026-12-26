# Contrôle départ

Plugin pour GLPI 11 et GLPI 12. Aucun PC, neuf ou réparé, ne part sans avoir été vérifié.

- Le **technicien** scanne le PC et coche une courte liste de points.
- Le **responsable** regarde le PC, puis valide ou refuse, avec un motif.
- Un **lot** de PC neufs se vérifie en regardant quelques PC tirés au hasard par le serveur.
- Sans validation, le PC ne part pas. Un responsable peut forcer un départ, avec un motif.
- Quatre **niveaux**, du simple rapport au blocage, avec des exceptions par client.

Le plugin marche seul. RP, Gestion, l'outil de déploiement Socle et un poste de scan s'y relient s'ils sont là.

## Versions

| GLPI | Branche | Version |
|---|---|---|
| 11.0 | `GLPI_11` | 1.0.0 |
| 12.0 | `GLPI_12` | 1.0.0 |

Le dossier d'une version ne marche pas sur l'autre : prendre la bonne branche.

## Installation

1. Copier le dossier dans `plugins/` de GLPI, sous le nom `controledepart`.
2. **Configuration → Plugins** : **Installer**, puis **Activer**.
3. Choisir les responsables, donner les droits, puis choisir le niveau.

Rien ne change tant que les niveaux restent à 1, leur valeur d'origine.

## Documentation

- [Guide utilisateur](docs/utilisateur/index.md)
- [Guide administrateur](docs/administrateur/index.md)
- [Documentation développeur](docs/developpeur/index.md)
- [Journal des modifications](CHANGELOG.md)

## Licence

GNU GPL v3 ou ultérieure. Texte complet : [LICENSE](LICENSE).
