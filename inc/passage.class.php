<?php

use Glpi\Application\View\TemplateRenderer;
use Glpi\Search\DefaultSearchRequestInterface;

if (!defined('GLPI_ROOT')) {
    die("Sorry. You can't access this file directly");
}

/**
 * Une fiche par PC et par passage. Lecture et affichage seulement : tout changement passe par PluginControledepartMoteur,
 * y compris depuis l'API de GLPI et les actions de masse, qui n'ont donc aucun moyen de valider un PC.
 */
class PluginControledepartPassage extends CommonDBTM implements DefaultSearchRequestInterface
{
    public static string $rightname = 'plugin_controledepart';

    public bool $dohistory = false;

    /** Fiches en cours. Un numéro de série n'en a qu'une à la fois. */
    public const ACTIFS = ['en_preparation', 'controle', 'a_verifier', 'valide', 'refuse', 'force'];

    /** Contrôle terminé, parti ou non : ce qui compte pour « lot complet ». */
    public const CONTROLES = ['controle', 'a_verifier', 'valide', 'force', 'parti'];

    public const SORTIES = ['normal', 'rendu_en_etat', 'envoi_constructeur'];

    /** Clients proposés au plus quand il faut en compléter un. */
    private const PROPOSES = 3;

    private const COLONNES = [3, 82, 5, 9, 10, 27, 14, 12];

    public static function getTypeName($nb = 0)
    {
        return _n('Contrôle', 'Contrôles', $nb, 'controledepart');
    }

    public static function getMenuName($nb = 0)
    {
        return self::getTypeName(Session::getPluralNumber());
    }

    public static function getIcon()
    {
        return 'ti ti-device-laptop';
    }

    // ---- Droits -----------------------------------------------------------------------------------------------

    private static function central(): bool
    {
        return Session::getCurrentInterface() === 'central';
    }

    /** Un responsable voit les fiches de ses entités, même sans droit de profil : il doit pouvoir les valider. */
    public static function canView(): bool
    {
        return self::central() && (Session::haveRight(self::$rightname, READ) || PluginControledepartResponsable::est());
    }

    public static function canCreate(): bool
    {
        return self::central() && (Session::haveRight(self::$rightname, CREATE) || PluginControledepartResponsable::est());
    }

    /** Corriger le client, le bon de commande, le numéro ; ajouter une photo. */
    public static function canUpdate(): bool
    {
        return self::central() && (Session::haveRightsOr(self::$rightname, [CREATE, UPDATE]) || PluginControledepartResponsable::est());
    }

    public static function peutCorriger(): bool
    {
        return self::central() && (Session::haveRight(self::$rightname, UPDATE) || PluginControledepartResponsable::est());
    }

    public static function canDelete(): bool
    {
        return false;
    }

    public static function canPurge(): bool
    {
        return false;
    }

    /** Aucune écriture directe : ni API de GLPI, ni action de masse, ni autre plugin. */
    public function prepareInputForAdd($input)
    {
        Session::addMessageAfterRedirect(htmlescape(__('Une fiche se crée en faisant un contrôle, pas autrement.', 'controledepart')), false, ERROR);
        return false;
    }

    public function prepareInputForUpdate($input)
    {
        // Suppression d'un client : GLPI passe ici pour chaque fiche, le plugin s'en occupe juste après.
        if (empty($input['_skip_locks'])) {
            Session::addMessageAfterRedirect(htmlescape(__('Une fiche se modifie avec ses propres boutons, pas autrement.', 'controledepart')), false, ERROR);
        }
        return false;
    }

    public function getForbiddenStandardMassiveAction()
    {
        return array_merge(parent::getForbiddenStandardMassiveAction(), ['update', 'delete', 'purge', 'restore', 'clone', 'amend_comment', 'add_transfer_list', 'create_template']);
    }

    public function getSpecificMassiveActions($checkitem = null)
    {
        $actions = parent::getSpecificMassiveActions($checkitem);
        if (self::canCreate()) {
            $actions[self::class . MassiveAction::CLASS_ACTION_SEPARATOR . 'regrouper'] = '<i class="ti ti-packages"></i>' . htmlescape(__('Regrouper dans un lot', 'controledepart'));
        }
        return $actions;
    }

    public static function showMassiveActionsSubForm(MassiveAction $ma)
    {
        if ($ma->getAction() === 'regrouper') {
            echo '<label class="form-label" for="cd_lot_nom">' . htmlescape(__('Nom du lot (facultatif)', 'controledepart')) . '</label>';
            echo '<input type="text" class="form-control mb-2" id="cd_lot_nom" name="lot_nom" maxlength="255">';
            echo Html::submit(__('Regrouper', 'controledepart'), ['name' => 'massiveaction', 'class' => 'btn btn-primary']);
            return true;
        }
        return parent::showMassiveActionsSubForm($ma);
    }

    public static function processMassiveActionsForOneItemtype(MassiveAction $ma, CommonDBTM $item, array $ids)
    {
        if ($ma->getAction() !== 'regrouper') {
            parent::processMassiveActionsForOneItemtype($ma, $item, $ids);
            return;
        }
        $ids = array_map('intval', array_values($ids));
        foreach ($ids as $id) {
            if (!self::canCreate() || !$item->can($id, READ)) {
                $ma->itemDone($item->getType(), $ids, MassiveAction::ACTION_NORIGHT);
                $ma->addMessage($item->getErrorMessage(ERROR_RIGHT));
                return;
            }
        }
        try {
            PluginControledepartMoteur::regrouper($ids, (string) ($ma->getInput()['lot_nom'] ?? ''));
            $ma->itemDone($item->getType(), $ids, MassiveAction::ACTION_OK);
        } catch (PluginControledepartRefus $e) {
            $ma->itemDone($item->getType(), $ids, MassiveAction::ACTION_KO);
            $ma->addMessage(htmlescape($e->getMessage()));
        }
    }

    // ---- Libellés -----------------------------------------------------------------------------------------------

    /** @return array<string,string> */
    public static function statuts(): array
    {
        return array_map(static fn(array $s): string => $s[0], self::statutsComplets());
    }

    /** @return array<string,array{0:string,1:string,2:string}> état => [libellé, icône, couleur] */
    private static function statutsComplets(): array
    {
        return [
            'en_preparation' => [__('En préparation', 'controledepart'), 'ti-tool', 'secondary'],
            'controle'       => [__('Contrôlé', 'controledepart'), 'ti-list-check', 'azure'],
            'a_verifier'     => [__('À vérifier', 'controledepart'), 'ti-eye-check', 'yellow'],
            'valide'         => [__('Validé', 'controledepart'), 'ti-circle-check', 'green'],
            'refuse'         => [__('Refusé', 'controledepart'), 'ti-circle-x', 'red'],
            'force'          => [__('Départ forcé', 'controledepart'), 'ti-alert-triangle', 'orange'],
            'parti'          => [__('Parti', 'controledepart'), 'ti-truck-delivery', 'blue'],
            'clos'           => [__('Fermé', 'controledepart'), 'ti-archive', 'secondary'],
        ];
    }

    /** État : une icône et un texte, la couleur en plus. */
    public static function badge(string $statut, bool $auto = false): string
    {
        [$label, $icon, $color] = self::statutsComplets()[$statut] ?? [$statut, 'ti-point', 'secondary'];
        return '<span class="badge bg-' . $color . '-lt"><i class="ti ' . $icon . ' me-1" aria-hidden="true"></i>' . htmlescape($label)
            . ($auto && $statut === 'valide' ? ' ' . htmlescape(__('(auto-validé)', 'controledepart')) : '') . '</span>';
    }

    /** @return array<string,string> */
    public static function origines(): array
    {
        return ['neuf' => __('Neuf', 'controledepart'), 'sav' => __('SAV', 'controledepart')];
    }

    /** @return array<string,string> */
    public static function sorties(): array
    {
        return [
            'normal'             => __('Départ normal', 'controledepart'),
            'rendu_en_etat'      => __("Rendu en l'état", 'controledepart'),
            'envoi_constructeur' => __('Envoi chez le constructeur', 'controledepart'),
        ];
    }

    /** @return array<int,string> */
    public static function niveaux(): array
    {
        return [
            1 => __('1. Rapport seul', 'controledepart'),
            2 => __('2. Rapport et liste', 'controledepart'),
            3 => __('3. Validation', 'controledepart'),
            4 => __('4. Validation et blocage', 'controledepart'),
        ];
    }

    // ---- Client et matériel ---------------------------------------------------------------------------------------

    /** Où ranger un PC dont le client n'est pas connu. */
    public static function entiteParDefaut(): int
    {
        $id = (int) PluginControledepartConfig::get('entite_defaut');
        return $id > 0 && countElementsInTable('glpi_entities', ['id' => $id]) > 0 ? $id : 0;
    }

    /** Nom du client d'une fiche ou d'un lot, ou ce qui a été reçu quand il reste à compléter. */
    public static function client(array $row): string
    {
        if ($row['client_connu'] ?? 1) {
            return PluginControledepartConfig::client((int) $row['entities_id']);
        }
        $hint = trim(($row['client_code'] ?? '') . ' ' . ($row['client_nom'] ?? ''));
        return __('Client à compléter', 'controledepart') . ($hint !== '' ? " ($hint)" : '');
    }

    /**
     * Clients de GLPI qui ressemblent au code et au nom reçus d'un outil relié, les plus proches d'abord. Ils sont proposés à
     * la personne, jamais choisis à sa place ; seulement ceux qu'elle voit.
     *
     * @return array<int,string> entité => nom
     */
    public static function proposerClients(string $code, string $nom): array
    {
        global $DB;

        // Une seule table de conversion pour toutes les entités : en créer une par nom coûte des secondes.
        $latin = Transliterator::create('Any-Latin; Latin-ASCII; Lower()');
        $plain = static fn($text): string => trim((string) preg_replace('/[^a-z0-9]+/', ' ', (string) $latin->transliterate((string) $text)));
        $code  = $plain($code);
        $nom   = $plain($nom);
        if ($code === '' && $nom === '') {
            return [];
        }
        $within = static fn(string $long, string $short): bool => strlen($short) >= 4 && str_contains(" $long ", " $short ");
        // Le client s'affiche peut-être par sa description : l'outil envoie alors ce nom-là.
        $fields = PluginControledepartConfig::get('libelle_client') === 'name' ? ['name'] : ['name', 'comment'];
        $found  = [];
        foreach ($DB->request(['SELECT' => ['id', 'name', 'comment', 'completename', 'registration_number', 'tag'], 'FROM' => 'glpi_entities', 'WHERE' => getEntitiesRestrictCriteria('glpi_entities', 'id')]) as $row) {
            $best = [0, 0.0];
            foreach ($fields as $field) {
                $name  = $plain($field === 'comment' ? strip_tags((string) $row[$field]) : $row[$field]);
                $score = match (true) {
                    $code !== '' && in_array($code, [$plain($row['registration_number']), $plain($row['tag']), $name], true) => 4,
                    $nom !== '' && $nom === $name                        => 3,
                    $code !== '' && str_contains(" $name ", " $code ")   => 2,
                    $within($name, $nom) || $within($nom, $name)         => 1,
                    default                                              => 0,
                };
                // À égalité, le nom le plus proche en longueur : il a le plus de mots en commun.
                $best = max($best, [$score, $score === 0 ? 0.0 : min(strlen($name), strlen($nom)) / max(1, strlen($name), strlen($nom))]);
            }
            if ($best[0] > 0) {
                $found[(int) $row['id']] = [-$best[0], -$best[1], $row['completename']];
            }
        }
        asort($found);
        $found = array_slice($found, 0, self::PROPOSES, true);
        $names = array_map(PluginControledepartConfig::client(...), array_combine(array_keys($found), array_keys($found)));
        $twins = array_count_values($names);
        foreach ($names as $id => $name) {
            // Même nom chez deux clients : seul leur chemin les distingue.
            $names[$id] = $twins[$name] > 1 ? (string) $found[$id][2] : $name;
        }
        return $names;
    }

    /**
     * Matériel de GLPI qui porte ce numéro de série. Rien si plusieurs le portent : aucun n'est choisi au hasard. Rien non
     * plus si la personne connectée n'a pas le droit de le voir : il est peut-être à un autre client.
     *
     * @return array{itemtype:string,items_id:int,marque:string,modele:string,type:string}|null
     */
    public static function materielConnu(string $code): ?array
    {
        global $DB;

        if (PluginControledepartCode::estBidon($code)) {
            return null;
        }
        foreach ([Computer::class, Monitor::class, Printer::class, Peripheral::class] as $itemtype) {
            $table = $itemtype::getTable();
            $rows  = $DB->request(['FROM' => $table, 'WHERE' => ['serial' => $code, 'is_deleted' => 0, 'is_template' => 0], 'LIMIT' => 2]);
            if (count($rows) === 0) {
                continue;
            }
            if (count($rows) > 1) {
                return null;
            }
            $row  = $rows->current();
            if ((int) Session::getLoginUserID() > 0 && !(new $itemtype())->can((int) $row['id'], READ)) {
                return null;
            }
            $base = strtolower($itemtype);
            $name = static fn(string $t, int $id): string => $id > 0
                ? (string) ($DB->request(['SELECT' => 'name', 'FROM' => $t, 'WHERE' => ['id' => $id]])->current()['name'] ?? '')
                : '';
            $kind = $itemtype === Computer::class ? mb_strtolower($name('glpi_computertypes', (int) $row['computertypes_id'])) : '';
            return [
                'itemtype' => $itemtype,
                'items_id' => (int) $row['id'],
                'marque'   => $name('glpi_manufacturers', (int) $row['manufacturers_id']),
                'modele'   => $name("glpi_{$base}models", (int) $row["{$base}models_id"]),
                'type'     => match (true) {
                    $itemtype !== Computer::class                                                              => 'autre',
                    preg_match('/all.?in.?one|tout.?en.?un|\baio\b/', $kind) === 1                              => 'tout_en_un',
                    preg_match('/portable|laptop|notebook|convertible|detachable|tablet/', $kind) === 1         => 'portable',
                    preg_match('/fixe|desktop|tower|tour|mini|bureau|space.?saving|low.?profile/', $kind) === 1 => 'fixe',
                    default                                                                                     => '',
                },
            ];
        }
        return null;
    }

    // ---- Liste native ---------------------------------------------------------------------------------------------

    public static function getDefaultSearchRequest(): array
    {
        return ['criteria' => [['field' => 3, 'searchtype' => 'equals', 'value' => 'actives']], 'sort' => [19], 'order' => ['DESC']];
    }

    /** Colonnes de départ de la liste. Une préférence déjà choisie n'est pas touchée. */
    public static function ensureDefaultDisplay(): void
    {
        self::poserColonnes(self::class, self::COLONNES);
    }

    /** @param int[] $columns */
    public static function poserColonnes(string $itemtype, array $columns): void
    {
        global $DB;

        if (countElementsInTable(DisplayPreference::getTable(), ['itemtype' => $itemtype, 'users_id' => 0]) > 0) {
            return;
        }
        foreach ($columns as $i => $num) {
            $DB->insert(DisplayPreference::getTable(), ['itemtype' => $itemtype, 'num' => $num, 'rank' => $i + 1, 'users_id' => 0, 'interface' => 'central']);
        }
    }

    public function rawSearchOptions()
    {
        $table = self::getTable();
        $own   = static fn(int $id, string $field, string $name, string $type, array $more = []): array
            => $more + ['id' => $id, 'table' => $table, 'field' => $field, 'name' => $name, 'datatype' => $type, 'massiveaction' => false];
        $list  = ['searchtype' => ['equals', 'notequals']];
        $pre   = PluginControledepartSchema::PREFIX;
        // Refus et défauts : avec la colonne « Technicien », ils compareraient les personnes. Pour les responsables seulement.
        $boss  = !PluginControledepartResponsable::est() ? [] : [
            $own(17, 'nb_refus', __('Nombre de refus', 'controledepart'), 'number'),
            $own(18, 'refus_motif', __('Motif du refus', 'controledepart'), 'string'),
            ['id' => 29, 'table' => $pre . 'reponses', 'field' => 'libelle', 'name' => __('Défaut relevé', 'controledepart'), 'datatype' => 'string', 'forcegroupby' => true,
             // Les réponses n'ont pas de classe à elles : GLPI 12 s'arrête s'il ne sait pas laquelle prendre.
             'itemtype' => self::class, 'massiveaction' => false, 'joinparams' => [
                 'jointype'   => 'child',
                 'linkfield'  => 'controles_id',
                 'condition'  => ['NEWTABLE.reponse' => 'defaut'],
                 'beforejoin' => ['table' => $pre . 'controles', 'joinparams' => ['jointype' => 'child', 'linkfield' => 'fiches_id']],
             ]],
        ];

        return array_merge([
            ['id' => 'common', 'name' => self::getTypeName(1)],
            $own(1, 'name', __('Numéro de série', 'controledepart'), 'itemlink'),
            $own(2, 'id', __('ID'), 'number'),
            $own(3, 'statut', __('État', 'controledepart'), 'specific', $list + ['additionalfields' => ['auto_valide']]),
            $own(4, 'origine', __('Neuf ou SAV', 'controledepart'), 'specific', $list),
            $own(5, 'modele', __('Modèle', 'controledepart'), 'string'),
            $own(6, 'marque', __('Marque', 'controledepart'), 'string'),
            $own(7, 'type_appareil', __("Type d'appareil", 'controledepart'), 'specific', $list),
            $own(8, 'type_sortie', __('Type de sortie', 'controledepart'), 'specific', $list),
            $own(9, 'commande', __('Bon de commande', 'controledepart'), 'string'),
            $own(10, 'tickets_id', __('Ticket'), 'specific', ['searchtype' => ['equals', 'notequals', 'contains']]),
            ['id' => 11, 'table' => 'glpi_users', 'field' => 'name', 'linkfield' => 'users_id_tech', 'name' => __('Technicien', 'controledepart'), 'datatype' => 'dropdown', 'massiveaction' => false],
            $own(12, 'valide_par', __('Validé ou forcé par', 'controledepart'), 'string'),
            $own(13, 'date_valide', __('Validé le', 'controledepart'), 'datetime'),
            $own(14, 'date_controle', __('Contrôlé le', 'controledepart'), 'datetime'),
            $own(15, 'date_demande', __('Demandé le', 'controledepart'), 'datetime'),
            $own(16, 'date_sortie', __('Parti le', 'controledepart'), 'datetime'),
            $own(19, 'date_mod', __('Last update'), 'datetime'),
            $own(20, 'client_connu', __('Client connu', 'controledepart'), 'bool'),
            $own(21, 'auto_valide', __('Auto-validé', 'controledepart'), 'bool'),
            $own(22, 'est_force', __('Départ forcé', 'controledepart'), 'bool'),
            $own(23, 'aurait_bloque', __('Aurait été bloqué', 'controledepart'), 'bool'),
            $own(24, 'depart_non_controle', __('Départ non contrôlé', 'controledepart'), 'bool'),
            $own(25, 'pc_ouvert', __('PC ouvert', 'controledepart'), 'bool'),
            $own(26, 'niveau_applique', __('Niveau appliqué', 'controledepart'), 'number'),
            $own(27, 'tech_nom', __('Préparé par', 'controledepart'), 'string'),
            ['id' => 28, 'table' => PluginControledepartLot::getTable(), 'field' => 'name', 'name' => PluginControledepartLot::getTypeName(1), 'datatype' => 'itemlink',
             'itemlink_type' => PluginControledepartLot::class, 'massiveaction' => false],
            $own(121, 'date_creation', __('Creation date'), 'datetime'),
            ['id' => 80, 'table' => 'glpi_entities', 'field' => 'completename', 'name' => Entity::getTypeName(1), 'datatype' => 'dropdown', 'massiveaction' => false],
            $own(82, 'entities_id', __('Client', 'controledepart'), 'specific', ['nosearch' => true, 'nosort' => true, 'additionalfields' => ['client_connu', 'client_code', 'client_nom']]),
        ], $boss);
    }

    public static function getSpecificValueToDisplay($field, $values, array $options = [])
    {
        $values = is_array($values) ? $values : [$field => $values];
        $value  = (string) ($values[$field] ?? '');
        switch ($field) {
            case 'statut':
                return self::badge($value, (bool) ($values['auto_valide'] ?? false));
            case 'origine':
                return htmlescape(self::origines()[$value] ?? $value);
            case 'type_appareil':
                return htmlescape(PluginControledepartListe::types()[$value] ?? $value);
            case 'type_sortie':
                return htmlescape(self::sorties()[$value] ?? $value);
            case 'entities_id':
                return htmlescape(self::client($values));
            case 'tickets_id':
                // Pas de ticket : une espace insécable, sinon GLPI affiche le 0 de la base.
                return (int) $value > 0 ? '<a href="' . htmlescape(Ticket::getFormURLWithID((int) $value)) . '">' . (int) $value . '</a>' : "\u{00A0}";
        }
        return parent::getSpecificValueToDisplay($field, $values, $options);
    }

    public static function getSpecificValueToSelect($field, $name = '', $values = '', array $options = [])
    {
        $values = is_array($values) ? ($values[$field] ?? '') : $values;
        $choice = match ($field) {
            'statut'        => ['actives' => __('En cours (tous les états)', 'controledepart')] + self::statuts(),
            'origine'       => self::origines(),
            'type_appareil' => PluginControledepartListe::types(),
            'type_sortie'   => self::sorties(),
            default         => null,
        };
        if ($choice !== null) {
            return Dropdown::showFromArray($name, $choice, ['value' => $values, 'display' => false]);
        }
        return parent::getSpecificValueToSelect($field, $name, $values, $options);
    }

    /** « En cours » : un choix de la liste des états qui en réunit plusieurs (appelé par le crochet addWhere). */
    public static function condition(string $table, string $searchtype, string $value): string
    {
        global $DB;
        if ($value !== 'actives') {
            return '';
        }
        $list = implode(', ', array_map(static fn(string $s): string => $DB->quote($s), self::ACTIFS));
        return "`$table`.`statut` " . ($searchtype === 'notequals' ? 'NOT ' : '') . "IN ($list)";
    }

    // ---- Page ----------------------------------------------------------------------------------------------------

    public function defineTabs($options = [])
    {
        $tabs = [];
        $this->addDefaultFormTab($tabs);
        $this->addStandardTab(PluginControledepartHistorique::class, $tabs, $options);
        $this->addStandardTab(Document_Item::class, $tabs, $options);
        return $tabs;
    }

    public function showForm($ID, array $options = [])
    {
        if (!$this->can($ID, READ)) {
            return false;
        }
        TemplateRenderer::getInstance()->display('@controledepart/fiche.html.twig', PluginControledepartEcran::fiche($this->fields));
        return true;
    }

    /**
     * Contrôles d'une fiche, avec leurs réponses, du plus récent au plus ancien ; ceux reçus sans effet à la fin.
     *
     * @return array<int,array<string,mixed>>
     */
    public static function controles(int $id): array
    {
        global $DB;

        $checks = [];
        foreach ($DB->request(['FROM' => PluginControledepartSchema::PREFIX . 'controles', 'WHERE' => ['fiches_id' => $id], 'ORDER' => ['applique DESC', 'id DESC']]) as $row) {
            $checks[(int) $row['id']] = $row + ['points' => []];
        }
        if ($checks !== []) {
            foreach ($DB->request(['FROM' => PluginControledepartSchema::PREFIX . 'reponses', 'WHERE' => ['controles_id' => array_keys($checks)], 'ORDER' => ['controles_id', 'rang']]) as $row) {
                $checks[(int) $row['controles_id']]['points'][] = $row;
            }
        }
        return array_values($checks);
    }
}
