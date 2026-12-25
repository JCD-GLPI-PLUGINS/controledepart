<?php

use Glpi\Application\View\TemplateRenderer;

if (!defined('GLPI_ROOT')) {
    die("Sorry. You can't access this file directly");
}

/**
 * Lien avec les tickets : onglet « Contrôle départ », ticket qui ne se résout pas tant qu'un PC n'est pas validé, et
 * suites d'un ticket rouvert, transféré ou supprimé.
 */
class PluginControledepartTicket extends CommonGLPI
{
    public static $rightname = 'plugin_controledepart';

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

    /** Ticket d'atelier : un de ses groupes ou sa catégorie est dans les réglages. Vide par défaut : aucun. */
    public static function estAtelier(int $tickets_id): bool
    {
        global $DB;

        $groups     = PluginControledepartConfig::getList('tickets_groupes');
        $categories = PluginControledepartConfig::getList('tickets_categories');
        if ($groups !== [] && countElementsInTable('glpi_groups_tickets', ['tickets_id' => $tickets_id, 'groups_id' => $groups]) > 0) {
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

    /** Ticket d'atelier sans fiche ni réponse : au niveau 3 ou 4, il faut l'un ou l'autre. @return int niveau, 0 sinon */
    public static function reponseAttendue(int $tickets_id, int $entities_id): int
    {
        $level = PluginControledepartConfig::niveau('sav', $entities_id);
        if ($level < 3 || !self::estAtelier($tickets_id) || self::sansMateriel($tickets_id)
            || countElementsInTable(PluginControledepartPassage::getTable(), ['tickets_id' => $tickets_id]) > 0) {
            return 0;
        }
        return $level;
    }

    // ---- Résolution et clôture ---------------------------------------------------------------------------------------

    /** Ce qui empêche de résoudre un ticket, en HTML, ou null. Au niveau 3 : avertit, compte, et laisse passer. */
    private static function obstacle(int $tickets_id, int $entities_id): ?string
    {
        $rows  = PluginControledepartDecision::ticket($tickets_id);
        $link  = static fn(array $f): string => '<a href="' . htmlescape(PluginControledepartPassage::getFormURLWithID((int) $f['id'])) . '">'
            . htmlescape(__('Ouvrir la fiche', 'controledepart')) . '</a>';
        $lines = static fn(array $list): string => implode('<br>', array_map(static fn(array $d): string => htmlescape($d['message']) . ' ' . $link($d['fiche']), $list));

        if ($rows['bloquants'] !== []) {
            return '<b>' . htmlescape(__('Contrôle départ : ce ticket ne peut pas encore être résolu.', 'controledepart')) . '</b><br>' . $lines($rows['bloquants']);
        }
        $missing = $rows['avertis'] === [] ? self::reponseAttendue($tickets_id, $entities_id) : 0;
        if ($missing > 0) {
            $text = htmlescape(__('Contrôle départ : aucun PC contrôlé pour ce ticket d\'atelier. Faire le contrôle, ou choisir « Aucun matériel concerné ».', 'controledepart'))
                . ' <a href="' . htmlescape(self::urlOnglet($tickets_id)) . '">' . htmlescape(__('Ouvrir l\'onglet « Contrôle départ »', 'controledepart')) . '</a>';
            if ($missing === 4) {
                return $text;
            }
            self::message($text, WARNING);
        }
        if ($rows['avertis'] !== []) {
            self::message('<b>' . htmlescape(__('Contrôle départ : au niveau 4, ce ticket aurait été bloqué.', 'controledepart')) . '</b><br>' . $lines($rows['avertis']), WARNING);
            PluginControledepartMoteur::noterAuraitBloque(
                array_map(static fn(array $d): int => (int) $d['fiche']['id'], $rows['avertis']),
                sprintf(__('Ticket %d résolu', 'controledepart'), $tickets_id)
            );
        }
        return null;
    }

    private static function message(string $html, int $type): void
    {
        Session::addMessageAfterRedirect($html, true, $type);
    }

    public static function urlOnglet(int $tickets_id): string
    {
        return Ticket::getFormURLWithID($tickets_id) . '&forcetab=' . rawurlencode(self::class . '$1');
    }

    /** Écran, action de masse, API : le ticket demande à passer « résolu » ou « clos ». */
    public static function avantModification(Ticket $ticket): void
    {
        if (is_array($ticket->input) && self::finit($ticket)) {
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
            $solution->input = false;
        }
    }

    public static function apresModification(Ticket $ticket): void
    {
        if (in_array('status', $ticket->updates, true)) {
            $done = self::etatsFinis();
            if (in_array((int) ($ticket->oldvalues['status'] ?? 0), $done, true) && !in_array((int) $ticket->fields['status'], $done, true)) {
                self::sansBloquer(static fn() => PluginControledepartMoteur::ticketRouvert($ticket->getID()));
            }
        }
        if (in_array('entities_id', $ticket->updates, true)) {
            self::sansBloquer(static fn() => PluginControledepartMoteur::ticketTransfere($ticket->getID(), (int) $ticket->fields['entities_id']));
        }
    }

    /** @param array $data ['type' =>, 'id' =>, 'newID' =>, 'entities_id' =>] */
    public static function apresTransfert($data): void
    {
        if (is_array($data) && ($data['type'] ?? '') === Ticket::class) {
            self::sansBloquer(static fn() => PluginControledepartMoteur::ticketTransfere((int) $data['newID'], (int) $data['entities_id']));
        }
    }

    public static function apresPurge(Ticket $ticket): void
    {
        global $DB;
        self::sansBloquer(static fn() => PluginControledepartMoteur::ticketPurge($ticket->getID()));
        $DB->delete(PluginControledepartSchema::PREFIX . 'tickets', ['tickets_id' => $ticket->getID()]);
    }

    /** Le ticket est déjà enregistré : une panne d'ici se dit et se journalise, sans casser GLPI. */
    private static function sansBloquer(callable $action): void
    {
        try {
            $action();
        } catch (PluginControledepartRefus $e) {
            self::message(htmlescape(__('Contrôle départ', 'controledepart') . ' : ' . $e->getMessage()), WARNING);
        } catch (Throwable $e) {
            PluginControledepartJournal::panne($e);
            self::message(htmlescape(__('Contrôle départ n\'a pas pu suivre ce changement. Prévenir un administrateur.', 'controledepart')), WARNING);
        }
    }

    // ---- Onglet --------------------------------------------------------------------------------------------------

    /** Au niveau 1, sans fiche, l'onglet n'existe pas. */
    public function getTabNameForItem(CommonGLPI $item, $withtemplate = 0)
    {
        if (!$item instanceof Ticket || $item->isNewItem() || $withtemplate || !PluginControledepartPassage::canView()) {
            return '';
        }
        $count = countElementsInTable(PluginControledepartPassage::getTable(), ['tickets_id' => $item->getID()]);
        if ($count === 0 && PluginControledepartConfig::niveau('sav', (int) $item->fields['entities_id']) < 2) {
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
