<?php

use Glpi\Application\View\TemplateRenderer;

if (!defined('GLPI_ROOT')) {
    die("Sorry. You can't access this file directly");
}

/**
 * Lien avec les tickets : onglet « Contrôle départ », ticket qui ne se résout pas tant qu'un PC n'est pas validé, et
 * suites d'un ticket rouvert, transféré, fusionné ou supprimé.
 */
class PluginControledepartTicket extends CommonGLPI
{
    public static string $rightname = 'plugin_controledepart';

    /** Dernière solution refusée de la session, pour la remettre dans le formulaire. */
    private const SOLUTION = 'controledepart_solution';

    public static function getTypeName($nb = 0)
    {
        return __('Contrôle départ', 'controledepart');
    }

    // ---- Quel ticket est concerné ? ------------------------------------------------------------------------------

    public static function estOuvert(int $tickets_id): bool
    {
        return countElementsInTable('glpi_tickets', [
            'id'         => $tickets_id,
            'is_deleted' => 0,
            'NOT'        => ['status' => self::etatsFinis()],
        ]) > 0;
    }

    /** @return int[] */
    private static function etatsFinis(): array
    {
        return array_map('intval', array_merge(Ticket::getSolvedStatusArray(), Ticket::getClosedStatusArray()));
    }

    /** Ticket saisi pour un contrôle : il existe, la personne le voit, et il est encore ouvert. */
    public static function exiger(int $tickets_id): Ticket
    {
        $ticket = new Ticket();
        if (!$ticket->getFromDB($tickets_id) || !$ticket->can($tickets_id, READ)) {
            throw new PluginControledepartRefus(sprintf(__('Le ticket %d n\'existe pas, ou ce compte ne le voit pas. Vérifier son numéro.', 'controledepart'), $tickets_id));
        }
        if (!self::estOuvert($tickets_id)) {
            throw new PluginControledepartRefus(sprintf(__('Le ticket %d est résolu ou clos. Le rouvrir, ou vérifier son numéro.', 'controledepart'), $tickets_id));
        }
        return $ticket;
    }

    /** Tickets d'atelier choisis dans les réglages ? Vide par défaut. */
    private static function atelierChoisi(): bool
    {
        return PluginControledepartConfig::getList('tickets_groupes') !== [] || PluginControledepartConfig::getList('tickets_categories') !== [];
    }

    /**
     * L'onglet a-t-il sa place sur ce ticket ? Oui dès qu'un PC y est suivi, ou que « Aucun matériel concerné » y a été répondu : la
     * réponse s'annule là. Sinon, quand les tickets d'atelier sont choisis dans les réglages, sur eux seulement : un ticket de
     * hotline n'a rien à contrôler.
     */
    public static function aOnglet(int $tickets_id): bool
    {
        return !self::atelierChoisi() || self::estAtelier($tickets_id) || self::sansMateriel($tickets_id)
            || countElementsInTable(PluginControledepartPassage::getTable(), ['tickets_id' => $tickets_id]) > 0;
    }

    /**
     * Ticket d'atelier : un des groupes à qui il est attribué, ou sa catégorie, est dans les réglages. Vide par défaut : aucun. Un
     * groupe demandeur ou observateur ne compte pas.
     */
    public static function estAtelier(int $tickets_id): bool
    {
        global $DB;

        $groups     = PluginControledepartConfig::getList('tickets_groupes');
        $categories = PluginControledepartConfig::getList('tickets_categories');
        if ($groups !== [] && countElementsInTable('glpi_groups_tickets', ['tickets_id' => $tickets_id, 'groups_id' => $groups, 'type' => CommonITILActor::ASSIGN]) > 0) {
            return true;
        }
        if ($categories !== []) {
            $row = $DB->request(['SELECT' => 'itilcategories_id', 'FROM' => 'glpi_tickets', 'WHERE' => ['id' => $tickets_id]])->current();
            if ($row !== null && (int) $row['itilcategories_id'] > 0) {
                foreach ($categories as $id) {
                    if (in_array((int) $row['itilcategories_id'], getSonsOf('glpi_itilcategories', $id), false)) {
                        return true;
                    }
                }
            }
        }
        return false;
    }

    /**
     * Ticket d'atelier encore ouvert qui porte ce numéro de série : matériel associé au ticket, ou saisi dans un rapport de
     * RP. Un ticket d'installation n'est pas un SAV : sans le réglage « Tickets d'atelier », aucun ne compte.
     *
     * @return array{id:int,entities_id:int,date:int}|null le plus récent, et l'heure de son ouverture
     */
    public static function atelierDuPc(string $code): ?array
    {
        global $DB;

        if ($code === '' || !self::atelierChoisi()) {
            return null;
        }
        $ids = Plugin::isPluginActive('rp') && is_callable(['PluginRpMateriel', 'ticketsDuNumero']) ? PluginRpMateriel::ticketsDuNumero($code) : [];
        foreach ([Computer::class, Monitor::class, Printer::class, Peripheral::class] as $itemtype) {
            $table = $itemtype::getTable();
            foreach ($DB->request([
                'SELECT'     => 'l.tickets_id',
                'FROM'       => $table,
                'INNER JOIN' => ['glpi_items_tickets AS l' => ['ON' => ['l' => 'items_id', $table => 'id', ['AND' => ['l.itemtype' => $itemtype]]]]],
                'WHERE'      => ["$table.serial" => $code, "$table.is_deleted" => 0],
            ]) as $row) {
                $ids[] = (int) $row['tickets_id'];
            }
        }
        if ($ids === []) {
            return null;
        }
        foreach ($DB->request([
            'SELECT' => ['id', 'entities_id', 'date'],
            'FROM'   => 'glpi_tickets',
            'WHERE'  => ['id' => array_unique($ids), 'is_deleted' => 0, 'NOT' => ['status' => self::etatsFinis()]],
            'ORDER'  => 'id DESC',
        ]) as $row) {
            if (self::estAtelier((int) $row['id']) && !self::sansMateriel((int) $row['id'])) {
                return ['id' => (int) $row['id'], 'entities_id' => (int) $row['entities_id'], 'date' => (int) strtotime((string) $row['date'])];
            }
        }
        return null;
    }

    /** PC déjà suivi sur un autre ticket : ce qui empêche de le prendre ici, ou vide. Ancien ticket résolu : nouveau passage. */
    public static function dejaAilleurs(array $f, int $tickets_id): string
    {
        $other = (int) $f['tickets_id'];
        return $tickets_id > 0 && $other > 0 && $other !== $tickets_id && self::estOuvert($other)
            ? sprintf(__('Le PC %1$s est déjà suivi sur le ticket %2$d, encore ouvert. Vérifier le numéro, ou demander à un responsable de fermer l\'autre fiche.', 'controledepart'), $f['code'], $other)
            : '';
    }

    /** « Aucun matériel concerné », répondu pour ce ticket. */
    public static function sansMateriel(int $tickets_id): bool
    {
        return countElementsInTable(PluginControledepartSchema::PREFIX . 'tickets', ['tickets_id' => $tickets_id]) > 0;
    }

    public static function declarerSansMateriel(int $tickets_id): void
    {
        global $DB;
        if ($tickets_id <= 0 || self::sansMateriel($tickets_id)) {
            return;
        }
        if (countElementsInTable(PluginControledepartPassage::getTable(), ['tickets_id' => $tickets_id, 'statut' => PluginControledepartPassage::ACTIFS]) > 0) {
            throw new PluginControledepartRefus(__('Ce ticket a déjà un PC suivi. Terminer sa fiche, ou la faire fermer par un responsable.', 'controledepart'));
        }
        $DB->insert(PluginControledepartSchema::PREFIX . 'tickets', ['tickets_id' => $tickets_id, 'users_id' => (int) Session::getLoginUserID(), 'date_creation' => date('Y-m-d H:i:s')]);
        PluginControledepartHistorique::ajouter(['tickets_id' => $tickets_id], 'aucun_materiel');
    }

    /** Réponse donnée par erreur : le ticket attend de nouveau un contrôle. */
    public static function annulerSansMateriel(int $tickets_id): void
    {
        global $DB;
        if (!self::sansMateriel($tickets_id)) {
            throw new PluginControledepartRefus(__('Cette réponse est déjà annulée. Recharger la page.', 'controledepart'));
        }
        $DB->delete(PluginControledepartSchema::PREFIX . 'tickets', ['tickets_id' => $tickets_id]);
        PluginControledepartHistorique::ajouter(['tickets_id' => $tickets_id], 'aucun_materiel', __('Réponse annulée', 'controledepart'));
    }

    /**
     * Ticket d'atelier sans fiche ni réponse : au niveau 3 ou 4, il faut l'un ou l'autre.
     *
     * Ticket rouvert après le départ de ses PC : rien ne dit qu'ils sont revenus. Un contrôle n'est attendu que si la
     * personne dit que le PC est à l'atelier.
     *
     * @param int|null $entities_id null : client du ticket, relu
     * @param bool     $atelier     vrai quand la personne vient de dire que le PC est à l'atelier
     * @return int niveau, 0 sinon. Période de transition : un PC jamais contrôlé avertit au lieu de bloquer, comme au niveau 3
     */
    public static function reponseAttendue(int $tickets_id, ?int $entities_id = null, bool $atelier = false): int
    {
        global $DB;

        $entities_id ??= (int) ($DB->request(['SELECT' => 'entities_id', 'FROM' => 'glpi_tickets', 'WHERE' => ['id' => $tickets_id]])->current()['entities_id'] ?? 0);
        $level = PluginControledepartConfig::niveau('sav', $entities_id);
        if ($level < 3 || (!$atelier && !self::estAtelier($tickets_id)) || self::sansMateriel($tickets_id)
            || (countElementsInTable(PluginControledepartPassage::getTable(), ['tickets_id' => $tickets_id]) > 0 && !($atelier && self::rouvertDepuis($tickets_id)))) {
            return 0;
        }
        return $level === 4 && PluginControledepartConfig::enTransition() ? 3 : $level;
    }

    /**
     * Numéros de série des PC d'un ticket qui n'a aucune fiche : ceux de ses rapports de RP, sinon ceux de son matériel. Un PC
     * suivi en ce moment sur une autre fiche n'est pas repris.
     *
     * @return string[]
     */
    public static function numerosConnus(int $tickets_id): array
    {
        global $DB;

        $found = Plugin::isPluginActive('rp') && is_callable(['PluginRpMateriel', 'getForTicket'])
            ? array_column(PluginRpMateriel::getForTicket($tickets_id), 'serial') : [];
        if (array_filter($found) === []) {
            $found = array_column(iterator_to_array($DB->request([
                'SELECT'     => 'glpi_computers.serial',
                'FROM'       => 'glpi_computers',
                'INNER JOIN' => ['glpi_items_tickets AS l' => ['ON' => ['l' => 'items_id', 'glpi_computers' => 'id', ['AND' => ['l.itemtype' => Computer::class]]]]],
                'WHERE'      => ['l.tickets_id' => $tickets_id, 'glpi_computers.is_deleted' => 0],
                'ORDER'      => 'l.id',
            ]), false), 'serial');
        }
        $codes = array_unique(array_map(PluginControledepartCode::nettoyer(...), array_map('strval', $found)));
        return array_values(array_filter($codes, static fn(string $code): bool => !PluginControledepartCode::estBidon($code)
            && mb_strlen($code) <= PluginControledepartCode::MAX
            && countElementsInTable(PluginControledepartPassage::getTable(), ['code_actif' => $code]) === 0));
    }

    /** Ticket rouvert après le départ de tous ses PC, sans fiche depuis. */
    private static function rouvertDepuis(int $tickets_id): bool
    {
        global $DB;

        $last = $DB->request(['SELECT' => ['MAX' => 'date_creation AS le'], 'FROM' => PluginControledepartSchema::PREFIX . 'evenements', 'WHERE' => ['tickets_id' => $tickets_id, 'action' => 'rouvert']])->current()['le'] ?? null;
        return $last !== null && countElementsInTable(PluginControledepartPassage::getTable(), [
            'tickets_id' => $tickets_id,
            'OR'         => ['statut' => PluginControledepartPassage::ACTIFS, 'date_creation' => ['>=', $last], 'date_sortie' => ['>', $last]],
        ]) === 0;
    }

    /** Ce PC est parti, puis son ticket a été rouvert : il est peut-être revenu. */
    public static function peutEtreRevenu(array $f): bool
    {
        return $f['statut'] === 'parti' && countElementsInTable(PluginControledepartSchema::PREFIX . 'evenements', [
            'fiches_id' => $f['id'], 'action' => 'rouvert', 'date_creation' => ['>=', $f['date_sortie']],
        ]) > 0;
    }

    /** Ce PC a-t-il une fiche plus récente que celle-ci ? */
    public static function repasse(array $f): bool
    {
        return countElementsInTable(PluginControledepartPassage::getTable(), ['code' => $f['code'], 'id' => ['>', $f['id']], 'NOT' => ['statut' => 'clos']]) > 0;
    }

    /**
     * Numéros de série corrigés sur les fiches d'un ticket. Un ancien numéro qui a sa propre fiche ici est celui d'un autre PC.
     *
     * @return array<string,string> ancien => actuel
     */
    public static function numerosCorriges(int $tickets_id): array
    {
        global $DB;

        $codes = array_column(PluginControledepartDecision::fichesDuTicket($tickets_id), 'code', 'id');
        $found = [];
        foreach ($codes === [] ? [] : $DB->request([
            'SELECT' => ['fiches_id', 'donnees'],
            'FROM'   => PluginControledepartSchema::PREFIX . 'evenements',
            'WHERE'  => ['fiches_id' => array_keys($codes), 'action' => 'numero'],
            'ORDER'  => 'id',
        ]) as $row) {
            $old = (string) (json_decode((string) $row['donnees'], true)['avant'] ?? '');
            if ($old !== '' && !in_array($old, $codes, true)) {
                $found[$old] = (string) $codes[$row['fiches_id']];
            }
        }
        return $found;
    }

    // ---- Résolution et clôture ---------------------------------------------------------------------------------------

    /** Une ligne par PC, avec le lien de sa fiche. */
    private static function lignes(array $decisions): string
    {
        return implode('<br>', array_map(static fn(array $d): string => htmlescape($d['message'])
            . ' <a href="' . htmlescape(PluginControledepartPassage::getFormURLWithID((int) $d['fiche']['id'])) . '">'
            . htmlescape(__('Ouvrir la fiche', 'controledepart')) . '</a>', $decisions));
    }

    private static function texteSansReponse(int $tickets_id): string
    {
        return htmlescape(__('Contrôle départ : aucun PC contrôlé pour ce ticket d\'atelier. Faire le contrôle, ou choisir « Aucun matériel concerné ».', 'controledepart'))
            . ' <a href="' . htmlescape(self::urlOnglet($tickets_id)) . '">' . htmlescape(__('Ouvrir l\'onglet « Contrôle départ »', 'controledepart')) . '</a>';
    }

    /** Ce qui empêche de résoudre un ticket, en HTML, ou null. */
    private static function obstacle(int $tickets_id, int $entities_id): ?string
    {
        $rows = PluginControledepartDecision::ticket($tickets_id);
        if ($rows['bloquants'] !== []) {
            return '<b>' . htmlescape(__('Contrôle départ : ce ticket ne peut pas encore être résolu.', 'controledepart')) . '</b><br>' . self::lignes($rows['bloquants']);
        }
        return $rows['avertis'] === [] && self::reponseAttendue($tickets_id, $entities_id) === 4 ? self::texteSansReponse($tickets_id) : null;
    }

    /** Niveau 3 : le ticket vient d'être résolu, et ne l'aurait pas été au niveau 4. Averti et compté. */
    private static function avertir(int $tickets_id, int $entities_id): void
    {
        $rows = PluginControledepartDecision::ticket($tickets_id);
        if ($rows['avertis'] !== []) {
            self::message('<b>' . htmlescape(__('Contrôle départ : au niveau 4, ce ticket aurait été bloqué.', 'controledepart')) . '</b><br>' . self::lignes($rows['avertis']), WARNING);
            PluginControledepartMoteur::noterAuraitBloque(
                array_map(static fn(array $d): int => (int) $d['fiche']['id'], $rows['avertis']),
                sprintf(__('Ticket %d résolu', 'controledepart'), $tickets_id)
            );
        } elseif (self::reponseAttendue($tickets_id, $entities_id) === 3) {
            self::message(self::texteSansReponse($tickets_id), WARNING);
        }
    }

    /** Un client connecté à GLPI ne voit rien du contrôle : ni PC, ni nom, ni motif. */
    private static function chezLeClient(): bool
    {
        return Session::getCurrentInterface() === 'helpdesk';
    }

    private static function message(string $html, int $type): void
    {
        if (!self::chezLeClient()) {
            Session::addMessageAfterRedirect($html, true, $type);
        }
    }

    public static function urlOnglet(int $tickets_id): string
    {
        return Ticket::getFormURLWithID($tickets_id) . '&forcetab=' . rawurlencode(self::class . '$1');
    }

    /** Écran, action de masse, API : le ticket demande à passer « résolu » ou « clos ». */
    public static function avantModification(Ticket $ticket): void
    {
        // Un client ne change pas l'état : GLPI retire cette demande juste après, et une règle est vue par apresRegles().
        if (is_array($ticket->input) && !self::chezLeClient() && self::finit($ticket)) {
            $why = self::obstacle($ticket->getID(), (int) $ticket->fields['entities_id']);
            if ($why !== null) {
                self::message($why, ERROR);
                $ticket->input = false;
            }
        }
    }

    /** Une règle de GLPI vient d'ajouter le changement d'état : lui seul est retiré, le reste s'enregistre. */
    public static function apresRegles(Ticket $ticket): void
    {
        if (is_array($ticket->input) && self::finit($ticket)) {
            $why = self::obstacle($ticket->getID(), (int) $ticket->fields['entities_id']);
            if ($why !== null) {
                self::message($why, ERROR);
                unset($ticket->input['status']);
            }
        }
    }

    /** Le passage de « résolu » à « clos » n'est jamais gêné. */
    private static function finit(Ticket $ticket): bool
    {
        $done = self::etatsFinis();
        return isset($ticket->input['status'])
            && in_array((int) $ticket->input['status'], $done, true)
            && !in_array((int) ($ticket->fields['status'] ?? 0), $done, true);
    }

    /** Solution ajoutée, à la main ou par une règle : arrêtée avant d'être enregistrée. */
    public static function avantSolution(ITILSolution $solution): void
    {
        $input = $solution->input;
        if (!is_array($input) || ($input['itemtype'] ?? '') !== Ticket::class || (int) ($input['items_id'] ?? 0) <= 0) {
            return;
        }
        $ticket = new Ticket();
        if (!$ticket->getFromDB((int) $input['items_id']) || in_array((int) $ticket->fields['status'], self::etatsFinis(), true)) {
            return;
        }
        $why = self::obstacle($ticket->getID(), (int) $ticket->fields['entities_id']);
        if ($why !== null) {
            self::message($why, ERROR);
            if (!Session::isCron() && Session::getLoginUserID() !== false && is_string($input['content'] ?? null)) {
                $_SESSION[self::SOLUTION] = [$ticket->getID() => ['content' => $input['content'], 'solutiontypes_id' => (int) ($input['solutiontypes_id'] ?? 0)]];
            }
            $solution->input = false;
            if (Session::isCron() && (int) $ticket->fields['status'] === CommonITILObject::WAITING) {
                self::arreterResolutionAutomatique($ticket);
            }
        }
    }

    /** Formulaire d'une nouvelle solution : ce qui la ferait refuser est dit avant d'écrire, et un texte refusé est repris. */
    public static function formulaireSolution($params): void
    {
        $solution = $params['item'] ?? null;
        $ticket   = $params['options']['item'] ?? null;
        if (!$solution instanceof ITILSolution || !$solution->isNewItem() || !$ticket instanceof Ticket || $ticket->isNewItem() || self::chezLeClient()) {
            return;
        }
        $why = in_array((int) $ticket->fields['status'], self::etatsFinis(), true) ? null : self::obstacle($ticket->getID(), (int) $ticket->fields['entities_id']);
        if ($why !== null) {
            echo '<div class="alert alert-info d-flex gap-2" role="status"><i class="ti ti-lock mt-1" aria-hidden="true"></i><div>' . $why . '</div></div>';
        }
        $kept = $_SESSION[self::SOLUTION][$ticket->getID()] ?? null;
        if ($kept !== null && trim((string) ($solution->fields['content'] ?? '')) === '') {
            unset($_SESSION[self::SOLUTION]);
            $solution->fields = $kept + $solution->fields;
        }
    }

    /**
     * Ticket « En attente » que GLPI résout tout seul après un délai : refusé, il serait résolu de nouveau à chaque passage
     * de la tâche, et le client recevrait à chaque fois un faux mail. Le ticket reste en attente, sans ce délai.
     */
    private static function arreterResolutionAutomatique(Ticket $ticket): void
    {
        PendingReason_Item::deleteForItem($ticket);
        $text = __('Résolution automatique arrêtée : un PC n\'est pas encore validé', 'controledepart');
        PluginControledepartHistorique::ajouter(['tickets_id' => $ticket->getID()], 'ticket', $text);
        Log::history($ticket->getID(), Ticket::class, [0, '', self::getTypeName() . ' : ' . $text], '', Log::HISTORY_LOG_SIMPLE_MESSAGE);
    }

    public static function apresModification(Ticket $ticket): void
    {
        if (in_array('status', $ticket->updates, true)) {
            $before = in_array((int) ($ticket->oldvalues['status'] ?? 0), self::etatsFinis(), true);
            $after  = in_array((int) $ticket->fields['status'], self::etatsFinis(), true);
            if ($before && !$after) {
                self::sansBloquer('rouvert', $ticket->getID());
            } elseif ($after && !$before) {
                try {
                    self::avertir($ticket->getID(), (int) $ticket->fields['entities_id']);
                } catch (Throwable $e) {
                    // À ce niveau rien ne gêne le ticket, pas même un compteur qui ne s'écrit pas.
                    PluginControledepartJournal::panne($e);
                }
            }
        }
        if (in_array('entities_id', $ticket->updates, true)) {
            self::sansBloquer('transfere', $ticket->getID());
        }
    }

    /** @param array $data ['type' =>, 'id' =>, 'newID' =>, 'entities_id' =>] */
    public static function apresTransfert($data): void
    {
        if (is_array($data) && ($data['type'] ?? '') === Ticket::class) {
            self::sansBloquer('transfere', (int) $data['newID']);
        }
    }

    /** Ticket mis à la corbeille. Si c'est une fusion, GLPI vient d'écrire sur le ticket gardé un suivi qui cite celui-ci. */
    public static function apresSuppression(Ticket $ticket): void
    {
        global $DB;
        $row = $DB->request([
            'SELECT' => 'items_id',
            'FROM'   => 'glpi_itilfollowups',
            'WHERE'  => ['itemtype' => Ticket::class, 'sourceitems_id' => $ticket->getID()],
            'ORDER'  => 'id DESC',
            'LIMIT'  => 1,
        ])->current();
        if ($row !== null) {
            self::sansBloquer('fusionne', $ticket->getID(), (int) $row['items_id']);
        }
    }

    public static function apresPurge(Ticket $ticket): void
    {
        global $DB;
        self::sansBloquer('supprime', $ticket->getID());
        $DB->delete(PluginControledepartSchema::PREFIX . 'tickets', ['tickets_id' => $ticket->getID()]);
    }

    /** Suites d'un changement de ticket, sur le moment ou reprises par la tâche automatique. */
    public static function suivre(string $action, int $tickets_id, int $cible = 0): void
    {
        global $DB;

        switch ($action) {
            case 'rouvert':
                PluginControledepartMoteur::ticketRouvert($tickets_id);
                break;
            case 'transfere':
                $row = $DB->request(['SELECT' => 'entities_id', 'FROM' => 'glpi_tickets', 'WHERE' => ['id' => $tickets_id]])->current();
                if ($row !== null) {
                    PluginControledepartMoteur::ticketTransfere($tickets_id, (int) $row['entities_id']);
                }
                break;
            case 'fusionne':
                PluginControledepartMoteur::ticketFusionne($tickets_id, $cible);
                break;
            case 'supprime':
                PluginControledepartMoteur::ticketPurge($tickets_id);
                break;
        }
    }

    /** Le ticket est déjà enregistré : ce qui n'a pas pu suivre est repris plus tard, sans casser GLPI. */
    private static function sansBloquer(string $action, int $tickets_id, int $cible = 0): void
    {
        try {
            self::suivre($action, $tickets_id, $cible);
        } catch (Throwable $e) {
            PluginControledepartJournal::panne($e);
            try {
                PluginControledepartMoteur::aReprendre($action, $tickets_id, $cible);
                self::message(htmlescape(__('Contrôle départ : les PC de ce ticket seront mis à jour dans quelques minutes.', 'controledepart')), WARNING);
            } catch (Throwable $again) {
                PluginControledepartJournal::panne($again);
                self::message(htmlescape(__('Contrôle départ n\'a pas pu suivre ce changement. Prévenir un administrateur.', 'controledepart')), WARNING);
            }
        }
    }

    // ---- Onglet --------------------------------------------------------------------------------------------------

    /** Sans fiche, l'onglet n'existe ni au niveau 1, ni hors des tickets d'atelier quand ils sont choisis. */
    public function getTabNameForItem(CommonGLPI $item, $withtemplate = 0)
    {
        if (!$item instanceof Ticket || $item->isNewItem() || $withtemplate || !PluginControledepartPassage::canView()) {
            return '';
        }
        $count = countElementsInTable(PluginControledepartPassage::getTable(), ['tickets_id' => $item->getID()]);
        if ($count === 0 && (PluginControledepartConfig::niveau('sav', (int) $item->fields['entities_id']) < 2 || !self::aOnglet($item->getID()))) {
            return '';
        }
        return self::createTabEntry(self::getTypeName(), $_SESSION['glpishow_count_on_tabs'] ? $count : 0, null, PluginControledepartConfig::getIcon());
    }

    public static function displayTabContentForItem(CommonGLPI $item, $tabnum = 1, $withtemplate = 0)
    {
        if (!$item instanceof Ticket || !PluginControledepartPassage::canView() || !$item->can($item->getID(), READ)) {
            return false;
        }
        TemplateRenderer::getInstance()->display('@controledepart/ticket.html.twig', PluginControledepartEcran::ticket($item));
        return true;
    }
}
