<?php

if (!defined('GLPI_ROOT')) {
    die("Sorry. You can't access this file directly");
}

/**
 * Bons de livraison rattachés aux PC : à la main, ou par le plugin Gestion. Un PC peut en avoir plusieurs. Quand le texte
 * du bon est lisible, le numéro de série du PC y est cherché : c'est ce qui évite de livrer le PC d'un autre.
 */
class PluginControledepartBon
{
    /** Saisie à la main. Un bon du plugin Gestion peut porter un nom plus long, celui de son fichier. */
    public const MAX = 100;

    /** Numéros plus courts : trouvés seulement d'un seul tenant, sinon des chiffres voisins feraient illusion. */
    private const COUPABLE = 6;

    /** Ligne qui rattache vraiment le PC au bon. Une ligne automatique « different » dit seulement pourquoi il est arrêté. */
    private const PORTE = ['OR' => ['auto' => 0, 'comparaison' => 'conforme']];

    private static function table(): string
    {
        return PluginControledepartSchema::PREFIX . 'bons';
    }

    /** Ce bon est-il celui du PC ? Oui si son numéro y est écrit, ou si une personne les a reliés. */
    public static function porte(array $ligne): bool
    {
        return $ligne['comparaison'] === 'conforme' || (!$ligne['auto'] && $ligne['comparaison'] !== 'different');
    }

    public static function numero($brut): string
    {
        return PluginControledepartCode::nettoyer($brut);
    }

    /** @return int[] fiches rattachées à ce bon */
    public static function fichesDuBon($brut): array
    {
        global $DB;

        $number = self::numero($brut);
        $ids    = [];
        if ($number !== '' && mb_strlen($number) <= 255) {
            foreach ($DB->request(['SELECT' => 'fiches_id', 'DISTINCT' => true, 'FROM' => self::table(), 'WHERE' => ['numero' => $number] + self::PORTE, 'ORDER' => 'fiches_id']) as $row) {
                $ids[] = (int) $row['fiches_id'];
            }
        }
        return $ids;
    }

    /** Fiches rattachées à un bon : par son numéro, ou par la ligne du plugin Gestion. @return int[] */
    public static function fichesLiees(string $numero, int $surveys_id): array
    {
        global $DB;

        $or = array_filter(['numero' => $numero, 'surveys_id' => $surveys_id]);
        if ($or === []) {
            return [];
        }
        $rows = $DB->request(['SELECT' => 'fiches_id', 'DISTINCT' => true, 'FROM' => self::table(), 'WHERE' => [['OR' => $or], self::PORTE], 'ORDER' => 'fiches_id']);
        return array_map('intval', array_column(iterator_to_array($rows, false), 'fiches_id'));
    }

    /** Un bon de ce PC porte-t-il un autre numéro de série ? */
    public static function different(int $fiches_id): bool
    {
        return countElementsInTable(self::table(), ['fiches_id' => $fiches_id, 'comparaison' => 'different']) > 0;
    }

    /** @return array<int,array<string,mixed>> */
    public static function pourFiche(int $fiches_id): array
    {
        global $DB;
        return iterator_to_array($DB->request(['FROM' => self::table(), 'WHERE' => ['fiches_id' => $fiches_id], 'ORDER' => 'id']), false);
    }

    // ---- Numéro de série et bon --------------------------------------------------------------------------------------

    /** @return array<string,array{0:string,1:string,2:string}> résultat => [texte, icône, couleur] */
    public static function comparaisons(): array
    {
        return [
            'conforme'       => [__('Numéro de série présent sur le bon', 'controledepart'), 'ti-check', 'green'],
            'different'      => [__('Le bon porte un autre numéro de série', 'controledepart'), 'ti-alert-triangle', 'orange'],
            'non_verifiable' => [__('Aucun numéro de série lisible sur le bon', 'controledepart'), 'ti-minus', 'secondary'],
        ];
    }

    /**
     * Cherche le numéro d'un PC dans le texte d'un bon.
     *
     * « different » demande que le bon annonce lui-même des numéros de série (« N° de série », « S/N »…). Sans cela, rien ne
     * dit que les nombres du bon en sont : « non_verifiable », qui ne bloque pas.
     *
     * @param string $numero numéro du bon : écrit près de la case « N° de série », il n'en est pas un
     */
    public static function comparer(string $texte, string $code, bool $interne = false, string $numero = ''): string
    {
        $code = PluginControledepartCode::nettoyer($code);
        $text = mb_strtoupper(preg_replace('/[\p{Z}\p{C}]+/u', ' ', $texte) ?? '', 'UTF-8');
        // Un numéro interne n'est connu que de GLPI : le fournisseur ne peut pas l'avoir écrit.
        if (trim($text) === '' || $code === '' || $interne) {
            return 'non_verifiable';
        }
        // Le texte d'un PDF peut couper un numéro par des espaces.
        $glue = mb_strlen($code) >= self::COUPABLE ? ' ?' : '';
        $look = implode($glue, array_map(static fn(string $c): string => preg_quote($c, '/'), mb_str_split($code)));
        if (preg_match('/(?<![\p{L}\p{N}])' . $look . '(?![\p{L}\p{N}])/u', $text) === 1) {
            return 'conforme';
        }
        return self::numerosAnnonces($texte, $numero) === [] ? 'non_verifiable' : 'different';
    }

    /**
     * Numéros que le bon annonce comme des numéros de série : seulement sur la ligne de la case. Une case vide, suivie du
     * numéro du bon ou de la commande, n'en annonce aucun.
     *
     * @return string[]
     */
    private static function numerosAnnonces(string $texte, string $numero): array
    {
        $label = '(?:N(?:UM[EÉ]RO|[°ºO.]+)S?\s?(?:DE\s)?S[EÉ]RIES?|S\s?\/\s?N|SERIAL(?:\sN(?:UMBER|[°ºO.]+))?|\bSN(?=\s?[:#]))';
        $found = [];
        foreach (preg_split('/\R/u', $texte) ?: [] as $line) {
            $line = mb_strtoupper(preg_replace('/[\p{Z}\p{C}]+/u', ' ', $line) ?? '', 'UTF-8');
            if (!preg_match_all('/' . $label . '\s?[:#.\-]*\s?((?:[A-Z0-9][A-Z0-9\-]{4,}[ ,;\/]*)+)/u', $line, $matches)) {
                continue;
            }
            foreach ($matches[1] as $list) {
                foreach (preg_split('/[ ,;\/]+/', $list, -1, PREG_SPLIT_NO_EMPTY) as $word) {
                    // Un numéro de série a au moins un chiffre. Un mot, un numéro de bon ou de commande n'en est pas un.
                    if (preg_match('/\d/', $word) === 1 && self::numero($word) !== self::numero($numero) && preg_match('/^(?:B[CL]|CC|FA|CDE|CMD)-?\d+$/', $word) !== 1) {
                        $found[$word] = true;
                    }
                }
            }
        }
        return array_keys($found);
    }

    /**
     * PC suivis dont le numéro est écrit sur un bon : un bon de PC neufs n'a pas de ticket, son texte est le seul lien.
     *
     * Cherchés chez le client du bon, et parmi les PC sans client connu. Un numéro court se trouverait dans n'importe quel
     * texte : il ne compte pas.
     *
     * @param string[] $statuts états cherchés ; « parti » : la dernière fiche de chaque numéro
     * @return array<int,array<string,mixed>> fiche => ligne
     */
    public static function fichesDansTexte(string $texte, int $entities_id, array $statuts = PluginControledepartPassage::ACTIFS): array
    {
        global $DB;

        $plain = PluginControledepartCode::nettoyer($texte);
        $rows  = [];
        if ($plain === '') {
            return $rows;
        }
        foreach ($DB->request([
            'FROM'  => PluginControledepartSchema::PREFIX . 'passages',
            'WHERE' => [
                'statut'         => $statuts,
                'numero_interne' => 0,
                'OR'             => ['entities_id' => $entities_id, 'client_connu' => 0],
            ],
            'ORDER' => 'id',
        ]) as $row) {
            $code = (string) $row['code'];
            if (mb_strlen($code) >= self::COUPABLE && str_contains($plain, $code) && self::comparer($texte, $code) === 'conforme') {
                $rows[$code] = $row;
            }
        }
        return array_column($rows, null, 'id');
    }

    /**
     * Garde ce que dit un bon de chaque PC : « conforme » le rattache ; « different » garde la trace de ce qui l'arrête, sans
     * le rattacher.
     *
     * @param array<int,string> $resultats fiche => comparaison
     * @param int[]             $libres    fiches que ce bon n'arrête pas, ou plus
     */
    public static function garder(string $numero, int $surveys_id, array $resultats, array $libres = []): void
    {
        global $DB;

        $known = array_column(iterator_to_array($DB->request(['FROM' => self::table(), 'WHERE' => ['numero' => $numero]]), false), null, 'fiches_id');
        $new   = array_filter($resultats, static fn(string $result, int $id): bool => ($known[$id]['comparaison'] ?? null) !== $result
            || ($surveys_id > 0 && (int) $known[$id]['surveys_id'] !== $surveys_id), ARRAY_FILTER_USE_BOTH);
        $old   = array_filter(array_intersect_key($known, array_flip($libres)), static fn(array $row): bool => $row['auto'] && !self::porte($row));
        if ($new === [] && $old === []) {
            return;
        }
        PluginControledepartMoteur::executer(static function () use ($DB, $new, $old, $numero, $surveys_id): void {
            foreach ($new as $id => $result) {
                $f = PluginControledepartMoteur::fiche($id);
                self::relier($f, $numero, $surveys_id, true, $result === 'different');
                self::noterComparaison($f, $numero, $result);
            }
            if ($old !== []) {
                $DB->delete(self::table(), ['id' => array_column($old, 'id')]);
            }
        });
    }

    private static function noterComparaison(array $f, string $numero, string $resultat): void
    {
        global $DB;
        $row = $DB->request(['FROM' => self::table(), 'WHERE' => ['fiches_id' => $f['id'], 'numero' => $numero]])->current();
        if ($row !== null && $row['comparaison'] !== $resultat) {
            $DB->update(self::table(), ['comparaison' => $resultat], ['id' => $row['id']]);
            PluginControledepartHistorique::ajouter(['fiches_id' => $f['id'], 'lots_id' => $f['plugin_controledepart_lots_id'], 'tickets_id' => $f['tickets_id']],
                'bon', $numero . ' : ' . self::comparaisons()[$resultat][0]);
        }
    }

    /**
     * Compare un bon rattaché à une fiche, et garde le résultat.
     *
     * @param string $texte texte du PDF ; vide quand il n'est pas lisible
     */
    public static function verifier(int $fiches_id, string $brut, string $texte): string
    {
        return PluginControledepartMoteur::executer(static function () use ($fiches_id, $brut, $texte): string {
            $f      = PluginControledepartMoteur::fiche($fiches_id);
            $result = self::comparer($texte, (string) $f['code'], (bool) $f['numero_interne']);
            self::noterComparaison($f, self::numero($brut), $result);
            return $result;
        });
    }

    // ---- Rattachement ------------------------------------------------------------------------------------------------

    /** @param int[] $ids */
    public static function rattacher(array $ids, string $brut, int $surveys_id = 0): void
    {
        $number = self::numero($brut);
        if ($number === '' || mb_strlen($number) > 255) {
            throw new PluginControledepartRefus(__('Indiquer le numéro du bon de livraison.', 'controledepart'));
        }
        PluginControledepartMoteur::executer(static function () use ($ids, $number, $surveys_id): void {
            foreach (array_unique(array_map('intval', $ids)) as $id) {
                self::relier(PluginControledepartMoteur::fiche($id), $number, $surveys_id);
            }
        });
    }

    /**
     * @param bool $auto   le lien vient de la lecture du bon ; fait par une personne, il reste même si le bon ne dit rien
     * @param bool $silent le PC n'est pas rattaché : l'historique ne le dit pas
     */
    private static function relier(array $f, string $number, int $surveys_id, bool $auto = false, bool $silent = false): void
    {
        global $DB;

        $row = $DB->request(['FROM' => self::table(), 'WHERE' => ['fiches_id' => $f['id'], 'numero' => $number]])->current();
        if ($row === null) {
            $DB->insert(self::table(), ['fiches_id' => $f['id'], 'numero' => $number, 'surveys_id' => $surveys_id, 'auto' => (int) $auto, 'date_creation' => date('Y-m-d H:i:s')]);
        } else {
            $values = array_filter(['surveys_id' => $surveys_id]) + ($auto ? [] : ['auto' => 0]);
            if (array_intersect_key($row, $values) != $values) {
                $DB->update(self::table(), $values, ['id' => $row['id']]);
            }
        }
        if (!$silent && ($row === null || (!$auto && $row['auto'] && !self::porte($row)))) {
            PluginControledepartHistorique::ajouter(['fiches_id' => $f['id'], 'lots_id' => $f['plugin_controledepart_lots_id'], 'tickets_id' => $f['tickets_id']],
                'bon', sprintf(__('Bon %s rattaché', 'controledepart'), $number));
        }
    }

    public static function detacher(int $id): void
    {
        PluginControledepartMoteur::executer(static function () use ($id): void {
            global $DB;
            $row = $DB->request(['FROM' => self::table(), 'WHERE' => ['id' => $id]])->current();
            if ($row !== null) {
                $f = PluginControledepartMoteur::fiche((int) $row['fiches_id']);
                $DB->delete(self::table(), ['id' => $id]);
                PluginControledepartHistorique::ajouter(['fiches_id' => $f['id'], 'lots_id' => $f['plugin_controledepart_lots_id'], 'tickets_id' => $f['tickets_id']],
                    'bon', sprintf(__('Bon %s retiré', 'controledepart'), $row['numero']));
            }
        });
    }

    public static function fiche(int $id): int
    {
        global $DB;
        return (int) ($DB->request(['SELECT' => 'fiches_id', 'FROM' => self::table(), 'WHERE' => ['id' => $id]])->current()['fiches_id'] ?? 0);
    }
}
