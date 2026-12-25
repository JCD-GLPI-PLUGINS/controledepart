<?php

if (!defined('GLPI_ROOT')) {
    die("Sorry. You can't access this file directly");
}

/** Bons de livraison rattachés aux PC : à la main, ou par le plugin Gestion. Un PC peut en avoir plusieurs. */
class PluginControledepartBon
{
    public const MAX = 100;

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
