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
    public const MAX = 100;

    /** Numéros plus courts : trouvés seulement d'un seul tenant, sinon des chiffres voisins feraient illusion. */
    private const COUPABLE = 6;

    private static function table(): string
    {
        return PluginControledepartSchema::PREFIX . 'bons';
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
            foreach ($DB->request(['SELECT' => 'fiches_id', 'DISTINCT' => true, 'FROM' => self::table(), 'WHERE' => ['numero' => $number], 'ORDER' => 'fiches_id']) as $row) {
                $ids[] = (int) $row['fiches_id'];
            }
        }
        return $ids;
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
     */
    public static function comparer(string $texte, string $code, bool $interne = false): string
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
        return self::numerosAnnonces($text) === [] ? 'non_verifiable' : 'different';
    }

    /** @return string[] numéros que le bon annonce comme des numéros de série */
    private static function numerosAnnonces(string $text): array
    {
        $label = '(?:N(?:UM[EÉ]RO|[°ºO.]+)S?\s?(?:DE\s)?S[EÉ]RIES?|S\s?\/\s?N|SERIAL(?:\sN(?:UMBER|[°ºO.]+))?|\bSN(?=\s?[:#]))';
        $found = [];
        if (preg_match_all('/' . $label . '\s?[:#.\-]*\s?((?:[A-Z0-9][A-Z0-9\-]{4,}[ ,;\/]*)+)/u', $text, $matches)) {
            foreach ($matches[1] as $list) {
                foreach (preg_split('/[ ,;\/]+/', $list, -1, PREG_SPLIT_NO_EMPTY) as $word) {
                    // Un numéro de série a au moins un chiffre ; un mot du bon, non.
                    if (preg_match('/\d/', $word) === 1) {
                        $found[] = $word;
                    }
                }
            }
        }
        return array_values(array_unique($found));
    }

    /**
     * Compare un bon rattaché à une fiche, et garde le résultat.
     *
     * @param string $texte texte du PDF ; vide quand il n'est pas lisible
     */
    public static function verifier(int $fiches_id, string $brut, string $texte): string
    {
        return PluginControledepartMoteur::executer(static function () use ($fiches_id, $brut, $texte): string {
            global $DB;

            $f      = PluginControledepartMoteur::fiche($fiches_id);
            $number = self::numero($brut);
            $result = self::comparer($texte, (string) $f['code'], (bool) $f['numero_interne']);
            $row    = $DB->request(['FROM' => self::table(), 'WHERE' => ['fiches_id' => $fiches_id, 'numero' => $number]])->current();
            if ($row !== null && $row['comparaison'] !== $result) {
                $DB->update(self::table(), ['comparaison' => $result], ['id' => $row['id']]);
                PluginControledepartHistorique::ajouter(['fiches_id' => $f['id'], 'lots_id' => $f['plugin_controledepart_lots_id'], 'tickets_id' => $f['tickets_id']],
                    'bon', $number . ' : ' . self::comparaisons()[$result][0]);
            }
            return $result;
        });
    }

    // ---- Rattachement ------------------------------------------------------------------------------------------------

    /** @param int[] $ids */
    public static function rattacher(array $ids, string $brut, int $surveys_id = 0): void
    {
        $number = self::numero($brut);
        if ($number === '' || mb_strlen($number) > self::MAX) {
            throw new PluginControledepartRefus(sprintf(__('Indiquer le numéro du bon de livraison (%d caractères au plus).', 'controledepart'), self::MAX));
        }
        PluginControledepartMoteur::executer(static function () use ($ids, $number, $surveys_id): void {
            global $DB;
            foreach (array_unique(array_map('intval', $ids)) as $id) {
                $f   = PluginControledepartMoteur::fiche($id);
                $row = $DB->request(['FROM' => self::table(), 'WHERE' => ['fiches_id' => $id, 'numero' => $number]])->current();
                if ($row === null) {
                    $DB->insert(self::table(), ['fiches_id' => $id, 'numero' => $number, 'surveys_id' => $surveys_id, 'date_creation' => date('Y-m-d H:i:s')]);
                    PluginControledepartHistorique::ajouter(['fiches_id' => $id, 'lots_id' => $f['plugin_controledepart_lots_id'], 'tickets_id' => $f['tickets_id']],
                        'bon', sprintf(__('Bon %s rattaché', 'controledepart'), $number));
                } elseif ($surveys_id > 0 && (int) $row['surveys_id'] !== $surveys_id) {
                    $DB->update(self::table(), ['surveys_id' => $surveys_id], ['id' => $row['id']]);
                }
            }
        });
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
