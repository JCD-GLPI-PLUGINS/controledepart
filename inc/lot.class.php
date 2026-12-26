<?php

use Glpi\Application\View\TemplateRenderer;
use Glpi\Search\DefaultSearchRequestInterface;

if (!defined('GLPI_ROOT')) {
    die("Sorry. You can't access this file directly");
}

/** Lot : PC neufs du même client et du même bon de commande, PC d'un ticket de SAV, ou PC réunis à la main. */
class PluginControledepartLot extends CommonDBTM implements DefaultSearchRequestInterface
{
    public static string $rightname = 'plugin_controledepart';

    public bool $dohistory = false;

    public static function getTypeName($nb = 0)
    {
        return _n('Lot', 'Lots', $nb, 'controledepart');
    }

    public static function getMenuName($nb = 0)
    {
        return self::getTypeName(Session::getPluralNumber());
    }

    public static function getIcon()
    {
        return 'ti ti-packages';
    }

    public static function canView(): bool
    {
        return PluginControledepartPassage::canView();
    }

    /** Un lot se crée tout seul, ou par « Regrouper dans un lot » dans la liste des contrôles. */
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

    public function prepareInputForAdd($input)
    {
        return false;
    }

    /** Muet : à la suppression d'un client, GLPI passe ici pour chaque lot et le plugin s'en occupe juste après. */
    public function prepareInputForUpdate($input)
    {
        return false;
    }

    public function getForbiddenStandardMassiveAction()
    {
        return array_merge(parent::getForbiddenStandardMassiveAction(), ['update', 'delete', 'purge', 'restore', 'clone', 'amend_comment', 'add_transfer_list', 'create_template']);
    }

    /** @return array<string,string> */
    public static function genres(): array
    {
        return [
            'neuf'   => __('Bon de commande', 'controledepart'),
            'sav'    => __('Ticket'),
            'manuel' => __('Regroupé à la main', 'controledepart'),
        ];
    }

    public static function getDefaultSearchRequest(): array
    {
        return ['criteria' => [['field' => 4, 'searchtype' => 'notequals', 'value' => 'sav']], 'sort' => [19], 'order' => ['DESC']];
    }

    public static function ensureDefaultDisplay(): void
    {
        PluginControledepartPassage::poserColonnes(self::class, [82, 4, 5, 6, 19]);
    }

    public function rawSearchOptions()
    {
        $table = self::getTable();
        $own   = static fn(int $id, string $field, string $name, string $type, array $more = []): array
            => $more + ['id' => $id, 'table' => $table, 'field' => $field, 'name' => $name, 'datatype' => $type, 'massiveaction' => false];

        return [
            ['id' => 'common', 'name' => self::getTypeName(1)],
            $own(1, 'name', __('Name'), 'itemlink'),
            $own(2, 'id', __('ID'), 'number'),
            $own(4, 'genre', __('Réuni par', 'controledepart'), 'specific', ['searchtype' => ['equals', 'notequals']]),
            $own(5, 'quantite', __('PC attendus', 'controledepart'), 'number'),
            $own(6, 'termine', __('Lot terminé', 'controledepart'), 'bool'),
            $own(9, 'commande', __('Bon de commande', 'controledepart'), 'string'),
            $own(10, 'tickets_id', __('Ticket'), 'specific', ['searchtype' => ['equals', 'notequals', 'contains']]),
            $own(19, 'date_mod', __('Last update'), 'datetime'),
            $own(121, 'date_creation', __('Creation date'), 'datetime'),
            ['id' => 80, 'table' => 'glpi_entities', 'field' => 'completename', 'name' => Entity::getTypeName(1), 'datatype' => 'dropdown', 'massiveaction' => false],
            $own(82, 'entities_id', __('Client', 'controledepart'), 'specific', ['nosearch' => true, 'nosort' => true, 'additionalfields' => ['client_connu']]),
        ];
    }

    public static function getSpecificValueToDisplay($field, $values, array $options = [])
    {
        $values = is_array($values) ? $values : [$field => $values];
        if ($field === 'genre') {
            return htmlescape(self::genres()[$values['genre'] ?? ''] ?? '');
        }
        return PluginControledepartPassage::getSpecificValueToDisplay($field, $values, $options);
    }

    public static function getSpecificValueToSelect($field, $name = '', $values = '', array $options = [])
    {
        if ($field === 'genre') {
            return Dropdown::showFromArray($name, self::genres(), ['value' => is_array($values) ? ($values['genre'] ?? '') : $values, 'display' => false]);
        }
        return parent::getSpecificValueToSelect($field, $name, $values, $options);
    }

    public function defineTabs($options = [])
    {
        $tabs = [];
        $this->addDefaultFormTab($tabs);
        $this->addStandardTab(PluginControledepartHistorique::class, $tabs, $options);
        return $tabs;
    }

    public function showForm($ID, array $options = [])
    {
        if (!$this->can($ID, READ)) {
            return false;
        }
        TemplateRenderer::getInstance()->display('@controledepart/lot.html.twig', PluginControledepartEcran::lot($this->fields));
        return true;
    }
}
