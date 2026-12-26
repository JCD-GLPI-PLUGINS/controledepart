# Contrôle départ

[![Documentation](https://img.shields.io/badge/documentation-en%20ligne-1f6feb?style=for-the-badge)](https://jcd-glpi-plugins.github.io/controledepart/) ![GLPI](https://img.shields.io/badge/GLPI-11%20%7C%2012-0e8a16) ![Licence](https://img.shields.io/badge/licence-GPL%20v3%2B-6e7781)

> 📖 **Documentation complète : [lire la documentation](https://jcd-glpi-plugins.github.io/controledepart/)**
>
> Guide utilisateur pas à pas, guide administrateur et documentation développeur, avec des captures.

Contrôle départ est un plugin pour GLPI : aucun PC, neuf ou réparé, ne part sans avoir été vérifié. Le technicien coche une courte liste de points, un responsable regarde le PC, puis valide ou refuse.

![La page « À vérifier »](docs/images/averifier.png)

## Ce que fait le plugin

- **Contrôle** : le technicien scanne le PC et coche une courte liste, propre à chaque type d'appareil.
- **Validation** : le responsable valide ou refuse, avec un motif. Sans validation, le PC ne part pas.
- **Lots de PC neufs** : quelques PC à regarder, tirés au hasard par le serveur.
- **Départ forcé** : possible pour un responsable, avec un motif, et toujours tracé.
- **Quatre niveaux**, du simple rapport au blocage, avec des exceptions par client et une période de transition.
- **Mails** : demande, refus, rappel, départ forcé, départ non contrôlé. Le modèle de chacun se choisit dans les réglages.
- **Suivi** : historique complet, défauts fréquents, feuilles à imprimer.
- **Outils reliés**, s'ils sont là : les plugins [RP](https://jcd-glpi-plugins.github.io/rp/) et [Gestion](https://jcd-glpi-plugins.github.io/gestion/), un serveur de déploiement, un poste de scan. Le plugin marche aussi seul.

## Versions

| GLPI | Branche | Version du plugin | Téléchargement |
|---|---|---|---|
| 12.0.x | `GLPI_12` | 1.0.0 | `controledepart-1.0.0_glpi12` |
| 11.0.x | `GLPI_11` | 1.0.0 | `controledepart-1.0.0_glpi11` |

Prenez la version qui correspond à votre GLPI : une version prévue pour une série de GLPI ne s'installe pas sur une autre.

## Prérequis

- GLPI : la série indiquée dans le tableau des versions, avec PHP 8.2 ou plus.
- Facultatif : **RP** 3.4.0 ou plus (rapports d'atelier et d'intervention), **Gestion** 1.9.0 ou plus (bons de livraison).

## Installation

1. Téléchargez l'archive de la version qui correspond à votre GLPI (tableau ci-dessus).
2. Décompressez-la dans le dossier `plugins` de GLPI : le dossier doit s'appeler `controledepart`.
3. Dans GLPI, ouvrez **Configuration > Plugins**, cliquez sur **Installer**, puis sur **Activer**.
4. Choisissez les responsables, donnez les droits, puis choisissez le niveau.

Rien ne change tant que les niveaux restent à 1, leur valeur d'origine. La suite est dans le [guide administrateur](https://jcd-glpi-plugins.github.io/controledepart/administrateur/).

## Documentation

- [Guide utilisateur](https://jcd-glpi-plugins.github.io/controledepart/utilisateur/) : technicien, responsable, lots, départ
- [Guide administrateur](https://jcd-glpi-plugins.github.io/controledepart/administrateur/) : installation, droits, réglages, mise en service
- [Documentation développeur](https://jcd-glpi-plugins.github.io/controledepart/developpeur/) : architecture, échanges avec les outils reliés, tests
- [Journal des modifications](CHANGELOG.md)

## Licence

Distribué sous licence GNU GPL v3 ou ultérieure. Le texte complet est dans le fichier [LICENSE](LICENSE).
