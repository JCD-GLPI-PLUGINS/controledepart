<?php

if (!defined('GLPI_ROOT')) {
    die("Sorry. You can't access this file directly");
}

/**
 * Suivi. Chaque nombre ouvre la liste native qui le compose : filtres et exports sont ceux de GLPI. Les refus par
 * technicien ne sont montrés qu'aux responsables.
 */
class PluginControledepartSuivi extends CommonGLPI
{
    public static $rightname = 'plugin_controledepart_suivi';

    public const PERIODES = [7, 30, 90, 365];

    public static function getTypeName($nb = 0)
    {
        return __('Suivi', 'controledepart');
    }

    public static function getIcon()
    {
        return 'ti ti-chart-bar';
    }

    public static function canView(): bool
    {
        return Session::getCurrentInterface() === 'central' && (Session::haveRight(self::$rightname, READ) || PluginControledepartResponsable::est());
    }

    public static function url(): string
    {
        return '/plugins/controledepart/front/suivi.php';
    }

    /** Les listes ne montrent que ce que la personne a le droit de voir : sans ce droit, pas de lien. */
    private static function lien(string $class, array $criteria): string
    {
        return PluginControledepartPassage::canView()
            ? $class::getSearchURL() . '?' . Toolbox::append_params(['reset' => 'reset', 'criteria' => $criteria], '&')
            : '';
    }

    /** @return array<string,mixed> */
    public static function donnees(int $days): array
    {
        global $DB;

        $table = PluginControledepartPassage::getTable();
        $since = date('Y-m-d 00:00:00', strtotime("-$days days"));
        $where = [["$table.date_creation" => ['>=', $since]]] + getEntitiesRestrictCriteria($table);
        $date  = ['link' => 'AND', 'field' => 121, 'searchtype' => 'morethan', 'value' => "-{$days}DAY"];
        $flag  = static fn(int $field, $value, string $type = 'equals'): array => ['link' => 'AND', 'field' => $field, 'searchtype' => $type, 'value' => $value];
        // La liste des PC refusés donne les noms : elle est aux responsables. Les autres ont le nombre.
        $boss  = PluginControledepartResponsable::est();

        $cards = [[
            'nom'    => __('En attente maintenant', 'controledepart'),
            'nombre' => countElementsInTable($table, ['statut' => 'a_verifier', 'niveau_applique' => ['>=', 3]] + getEntitiesRestrictCriteria($table)),
            'icone'  => 'ti-eye-check',
            'lien'   => self::lien(PluginControledepartAverifier::class, []),
            'bulle'  => __('PC qui attendent un responsable, quelle que soit la période.', 'controledepart'),
        ]];
        foreach ([
            [__('Contrôlés', 'controledepart'), 'ti-list-check', ['NOT' => ['date_controle' => null]], [$flag(14, 'NULL', 'notcontains')], __('Au moins un contrôle terminé.', 'controledepart')],
            [__('Refusés au moins une fois', 'controledepart'), 'ti-circle-x', ['nb_refus' => ['>', 0]], $boss ? [$flag(17, '>0', 'contains')] : null, ''],
            [__('Auto-validés', 'controledepart'), 'ti-user-check', ['auto_valide' => 1], [$flag(21, 1)], __('Validés par le responsable qui les a préparés.', 'controledepart')],
            [__('Départs forcés', 'controledepart'), 'ti-alert-triangle', ['est_force' => 1], [$flag(22, 1)], ''],
            [__('Auraient été bloqués', 'controledepart'), 'ti-lock-question', ['aurait_bloque' => 1], [$flag(23, 1)], __('Partis ou résolus sans validation au niveau 3. Au niveau 4, ils auraient été arrêtés.', 'controledepart')],
            [__('Départs non contrôlés', 'controledepart'), 'ti-alert-octagon', ['depart_non_controle' => 1], [$flag(24, 1)], __('Partis sans validation au niveau 4 : signature hors ligne, colis déjà remis…', 'controledepart')],
        ] as [$name, $icon, $criteria, $search, $help]) {
            $cards[] = ['nom' => $name, 'icone' => $icon, 'nombre' => countElementsInTable($table, [$criteria, ...array_values(array_filter([$where]))]),
                        'lien' => $search === null ? '' : self::lien(PluginControledepartPassage::class, [$date, ...$search]), 'bulle' => $help];
        }

        // Temps d'attente d'un responsable, sans les PC validés par la personne qui les a préparés.
        $delay = $DB->request([
            'SELECT' => [new \Glpi\DBAL\QueryExpression("AVG(TIMESTAMPDIFF(SECOND, `$table`.`date_demande`, `$table`.`date_valide`))", 'delai')],
            'FROM'   => $table,
            'WHERE'  => ['auto_valide' => 0, 'est_force' => 0, 'NOT' => ['date_valide' => null, 'date_demande' => null], $where],
        ])->current()['delai'] ?? null;

        $faults = iterator_to_array($DB->request([
            'SELECT'     => ['r.libelle', new \Glpi\DBAL\QueryExpression('COUNT(DISTINCT `c`.`fiches_id`)', 'nombre')],
            'FROM'       => PluginControledepartSchema::PREFIX . 'reponses AS r',
            'INNER JOIN' => [
                PluginControledepartSchema::PREFIX . 'controles AS c' => ['ON' => ['c' => 'id', 'r' => 'controles_id']],
                $table                                                => ['ON' => [$table => 'id', 'c' => 'fiches_id']],
            ],
            'WHERE'      => ['r.reponse' => 'defaut', $where],
            'GROUPBY'    => 'r.libelle',
            'ORDER'      => ['nombre DESC', 'r.libelle'],
            'LIMIT'      => 10,
        ]), false);
        foreach ($faults as &$fault) {
            $fault['lien'] = $boss ? self::lien(PluginControledepartPassage::class, [$date, $flag(29, '^' . $fault['libelle'] . '$', 'contains')]) : '';
        }
        unset($fault);

        $people = [];
        if ($boss) {
            foreach ($DB->request([
                'SELECT'  => ['users_id_tech', new \Glpi\DBAL\QueryExpression('COUNT(*)', 'total'), new \Glpi\DBAL\QueryExpression('SUM(`nb_refus` > 0)', 'refuses')],
                'FROM'    => $table,
                'WHERE'   => ['users_id_tech' => ['>', 0], $where],
                'GROUPBY' => 'users_id_tech',
                'HAVING'  => ['refuses' => ['>', 0]],
            ]) as $row) {
                $people[] = ['nom' => getUserName((int) $row['users_id_tech']), 'total' => (int) $row['total'], 'refuses' => (int) $row['refuses'],
                             'lien' => self::lien(PluginControledepartPassage::class, [$date, $flag(17, '>0', 'contains'), $flag(11, (int) $row['users_id_tech'])])];
            }
            // Par nom, jamais du « meilleur » au « moins bon ».
            usort($people, static fn(array $a, array $b): int => strcoll($a['nom'], $b['nom']));
        }

        return [
            'jours'       => $days,
            'periodes'    => self::PERIODES,
            'cartes'      => $cards,
            'delai'       => $delay === null ? '' : Html::timestampToString((int) round((float) $delay / 60) * 60, false),
            'delai_lien'  => $delay === null ? '' : self::lien(PluginControledepartPassage::class, [$date, $flag(13, 'NULL', 'notcontains'), $flag(21, 0), $flag(22, 0)]),
            'defauts'     => $faults,
            'techniciens' => $people,
            'responsable' => $boss,
        ];
    }
}
