<?php

if (!defined('GLPI_ROOT')) {
    die("Sorry. You can't access this file directly");
}

/**
 * Tables du plugin et données livrées. Rejouable : ce qui existe n'est jamais remplacé.
 */
class PluginControledepartSchema
{
    public const PREFIX = 'glpi_plugin_controledepart_';

    /** Colonnes communes, écrites une seule fois. */
    private const ID    = '`id` INT UNSIGNED NOT NULL AUTO_INCREMENT';
    private const FK    = 'INT UNSIGNED NOT NULL DEFAULT 0';
    private const BOOL  = 'TINYINT NOT NULL DEFAULT 0';
    private const DATE  = 'TIMESTAMP NULL DEFAULT NULL';

    /** @return array<string,string> table (sans préfixe) => colonnes et clés */
    private static function tables(): array
    {
        $id = self::ID;
        $fk = self::FK;
        $bool = self::BOOL;
        $date = self::DATE;
        $text = static fn(int $n): string => "VARCHAR($n) NOT NULL DEFAULT ''";

        return [
            /*
             * Une fiche par PC et par passage. `code_actif` porte le numéro tant que la fiche est active, NULL ensuite :
             * sa clé unique garantit, dans la base même, une seule fiche active par numéro.
             */
            'passages' => "$id,
                `name` {$text(255)},
                `entities_id` $fk,
                `code` {$text(128)},
                `code_actif` VARCHAR(128) NULL DEFAULT NULL,
                `numero_brut` {$text(255)},
                `numero_interne` $bool,
                `origine` {$text(8)},
                `statut` {$text(20)},
                `auto_valide` $bool,
                `niveau` TINYINT NOT NULL DEFAULT 1,
                `niveau_applique` TINYINT NOT NULL DEFAULT 1,
                `type_sortie` VARCHAR(20) NOT NULL DEFAULT 'normal',
                `type_appareil` VARCHAR(12) NOT NULL DEFAULT 'autre',
                `marque` {$text(255)},
                `modele` {$text(255)},
                `itemtype` {$text(100)},
                `items_id` $fk,
                `tickets_id` $fk,
                `client_connu` TINYINT NOT NULL DEFAULT 1,
                `client_code` {$text(64)},
                `client_nom` {$text(255)},
                `commande` {$text(64)},
                `plugin_controledepart_lots_id` $fk,
                `hors_lot` $bool,
                `tirages_id` $fk,
                `a_regarder` $bool,
                `deja_refuse` $bool,
                `pc_ouvert` TINYINT NULL DEFAULT NULL,
                `liste_ok` TINYINT NULL DEFAULT NULL,
                `socle_ok` TINYINT NULL DEFAULT NULL,
                `socle_attendu` $bool,
                `socle_controle` VARCHAR(64) NULL DEFAULT NULL,
                `socle_ts` BIGINT NULL DEFAULT NULL,
                `dossier_ts` BIGINT NULL DEFAULT NULL,
                `dossier_recu` LONGTEXT NULL,
                `users_id_tech` $fk,
                `tech_nom` {$text(255)},
                `date_controle` $date,
                `date_demande` $date,
                `date_relance` $date,
                `users_id_valide` $fk,
                `valide_par` {$text(255)},
                `date_valide` $date,
                `nb_refus` SMALLINT UNSIGNED NOT NULL DEFAULT 0,
                `refus_motif` {$text(255)},
                `refus_precision` TEXT NULL,
                `refus_par` {$text(255)},
                `date_refus` $date,
                `est_force` $bool,
                `force_motif` {$text(255)},
                `force_precision` TEXT NULL,
                `aurait_bloque` $bool,
                `depart_non_controle` $bool,
                `statut_avant` {$text(20)},
                `date_sortie` $date,
                `sortie_mode` {$text(20)},
                `cloture_motif` {$text(255)},
                `date_creation` $date,
                `date_mod` $date,
                PRIMARY KEY (`id`),
                UNIQUE KEY `code_actif` (`code_actif`),
                KEY `code` (`code`),
                KEY `entities_id` (`entities_id`),
                KEY `attente` (`statut`, `niveau_applique`, `date_demande`),
                KEY `tickets_id` (`tickets_id`),
                KEY `plugin_controledepart_lots_id` (`plugin_controledepart_lots_id`),
                KEY `tirages_id` (`tirages_id`),
                KEY `commande` (`commande`),
                KEY `item` (`itemtype`, `items_id`),
                KEY `users_id_tech` (`users_id_tech`),
                KEY `users_id_valide` (`users_id_valide`),
                KEY `date_sortie` (`date_sortie`)",

            // Un contrôle terminé : liste du technicien, petite liste du responsable ou contrôle de Socle.
            'controles' => "$id,
                `fiches_id` $fk,
                `source` {$text(16)},
                `nature` {$text(16)},
                `externe_id` {$text(64)},
                `users_id` $fk,
                `auteur` {$text(255)},
                `resultat` {$text(16)},
                `pc_ouvert` TINYINT NULL DEFAULT NULL,
                `type_sortie` {$text(20)},
                `empreinte` {$text(64)},
                `applique` $bool,
                `en_vigueur` $bool,
                `date_controle` $date,
                `controle_ts` BIGINT NOT NULL DEFAULT 0,
                `date_creation` $date,
                PRIMARY KEY (`id`),
                KEY `fiches_id` (`fiches_id`, `en_vigueur`),
                KEY `externe_id` (`externe_id`)",

            // Réponses, avec le libellé du moment : changer une liste ne change pas les fiches déjà faites.
            'reponses' => "$id,
                `controles_id` $fk,
                `rang` SMALLINT UNSIGNED NOT NULL DEFAULT 0,
                `code` {$text(64)},
                `libelle` {$text(255)},
                `obligatoire` $bool,
                `reponse` {$text(16)},
                `valeur` {$text(255)},
                `commentaire` TEXT NULL,
                `auto` $bool,
                PRIMARY KEY (`id`),
                KEY `controles_id` (`controles_id`, `rang`),
                KEY `defauts` (`reponse`, `code`)",

            // Historique : le plugin y ajoute, aucun écran ne le modifie.
            'evenements' => "$id,
                `fiches_id` $fk,
                `lots_id` $fk,
                `tickets_id` $fk,
                `action` {$text(40)},
                `message` TEXT NULL,
                `donnees` LONGTEXT NULL,
                `users_id` $fk,
                `auteur` {$text(255)},
                `date_creation` $date,
                PRIMARY KEY (`id`),
                KEY `fiches_id` (`fiches_id`, `id`),
                KEY `lots_id` (`lots_id`, `id`),
                KEY `tickets_id` (`tickets_id`),
                KEY `action` (`action`, `date_creation`)",

            // `cle` : un seul lot par client et bon de commande, ou par ticket. NULL pour un lot fait à la main.
            'lots' => "$id,
                `name` {$text(255)},
                `entities_id` $fk,
                `cle` VARCHAR(255) NULL DEFAULT NULL,
                `genre` {$text(12)},
                `commande` {$text(64)},
                `client_connu` TINYINT NOT NULL DEFAULT 1,
                `tickets_id` $fk,
                `quantite` INT UNSIGNED NULL DEFAULT NULL,
                `termine` $bool,
                `dossier_ts` BIGINT NULL DEFAULT NULL,
                `dossier_recu` TEXT NULL,
                `date_creation` $date,
                `date_mod` $date,
                PRIMARY KEY (`id`),
                UNIQUE KEY `cle` (`cle`),
                KEY `entities_id` (`entities_id`),
                KEY `commande` (`commande`),
                KEY `tickets_id` (`tickets_id`)",

            // PC tirés au hasard par le serveur, une fois pour toutes, à chaque demande de validation d'un lot.
            'tirages' => "$id,
                `lots_id` $fk,
                `numero` SMALLINT UNSIGNED NOT NULL DEFAULT 1,
                `nb` INT UNSIGNED NOT NULL DEFAULT 0,
                `nb_regarder` INT UNSIGNED NOT NULL DEFAULT 0,
                `statut` VARCHAR(12) NOT NULL DEFAULT 'ouvert',
                `users_id` $fk,
                `auteur` {$text(255)},
                `date_fin` $date,
                `date_creation` $date,
                PRIMARY KEY (`id`),
                KEY `lots_id` (`lots_id`, `statut`)",

            'listes' => "$id,
                `name` {$text(255)},
                `usage_liste` {$text(16)},
                `type_appareil` {$text(12)},
                `is_active` TINYINT NOT NULL DEFAULT 1,
                `date_creation` $date,
                `date_mod` $date,
                PRIMARY KEY (`id`),
                UNIQUE KEY `usage_liste` (`usage_liste`, `type_appareil`)",

            'points' => "$id,
                `listes_id` $fk,
                `code` {$text(64)},
                `libelle` {$text(255)},
                `obligatoire` TINYINT NOT NULL DEFAULT 1,
                `rang` SMALLINT UNSIGNED NOT NULL DEFAULT 0,
                `is_active` TINYINT NOT NULL DEFAULT 1,
                PRIMARY KEY (`id`),
                UNIQUE KEY `code` (`listes_id`, `code`)",

            'motifs' => "$id,
                `name` {$text(255)},
                `avec_texte` $bool,
                `rang` SMALLINT UNSIGNED NOT NULL DEFAULT 0,
                `is_active` TINYINT NOT NULL DEFAULT 1,
                PRIMARY KEY (`id`)",

            // Niveaux propres à un client. 0 : repris du client au-dessus, puis du réglage général.
            'exceptions' => "$id,
                `entities_id` $fk,
                `niveau_neuf` TINYINT NOT NULL DEFAULT 0,
                `niveau_sav` TINYINT NOT NULL DEFAULT 0,
                PRIMARY KEY (`id`),
                UNIQUE KEY `entities_id` (`entities_id`)",

            'remplacants' => "$id,
                `users_id` $fk,
                `date_fin` DATE NULL DEFAULT NULL,
                PRIMARY KEY (`id`),
                UNIQUE KEY `users_id` (`users_id`)",

            'correspondances' => "$id,
                `identifiant` VARCHAR(128) CHARACTER SET utf8mb4 COLLATE utf8mb4_bin NOT NULL DEFAULT '',
                `nom` {$text(255)},
                `users_id` $fk,
                `confirme` $bool,
                `date_creation` $date,
                PRIMARY KEY (`id`),
                UNIQUE KEY `identifiant` (`identifiant`)",

            // Clés des outils reliés : hachées, jamais relisibles.
            'liaisons' => "$id,
                `name` {$text(255)},
                `type` {$text(12)},
                `cle_hash` {$text(64)},
                `cle_debut` {$text(12)},
                `is_active` TINYINT NOT NULL DEFAULT 1,
                `users_id` $fk,
                `date_creation` $date,
                `date_revocation` $date,
                `date_dernier` $date,
                `version_vue` {$text(64)},
                PRIMARY KEY (`id`),
                UNIQUE KEY `cle_hash` (`cle_hash`)",

            // Envois acceptés, gardés sans limite de durée : le même envoi reçu deux fois donne la même réponse.
            'envois' => "$id,
                `evenement_id` CHAR(36) NOT NULL DEFAULT '',
                `liaisons_id` $fk,
                `appel` {$text(20)},
                `empreinte` {$text(64)},
                `reponse` LONGTEXT NULL,
                `date_creation` $date,
                PRIMARY KEY (`id`),
                UNIQUE KEY `evenement_id` (`evenement_id`)",

            // Départs, un par PC, autorisés ou non.
            'sorties' => "$id,
                `fiches_id` $fk,
                `evenement_id` {$text(36)},
                `source` {$text(16)},
                `mode` {$text(20)},
                `code` {$text(255)},
                `colis` {$text(255)},
                `transporteur` {$text(255)},
                `operateur` {$text(255)},
                `poste` {$text(255)},
                `sans_pc` $bool,
                `autorisee` TINYINT NOT NULL DEFAULT 1,
                `forcage` TEXT NULL,
                `annulee` $bool,
                `date_sortie` $date,
                `date_creation` $date,
                PRIMARY KEY (`id`),
                KEY `fiches_id` (`fiches_id`),
                KEY `evenement_id` (`evenement_id`),
                KEY `date_sortie` (`date_sortie`)",

            // Bons de livraison rattachés à un PC, à la main ou par le plugin Gestion.
            'bons' => "$id,
                `fiches_id` $fk,
                `numero` {$text(255)},
                `surveys_id` $fk,
                `comparaison` {$text(16)},
                `auto` $bool,
                `date_creation` $date,
                PRIMARY KEY (`id`),
                UNIQUE KEY `fiche_numero` (`fiches_id`, `numero`),
                KEY `numero` (`numero`),
                KEY `surveys_id` (`surveys_id`)",

            // « Aucun matériel concerné », répondu pour un ticket d'atelier sans fiche.
            'tickets' => "$id,
                `tickets_id` $fk,
                `users_id` $fk,
                `date_creation` $date,
                PRIMARY KEY (`id`),
                UNIQUE KEY `tickets_id` (`tickets_id`)",

            // Départs et changements de ticket que le plugin n'a pas pu suivre : repris par la tâche automatique.
            'reprises' => "$id,
                `action` {$text(12)},
                `tickets_id` $fk,
                `cible` $fk,
                `donnees` LONGTEXT NULL,
                `date_creation` $date,
                PRIMARY KEY (`id`)",

            // Numéros internes G-000001, G-000002… : le compteur est la clé elle-même.
            'numeros' => "$id,
                `date_creation` $date,
                PRIMARY KEY (`id`)",

            'appels' => "$id,
                `cle` {$text(80)},
                `minute` INT UNSIGNED NOT NULL DEFAULT 0,
                `nombre` INT UNSIGNED NOT NULL DEFAULT 0,
                PRIMARY KEY (`id`),
                UNIQUE KEY `cle` (`cle`, `minute`),
                KEY `minute` (`minute`)",
        ];
    }

    public static function install(): void
    {
        global $DB;

        foreach (self::tables() as $name => $columns) {
            $table = self::PREFIX . $name;
            if (!$DB->tableExists($table)) {
                $DB->doQuery("CREATE TABLE `$table` ($columns) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci ROW_FORMAT=DYNAMIC");
            }
        }
        self::installViews();
        PluginControledepartConfig::installDefaults();
        PluginControledepartListe::installDefaults();
        PluginControledepartPassage::ensureDefaultDisplay();
        PluginControledepartAverifier::ensureDefaultDisplay();
        PluginControledepartLot::ensureDefaultDisplay();
    }

    /**
     * « À vérifier » : une ligne par demande, soit un PC seul, soit un lot. Une vue : la liste, ses filtres et ses
     * exports restent ceux de GLPI. Pour un lot mélangé, chaque colonne réunit les valeurs de tous ses PC.
     */
    private static function installViews(): void
    {
        global $DB;

        $f = self::PREFIX . 'passages';
        $l = self::PREFIX . 'lots';
        $DB->doQuery("CREATE OR REPLACE SQL SECURITY INVOKER VIEW `" . self::PREFIX . "averifiers` AS
            SELECT MIN(f.`id`) AS `id`,
                   MIN(f.`entities_id`) AS `entities_id`,
                   IF(f.`plugin_controledepart_lots_id` > 0 AND COUNT(*) > 1, MAX(l.`name`), MIN(f.`name`)) AS `name`,
                   f.`plugin_controledepart_lots_id` AS `plugin_controledepart_lots_id`,
                   COUNT(*) AS `nb`,
                   MIN(f.`origine`) AS `origine`,
                   GROUP_CONCAT(DISTINCT f.`type_appareil` ORDER BY f.`type_appareil` SEPARATOR ',') AS `type_appareil`,
                   GROUP_CONCAT(DISTINCT NULLIF(f.`marque`, '') ORDER BY f.`marque` SEPARATOR ', ') AS `marque`,
                   GROUP_CONCAT(DISTINCT NULLIF(f.`modele`, '') ORDER BY f.`modele` SEPARATOR ', ') AS `modele`,
                   MIN(f.`users_id_tech`) AS `users_id_tech`,
                   GROUP_CONCAT(DISTINCT NULLIF(f.`tech_nom`, '') ORDER BY f.`tech_nom` SEPARATOR ', ') AS `tech_nom`,
                   MIN(f.`tickets_id`) AS `tickets_id`,
                   MIN(f.`commande`) AS `commande`,
                   MIN(f.`client_connu`) AS `client_connu`,
                   MIN(COALESCE(f.`date_demande`, f.`date_controle`)) AS `date_demande`,
                   MIN(f.`date_creation`) AS `date_creation`
              FROM `$f` f
              LEFT JOIN `$l` l ON l.`id` = f.`plugin_controledepart_lots_id`
             WHERE f.`statut` = 'a_verifier' AND f.`niveau_applique` >= 3
             GROUP BY f.`plugin_controledepart_lots_id`, IF(f.`plugin_controledepart_lots_id` > 0, 0, f.`id`)");
    }

    public static function uninstall(): void
    {
        global $DB;

        PluginControledepartFeuille::effacerLogo();
        $DB->doQuery('DROP VIEW IF EXISTS `' . self::PREFIX . 'averifiers`');
        foreach (array_keys(self::tables()) as $name) {
            $DB->doQuery('DROP TABLE IF EXISTS `' . self::PREFIX . $name . '`');
        }
        $DB->delete('glpi_configs', ['context' => PluginControledepartConfig::CONTEXT]);
        $types = [PluginControledepartPassage::class, PluginControledepartAverifier::class, PluginControledepartLot::class];
        foreach ($DB->request(['SELECT' => 'id', 'FROM' => 'glpi_savedsearches', 'WHERE' => ['itemtype' => $types]]) as $row) {
            // Par GLPI : l'alerte et le choix « par défaut » de chaque personne partent avec elle.
            (new SavedSearch())->delete(['id' => $row['id']], true);
        }
        foreach (['glpi_displaypreferences', 'glpi_documents_items', 'glpi_logs', 'glpi_queuednotifications'] as $table) {
            $DB->delete($table, ['itemtype' => $types]);
        }
        $DB->delete('glpi_crontasks', ['itemtype' => PluginControledepartRelance::class]);
    }
}
