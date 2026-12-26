<?php

if (!defined('GLPI_ROOT')) {
    die("Sorry. You can't access this file directly");
}

/**
 * Lecture des codes scannés ou tapés : numéro de série, numéro interne, bon de commande, bon de livraison.
 * Le seul endroit du plugin qui nettoie et reconnaît un code ; les autres outils envoient le code brut.
 */
class PluginControledepartCode
{
    public const MAX = 128;

    /** Numéros que les fabricants laissent dans le BIOS (comparés sans majuscules, espaces ni points). */
    public const BIDONS = [
        'To be filled by O.E.M.', 'Default string', 'System Serial Number', 'Chassis Serial Number', 'Not Specified',
        'Not Applicable', 'N/A', 'None', 'Null', 'Unknown', 'Invalid', 'OEM', '123456789', '0123456789', '1234567890',
    ];

    /** Majuscules, sans espace ni caractère invisible. Les tirets restent. */
    public static function nettoyer($brut): string
    {
        if (!is_scalar($brut)) {
            return '';
        }
        $code = preg_replace('/[\s\p{Z}\p{C}]+/u', '', (string) $brut);
        // Texte qui n'est pas de l'UTF-8 (douchette mal réglée) : lu octet par octet.
        $code ??= preg_replace('/[^\x21-\x7E]+/', '', (string) $brut);
        return mb_strtoupper((string) $code, 'UTF-8');
    }

    /** Texte tapé, sans espace au bord. Le mot « NULL » seul est vide : la base de GLPI le confond avec une absence de valeur. */
    public static function texte($brut, int $max = 255): string
    {
        $text = is_scalar($brut) ? mb_substr(trim((string) $brut), 0, $max) : '';
        return strcasecmp($text, 'null') === 0 ? '' : $text;
    }

    /** Bon de commande : majuscules, sans espace au début ni à la fin. */
    public static function commande($brut): string
    {
        return is_scalar($brut) ? mb_strtoupper(self::texte(preg_replace('/[\p{Z}\p{C}]+/u', ' ', (string) $brut) ?? '', self::MAX), 'UTF-8') : '';
    }

    /** Le numéro ne désigne aucun PC en particulier : vide, trop court, laissé par le fabricant… */
    public static function estBidon($brut): bool
    {
        $code = self::nettoyer($brut);
        if (mb_strlen($code) < 4 || preg_match('/^(.)\1*$/u', $code)) {
            return true;
        }
        static $known = [];
        $extra = (string) PluginControledepartConfig::get('numeros_bidons');
        $known[$extra] ??= array_flip(array_filter(array_map(
            self::simplifier(...),
            array_merge(self::BIDONS, preg_split('/\R/', $extra) ?: [])
        )));
        return isset($known[$extra][self::simplifier($code)]);
    }

    /** Numéro d'inventaire d'un matériel de GLPI, et numéro de série d'aucun : ce n'est sans doute pas le bon. */
    public static function estInventaire(string $code): bool
    {
        if ($code === '') {
            return false;
        }
        foreach ([Computer::class, Monitor::class, Printer::class, Peripheral::class] as $itemtype) {
            if (countElementsInTable($itemtype::getTable(), ['serial' => $code, 'is_deleted' => 0]) > 0) {
                return false;
            }
        }
        return countElementsInTable(Computer::getTable(), ['otherserial' => $code, 'is_deleted' => 0]) > 0;
    }

    private static function simplifier($text): string
    {
        return str_replace('.', '', self::nettoyer($text));
    }

    /** Forme d'un numéro interne, créé par ce plugin (G-000123) ou par Socle (S-7K2F-000123). */
    public static function estInterne($brut): bool
    {
        return preg_match('/^[A-Z0-9-]{6,40}$/', self::nettoyer($brut)) === 1;
    }

    /** Numéro interne pour un PC sans étiquette. Le compteur ne ressert jamais un numéro. */
    public static function nouveauNumero(): string
    {
        global $DB;
        do {
            $DB->insert(PluginControledepartSchema::PREFIX . 'numeros', ['date_creation' => date('Y-m-d H:i:s')]);
            $code = sprintf('G-%06d', $DB->insertId());
        } while (countElementsInTable(PluginControledepartPassage::getTable(), ['code' => $code]) > 0);
        return $code;
    }

    /**
     * Numéros possibles pour un code scanné, le plus sûr d'abord.
     *
     * Les codes-barres de certains fabricants ajoutent un préfixe et le modèle devant le numéro. Leurs formats
     * s'ajoutent ici, après le code exact, une fois vérifiés sur de vraies étiquettes : aucun n'est deviné.
     *
     * @return string[]
     */
    private static function candidats(string $code): array
    {
        return [$code];
    }

    /**
     * Que désigne ce code ? Recherche exacte. Plusieurs réponses possibles : « ambigu », jamais un choix à la place de
     * la personne.
     *
     * @param bool $mes_clients ne chercher que chez les clients visibles de la personne connectée
     * @return array{code:string,type:string,fiches:int[],ambigu:bool} type : numero_serie, numero_interne, commande, bl
     *         ou inconnu
     */
    public static function reconnaitre($brut, bool $mes_clients = false): array
    {
        global $DB;

        $code   = self::nettoyer($brut);
        $result = ['code' => $code, 'type' => 'inconnu', 'fiches' => [], 'ambigu' => false];
        if ($code === '' || mb_strlen($code) > 255) {
            return $result;
        }
        $table = PluginControledepartPassage::getTable();
        $scope = static fn(string $t): array => $mes_clients ? getEntitiesRestrictCriteria($t) : [];
        $found = [];
        $ghost = false;

        foreach (self::candidats($code) as $candidate) {
            // La fiche active d'abord ; sinon la dernière fiche close (PC déjà parti).
            $row = $DB->request([
                'SELECT' => ['id', 'numero_interne', 'statut', 'date_controle'],
                'FROM'   => $table,
                'WHERE'  => ['code' => $candidate] + $scope($table),
                'ORDER'  => [new \Glpi\DBAL\QueryExpression('(`code_actif` IS NULL) ASC'), 'id DESC'],
                'LIMIT'  => 1,
            ])->current();
            if ($row !== null) {
                $found[$row['numero_interne'] ? 'numero_interne' : 'numero_serie'] = [(int) $row['id']];
                // Scanné au départ avant l'arrivée des contrôles : ce code était peut-être celui d'un lot ou d'un bon.
                $ghost = $row['statut'] === 'parti' && $row['date_controle'] === null;
                break;
            }
        }

        // Bon de commande : les PC de son lot. Un PC sorti du lot part à part, il n'y est plus.
        $order = self::commande($brut);
        $lots  = [];
        $list  = [];
        if ($order !== '') {
            $lotTable = PluginControledepartLot::getTable();
            foreach ($DB->request(['SELECT' => ['id', 'cle'], 'FROM' => $lotTable, 'WHERE' => ['commande' => $order, 'genre' => 'neuf'] + $scope($lotTable), 'ORDER' => 'id']) as $row) {
                $lots[(string) $row['cle']] = (int) $row['id'];
            }
            // Client à compléter, et plus aucun PC à faire partir : ce reste ne rend pas le bon ambigu.
            if (count($lots) > 1 && isset($lots['C|?|' . $order])
                && countElementsInTable($table, ['plugin_controledepart_lots_id' => $lots['C|?|' . $order], 'statut' => PluginControledepartPassage::ACTIFS]) === 0) {
                unset($lots['C|?|' . $order]);
            }
            $lots = array_values($lots);
            foreach ($DB->request(['SELECT' => 'id', 'FROM' => $table, 'WHERE' => ($lots !== [] ? ['plugin_controledepart_lots_id' => $lots] : ['commande' => $order]) + $scope($table), 'ORDER' => 'id']) as $row) {
                $list[] = (int) $row['id'];
            }
        }
        if ($list !== []) {
            $found['commande'] = $list;
        }

        $list = PluginControledepartBon::fichesDuBon($brut);
        if ($list !== [] && $mes_clients) {
            $list = array_map('intval', array_column(iterator_to_array($DB->request(['SELECT' => 'id', 'FROM' => $table, 'WHERE' => ['id' => $list] + $scope($table), 'ORDER' => 'id']), false), 'id'));
        }
        if ($list !== []) {
            $found['bl'] = $list;
        }

        if ($found === []) {
            return $result;
        }
        if (count($found) > 1 && $ghost) {
            array_shift($found);
        }
        $result['type']   = (string) array_key_first($found);
        $result['fiches'] = array_values(array_unique(array_merge(...array_values($found))));
        // Même bon de commande chez deux clients, ou code qui désigne à la fois un PC et un bon.
        $result['ambigu'] = count($found) > 1 || ($result['type'] === 'commande' && count($lots) > 1);
        return $result;
    }

    /**
     * Code-barres Code 128 (jeu B) en SVG, fait sur place : aucun service extérieur, aucune bibliothèque.
     */
    public static function codeBarres(string $text, int $height = 60): string
    {
        // Largeurs des barres et des espaces, valeurs 0 à 106 de la norme.
        static $patterns = ['212222','222122','222221','121223','121322','131222','122213','122312','132212','221213',
            '221312','231212','112232','122132','122231','113222','123122','123221','223211','221132','221231','213212',
            '223112','312131','311222','321122','321221','312212','322112','322211','212123','212321','232121','111323',
            '131123','131321','112313','132113','132311','211313','231113','231311','112133','112331','132131','113123',
            '113321','133121','313121','211331','231131','213113','213311','213131','311123','311321','331121','312113',
            '312311','332111','314111','221411','431111','111224','111422','121124','121421','141122','141221','112214',
            '112412','122114','122411','142112','142211','241211','221114','413111','241112','134111','111242','121142',
            '121241','114212','124112','124211','411212','421112','421211','212141','214121','412121','111143','111341',
            '131141','114113','114311','411113','411311','113141','114131','311141','411131','211412','211214','211232',
            '2331112'];

        if (preg_match('/^[\x20-\x7E]+$/', $text) !== 1) {
            return '';
        }
        $values = [104];
        $sum    = 104;
        foreach (str_split($text) as $i => $char) {
            $value    = ord($char) - 32;
            $values[] = $value;
            $sum     += $value * ($i + 1);
        }
        $values[] = $sum % 103;
        $values[] = 106;

        $x    = 10;
        $bars = '';
        foreach ($values as $value) {
            foreach (str_split($patterns[$value]) as $i => $width) {
                if ($i % 2 === 0) {
                    $bars .= '<rect x="' . $x . '" y="0" width="' . $width . '" height="' . $height . '"/>';
                }
                $x += (int) $width;
            }
        }
        return '<svg xmlns="http://www.w3.org/2000/svg" role="img" aria-label="' . htmlescape($text) . '" viewBox="0 0 ' . ($x + 10) . ' ' . $height
            . '" width="' . (2 * ($x + 10)) . '" height="' . $height . '" preserveAspectRatio="none" shape-rendering="crispEdges">'
            . '<rect width="100%" height="100%" fill="#fff"/><g fill="#000">' . $bars . '</g></svg>';
    }
}
