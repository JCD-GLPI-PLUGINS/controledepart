<?php

use Glpi\Search\DefaultSearchRequestInterface;

if (!defined('GLPI_ROOT')) {
    die("Sorry. You can't access this file directly");
}

/**
 * « À vérifier » : une ligne par demande, un PC seul ou un lot. Liste native sur une vue de la base, en lecture seule.
 */
class PluginControledepartAverifier extends CommonDBTM implements DefaultSearchRequestInterface
{
    public static string $rightname = 'plugin_controledepart';

    public static function getTypeName($nb = 0)
    {
        return __('À vérifier', 'controledepart');
    }

    public static function getMenuName($nb = 0)
    {
        return self::getTypeName();
    }

    public static function getIcon()
    {
        return 'ti ti-eye-check';
    }

    public static function canView(): bool
    {
        return PluginControledepartPassage::canView();
    }

    public static function canCreate(): bool
    {
        return false;
    }

    public static function canUpdate(): bool
    {
        return false;
    }

    public static function canDelete(): bool
    {
        return false;
    }

    public static function canPurge(): bool
    {
        return false;
    }

    public function getForbiddenStandardMassiveAction()
    {
        return array_merge(parent::getForbiddenStandardMassiveAction(), ['update', 'delete', 'purge', 'restore', 'clone', 'amend_comment', 'add_transfer_list', 'create_template']);
    }

    /** Le plus ancien en premier. */
    public static function getDefaultSearchRequest(): array
    {
        return ['sort' => [15], 'order' => ['ASC']];
    }

    public static function ensureDefaultDisplay(): void
    {
        PluginControledepartPassage::poserColonnes(self::class, [3, 82, 4, 7, 5, 27, 15]);
    }

    public function rawSearchOptions()
    {
        $table = self::getTable();
        $own   = static fn(int $id, string $field, string $name, string $type, array $more = []): array
            => $more + ['id' => $id, 'table' => $table, 'field' => $field, 'name' => $name, 'datatype' => $type, 'massiveaction' => false];
        $list  = ['searchtype' => ['equals', 'notequals']];

        return [
            ['id' => 'common', 'name' => self::getTypeName()],
            $own(1, 'name', __('PC ou lot', 'controledepart'), 'specific', ['searchtype' => ['contains', 'notcontains'], 'additionalfields' => ['id', 'plugin_controledepart_lots_id', 'nb']]),
            $own(3, 'nb', __('Nombre de PC', 'controledepart'), 'number'),
            $own(4, 'origine', __('Neuf ou SAV', 'controledepart'), 'specific', $list),
            $own(5, 'modele', __('Modèle', 'controledepart'), 'string'),
            $own(6, 'marque', __('Marque', 'controledepart'), 'string'),
            $own(7, 'type_appareil', __("Type d'appareil", 'controledepart'), 'specific', $list),
            $own(9, 'commande', __('Bon de commande', 'controledepart'), 'string'),
            $own(10, 'tickets_id', __('Ticket'), 'specific', ['searchtype' => ['equals', 'notequals', 'contains']]),
            ['id' => 11, 'table' => 'glpi_users', 'field' => 'name', 'linkfield' => 'users_id_tech', 'name' => __('Technicien', 'controledepart'), 'datatype' => 'dropdown',
             'searchtype' => ['equals', 'notequals'], 'nodisplay' => true, 'massiveaction' => false],
            $own(15, 'date_demande', __('En attente depuis', 'controledepart'), 'datetime'),
            $own(27, 'tech_nom', __('Préparé par', 'controledepart'), 'string'),
            ['id' => 80, 'table' => 'glpi_entities', 'field' => 'completename', 'name' => Entity::getTypeName(1), 'datatype' => 'dropdown', 'massiveaction' => false],
            $own(82, 'entities_id', __('Client', 'controledepart'), 'specific', ['nosearch' => true, 'nosort' => true, 'additionalfields' => ['client_connu']]),
        ];
    }

    /**
     * Filtres « Technicien » et « Type d'appareil » : vrais dès qu'un des PC du lot répond (appelé par le crochet addWhere).
     */
    public static function condition(int $option, string $searchtype, string $value): string
    {
        global $DB;

        $field = [7 => 'type_appareil', 11 => 'users_id_tech'][$option] ?? null;
        if ($field === null || !in_array($searchtype, ['equals', 'notequals'], true)) {
            return '';
        }
        if ($field === 'users_id_tech') {
            $value = (string) (int) ($value === 'myself' ? Session::getLoginUserID() : $value);
        }
        $view  = self::getTable();
        $table = PluginControledepartPassage::getTable();
        return ($searchtype === 'notequals' ? 'NOT ' : '') . "EXISTS (SELECT 1 FROM `$table` AS `pc`
            WHERE `pc`.`statut` = 'a_verifier' AND `pc`.`niveau_applique` >= 3 AND `pc`.`$field` = " . $DB->quote($value) . "
              AND (`pc`.`id` = `$view`.`id` OR (`$view`.`plugin_controledepart_lots_id` > 0
                   AND `pc`.`plugin_controledepart_lots_id` = `$view`.`plugin_controledepart_lots_id`)))";
    }

    public static function getSpecificValueToDisplay($field, $values, array $options = [])
    {
        if ($field === 'type_appareil') {
            $types = PluginControledepartListe::types();
            $value = (string) (is_array($values) ? ($values[$field] ?? '') : $values);
            return htmlescape(implode(', ', array_map(static fn(string $t): string => $types[$t] ?? $t, explode(',', $value))));
        }
        if ($field !== 'name' || !is_array($values)) {
            return PluginControledepartPassage::getSpecificValueToDisplay($field, $values, $options);
        }
        $lot = (int) ($values['plugin_controledepart_lots_id'] ?? 0);
        $url = $lot > 0 && (int) $values['nb'] > 1
            ? PluginControledepartLot::getFormURLWithID($lot)
            : PluginControledepartPassage::getFormURLWithID((int) ($values['id'] ?? 0));
        return '<a href="' . htmlescape($url) . '"><i class="ti ' . ($lot > 0 && (int) $values['nb'] > 1 ? 'ti-packages' : 'ti-device-laptop')
            . ' me-1" aria-hidden="true"></i>' . htmlescape((string) $values['name']) . '</a>';
    }

    public static function getSpecificValueToSelect($field, $name = '', $values = '', array $options = [])
    {
        return PluginControledepartPassage::getSpecificValueToSelect($field, $name, $values, $options);
    }

    public static function getFormURL($full = true)
    {
        return PluginControledepartPassage::getFormURL($full);
    }
}
