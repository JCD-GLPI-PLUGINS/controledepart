<?php

if (!defined('GLPI_ROOT')) {
    die("Sorry. You can't access this file directly");
}

/**
 * Outils reliés. Un outil extérieur s'annonce avec une clé, montrée une seule fois et gardée hachée ; les plugins RP et
 * Gestion sont reconnus tout seuls. Un outil absent ou trop ancien ne provoque jamais d'erreur : la page le dit, avec
 * ce qui n'est pas bloqué en attendant.
 */
class PluginControledepartLiaison
{
    public const TYPES = ['socle', 'kiosque'];

    public const DROITS = ['socle' => ['controles', 'evenements', 'etat'], 'kiosque' => ['etat', 'sorties', 'liste']];

    /** Première version de chaque plugin qui sait parler à Contrôle départ. */
    public const RP_MIN      = '3.4.0';
    public const GESTION_MIN = '1.9.0';

    private static function table(): string
    {
        return PluginControledepartSchema::PREFIX . 'liaisons';
    }

    /** @return array<string,string> */
    public static function types(): array
    {
        return [
            'socle'   => __('Socle (préparation des PC neufs)', 'controledepart'),
            'kiosque' => __('Kiosque (poste de scan au départ)', 'controledepart'),
        ];
    }

    /** @return array<int,array<string,mixed>> */
    public static function liste(): array
    {
        global $DB;
        return iterator_to_array($DB->request([
            'SELECT' => ['id', 'name', 'type', 'cle_debut', 'is_active', 'date_creation', 'date_revocation', 'date_dernier', 'version_vue'],
            'FROM'   => self::table(),
            'ORDER'  => ['is_active DESC', 'id DESC'],
        ]), false);
    }

    /** @return string la clé, à copier maintenant : elle n'est écrite nulle part */
    public static function creer(string $name, string $type): string
    {
        global $DB;

        $name = PluginControledepartCode::texte($name);
        if ($name === '' || !in_array($type, self::TYPES, true)) {
            throw new PluginControledepartRefus(__('Indiquer un nom et choisir l\'outil à relier.', 'controledepart'));
        }
        $key = 'cd_' . rtrim(strtr(base64_encode(random_bytes(32)), '+/', '-_'), '=');
        $DB->insert(self::table(), [
            'name' => $name, 'type' => $type, 'cle_hash' => hash('sha256', $key), 'cle_debut' => substr($key, 0, 8), 'is_active' => 1,
            'users_id' => (int) Session::getLoginUserID(), 'date_creation' => date('Y-m-d H:i:s'),
        ]);
        PluginControledepartHistorique::ajouter([], 'liaison', sprintf(__('Clé créée : %1$s, %2$s', 'controledepart'), $name, self::types()[$type]));
        return $key;
    }

    public static function revoquer(int $id): void
    {
        global $DB;
        $row = $DB->request(['FROM' => self::table(), 'WHERE' => ['id' => $id, 'is_active' => 1]])->current();
        if ($row !== null) {
            $DB->update(self::table(), ['is_active' => 0, 'date_revocation' => date('Y-m-d H:i:s')], ['id' => $id]);
            PluginControledepartHistorique::ajouter([], 'liaison', sprintf(__('Clé révoquée : %1$s, %2$s', 'controledepart'), $row['name'], self::types()[$row['type']] ?? $row['type']));
        }
    }

    /** @return array<string,mixed>|null liaison qui porte cette clé, même révoquée */
    public static function parCle(string $key): ?array
    {
        global $DB;
        $hash = hash('sha256', $key);
        $row  = $DB->request(['FROM' => self::table(), 'WHERE' => ['cle_hash' => $hash]])->current();
        return $row !== null && hash_equals((string) $row['cle_hash'], $hash) ? $row : null;
    }

    // ---- État des outils reliés -------------------------------------------------------------------------------------

    /** @return array{0:string,1:string} [état, version] : absent, maj, inactif, ancien ou ok */
    private static function plugin(string $key, string $min): array
    {
        $plugin = new Plugin();
        if (!$plugin->getFromDBbyDir($key)) {
            return ['absent', ''];
        }
        $version = (string) $plugin->fields['version'];
        if (!Plugin::isPluginActive($key)) {
            return [(int) $plugin->fields['state'] === Plugin::NOTUPDATED ? 'maj' : 'inactif', $version];
        }
        return [version_compare($version, $min, '<') ? 'ancien' : 'ok', $version];
    }

    /** @return array{0:string,1:string} état d'un outil extérieur, d'après sa dernière visite */
    private static function outil(string $type): array
    {
        $state = ['absent', ''];
        foreach (self::liste() as $row) {
            if ($row['type'] === $type && $row['is_active']) {
                if ($row['date_dernier'] !== null) {
                    return ['ok', (string) $row['version_vue']];
                }
                $state = ['attente', ''];
            }
        }
        return $state;
    }

    /**
     * Tableau de la page de réglages.
     *
     * @return array<int,array{nom:string,etat:string,libelle:string,icone:string,couleur:string,version:string,min:string,apporte:string,faire:string,libre:string}>
     */
    public static function etats(): array
    {
        $labels = [
            'ok'      => [__('Relié', 'controledepart'), 'ti-plug-connected', 'green'],
            'attente' => [__('Clé créée, jamais utilisée', 'controledepart'), 'ti-hourglass', 'yellow'],
            'ancien'  => [__('Version trop ancienne', 'controledepart'), 'ti-alert-triangle', 'orange'],
            'maj'     => [__('À mettre à jour', 'controledepart'), 'ti-refresh', 'orange'],
            'inactif' => [__('Installé, pas activé', 'controledepart'), 'ti-plug-off', 'secondary'],
            'absent'  => [__('Absent', 'controledepart'), 'ti-plug-off', 'secondary'],
        ];
        $update = static fn(string $name, string $min): array => [
            'ok'      => '',
            'ancien'  => sprintf(__('Mettre %1$s à jour en version %2$s ou plus.', 'controledepart'), $name, $min),
            'maj'     => sprintf(__('Dans Configuration › Plugins : mettre %s à jour, puis l\'activer.', 'controledepart'), $name),
            'inactif' => sprintf(__('Activer %s dans Configuration › Plugins.', 'controledepart'), $name),
            'absent'  => sprintf(__('Installer %1$s, version %2$s ou plus.', 'controledepart'), $name, $min),
        ];
        [$rp, $rpv]           = self::plugin('rp', self::RP_MIN);
        [$gestion, $gestionv] = self::plugin('gestion', self::GESTION_MIN);
        [$socle, $soclev]     = self::outil('socle');
        [$kiosk, $kioskv]     = self::outil('kiosque');
        $key                  = static fn(string $text): array => ['ok' => '', 'attente' => __('Coller la clé dans l\'outil, puis tester la liaison.', 'controledepart'), 'absent' => $text];

        $rows = [
            ['RP', $rp, $rpv, self::RP_MIN, match (true) {
                !PluginControledepartConfig::rapportAtelier() => __('Le rapport d\'intervention attend la validation. Les contrôles de SAV se font avec « Nouveau contrôle ».', 'controledepart'),
                (int) PluginControledepartConfig::get('rapport_intervention') !== 1
                                                              => __('Le contrôle se fait dans le rapport d\'atelier, et « Le client repart avec » attend la validation.', 'controledepart'),
                default                                       => __('Le contrôle se fait dans le rapport d\'atelier, et le rapport d\'intervention attend la validation.', 'controledepart'),
            },
                $update('RP', self::RP_MIN)[$rp],
                __('Les rapports signés dans RP ne sont pas bloqués. Les contrôles de SAV se font ici, avec « Nouveau contrôle ».', 'controledepart')],
            ['Gestion', $gestion, $gestionv, self::GESTION_MIN, __('La signature d\'un bon de livraison attend la validation, et enregistre le départ.', 'controledepart'),
                $update('Gestion', self::GESTION_MIN)[$gestion],
                __('La signature des bons de livraison n\'est pas bloquée. Le départ s\'enregistre sur la fiche.', 'controledepart')],
            ['Socle', $socle, $soclev, '', __('Les contrôles des PC neufs arrivent tout seuls.', 'controledepart'),
                $key(__('Suivre les étapes ci-dessous.', 'controledepart'))[$socle],
                __('Un PC neuf préparé avec Socle n\'est pas connu ici. Le saisir avec « Nouveau contrôle ».', 'controledepart')],
            [__('Kiosque', 'controledepart'), $kiosk, $kioskv, '', __('Un colis scanné au départ est arrêté si un PC n\'est pas validé.', 'controledepart'),
                $key(__('Créer une clé « Kiosque » et la coller dans l\'outil de scan.', 'controledepart'))[$kiosk],
                __('Un colis remis au transporteur n\'est pas arrêté. Seules les signatures dans GLPI peuvent l\'être.', 'controledepart')],
        ];
        return array_map(static fn(array $r): array => [
            'nom' => $r[0], 'etat' => $r[1], 'libelle' => $labels[$r[1]][0], 'icone' => $labels[$r[1]][1], 'couleur' => $labels[$r[1]][2],
            'version' => $r[2], 'min' => $r[3], 'apporte' => $r[4], 'faire' => $r[5], 'libre' => $r[1] === 'ok' ? '' : $r[6],
        ], $rows);
    }
}
