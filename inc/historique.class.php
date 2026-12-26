<?php

if (!defined('GLPI_ROOT')) {
    die("Sorry. You can't access this file directly");
}

/**
 * Historique : qui, quand, quoi, pourquoi. Le plugin y ajoute des lignes ; aucun écran, aucune API ne les modifie.
 */
class PluginControledepartHistorique extends CommonGLPI
{
    public static string $rightname = 'plugin_controledepart';

    /** Nom affiché quand personne n'est connecté : outil relié, tâche automatique. */
    private static string $acteur = '';

    public static function getTypeName($nb = 0)
    {
        return __('Historique', 'controledepart');
    }

    public static function getIcon()
    {
        return 'ti ti-history';
    }

    /** @return array<string,array{0:string,1:string}> action => [libellé, icône] */
    public static function actions(): array
    {
        return [
            'creation'         => [__('Fiche créée', 'controledepart'), 'ti-plus'],
            'controle'         => [__('Contrôle fait', 'controledepart'), 'ti-list-check'],
            'controle_ancien'  => [__('Contrôle plus ancien reçu', 'controledepart'), 'ti-clock-exclamation'],
            'demande'          => [__('Validation demandée', 'controledepart'), 'ti-send'],
            'validation'       => [__('Validé', 'controledepart'), 'ti-circle-check'],
            'refus'            => [__('Refusé', 'controledepart'), 'ti-circle-x'],
            'annulation'       => [__('Validation annulée', 'controledepart'), 'ti-arrow-back-up'],
            'forcage'          => [__('Départ forcé', 'controledepart'), 'ti-alert-triangle'],
            'depart'           => [__('Parti', 'controledepart'), 'ti-truck-delivery'],
            'non_controle'     => [__('Départ non contrôlé', 'controledepart'), 'ti-alert-octagon'],
            'aurait_bloque'    => [__('Aurait été bloqué au niveau 4', 'controledepart'), 'ti-alert-triangle'],
            'refus_depart'     => [__('Départ bloqué', 'controledepart'), 'ti-lock'],
            'retour'           => [__('Départ annulé', 'controledepart'), 'ti-truck-return'],
            'rouvert'          => [__('Ticket rouvert', 'controledepart'), 'ti-ticket'],
            'cloture'          => [__('Fermée sans départ', 'controledepart'), 'ti-archive'],
            'dossier'          => [__('Dossier modifié', 'controledepart'), 'ti-pencil'],
            'numero'           => [__('Numéro modifié', 'controledepart'), 'ti-barcode'],
            'lot'              => [__('Lot modifié', 'controledepart'), 'ti-packages'],
            'tirage'           => [__('PC à regarder tirés au hasard', 'controledepart'), 'ti-arrows-shuffle'],
            'ticket'           => [__('Ticket', 'controledepart'), 'ti-ticket'],
            'niveau'           => [__('Niveau modifié', 'controledepart'), 'ti-adjustments'],
            'deploiement'      => [__('Réinstallation commencée', 'controledepart'), 'ti-refresh'],
            'bon'              => [__('Bon de livraison', 'controledepart'), 'ti-file-invoice'],
            'relance'          => [__('Relance envoyée', 'controledepart'), 'ti-bell'],
            'liaison'          => [__('Liaison', 'controledepart'), 'ti-plug'],
            'aucun_materiel'   => [__('Aucun matériel concerné', 'controledepart'), 'ti-ban'],
        ];
    }

    public static function auNomDe(string $acteur): void
    {
        self::$acteur = $acteur;
    }

    /** @return array{0:int,1:string} [utilisateur, nom] de la personne ou de l'outil qui agit */
    public static function acteur(): array
    {
        $users_id = (int) Session::getLoginUserID();
        if (self::$acteur !== '') {
            return [0, self::$acteur];
        }
        return $users_id > 0
            ? [$users_id, getUserName($users_id)]
            : [0, __('Tâche automatique', 'controledepart')];
    }

    /** @param array{fiches_id?:int,lots_id?:int,tickets_id?:int} $about */
    public static function ajouter(array $about, string $action, string $message = '', array $data = []): void
    {
        global $DB;

        [$users_id, $name] = self::acteur();
        $DB->insert(PluginControledepartSchema::PREFIX . 'evenements', [
            'fiches_id'     => (int) ($about['fiches_id'] ?? 0),
            'lots_id'       => (int) ($about['lots_id'] ?? 0),
            'tickets_id'    => (int) ($about['tickets_id'] ?? 0),
            'action'        => $action,
            'message'       => $message,
            'donnees'       => $data === [] ? null : json_encode($data, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES),
            'users_id'      => $users_id,
            'auteur'        => mb_substr($name, 0, 255),
            'date_creation' => date('Y-m-d H:i:s'),
        ]);
    }

    /** @return array<int,array<string,mixed>> du plus récent au plus ancien */
    public static function lire(array $where, int $limit = 500): array
    {
        global $DB;

        $actions = self::actions();
        $rows    = [];
        foreach ($DB->request(['FROM' => PluginControledepartSchema::PREFIX . 'evenements', 'WHERE' => $where, 'ORDER' => 'id DESC', 'LIMIT' => $limit]) as $row) {
            [$row['libelle'], $row['icone']] = $actions[$row['action']] ?? [$row['action'], 'ti-point'];
            $rows[] = $row;
        }
        return $rows;
    }

    public function getTabNameForItem(CommonGLPI $item, $withtemplate = 0)
    {
        if ($item instanceof PluginControledepartPassage || $item instanceof PluginControledepartLot) {
            return self::createTabEntry(self::getTypeName(), 0, null, self::getIcon());
        }
        return '';
    }

    public static function displayTabContentForItem(CommonGLPI $item, $tabnum = 1, $withtemplate = 0)
    {
        if ($item instanceof PluginControledepartPassage) {
            $where = ['fiches_id' => $item->getID()];
        } elseif ($item instanceof PluginControledepartLot) {
            $where = ['lots_id' => $item->getID()];
        } else {
            return false;
        }
        if (!$item->can($item->getID(), READ)) {
            return false;
        }
        \Glpi\Application\View\TemplateRenderer::getInstance()->display('@controledepart/historique.html.twig', ['lignes' => self::lire($where)]);
        return true;
    }
}
