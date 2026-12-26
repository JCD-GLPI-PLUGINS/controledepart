<?php

if (!defined('GLPI_ROOT')) {
    die("Sorry. You can't access this file directly");
}

/** Prépare ce que les pages affichent. Aucune écriture ici. */
class PluginControledepartEcran
{
    /** Motifs proposés pour un départ forcé. La précision, obligatoire, dit le reste. */
    public static function motifsForcage(): array
    {
        return [
            __('Urgence du client', 'controledepart'),
            __('Vérifié autrement', 'controledepart'),
            __('PC préparé avant la mise en place du contrôle', 'controledepart'),
            __('Autre', 'controledepart'),
        ];
    }

    /** @return array<string,mixed> valeurs communes à toutes les pages */
    private static function commun(): array
    {
        return [
            'web'         => PluginControledepartConfig::webDir(),
            'rev'         => PLUGIN_CONTROLEDEPART_ASSETS_REV,
            'responsable' => PluginControledepartResponsable::est(),
            'peut_saisir' => PluginControledepartPassage::canCreate(),
            'corriger'    => PluginControledepartPassage::peutCorriger(),
            'motifs'      => PluginControledepartListe::motifs(),
            'forcages'    => self::motifsForcage(),
            'types'       => PluginControledepartListe::types(),
            'sorties'     => PluginControledepartPassage::sorties(),
            'niveaux'     => PluginControledepartPassage::niveaux(),
            'moi'         => (int) Session::getLoginUserID(),
            'manque'      => PluginControledepartResponsable::manque(),
        ];
    }

    /** Un lot ou un ticket peut réunir des PC de plusieurs clients, le temps d'un transfert : seuls ceux du compte sont montrés. */
    private static function visible(array $f): bool
    {
        return Session::haveAccessToEntity((int) $f['entities_id']);
    }

    /** Une fiche prête à être montrée : libellés, décision, adresses. */
    public static function resume(array $f): array
    {
        return $f + [
            'badge'       => PluginControledepartPassage::badge((string) $f['statut'], (bool) $f['auto_valide']),
            'client'      => PluginControledepartPassage::client($f),
            'origine_nom' => PluginControledepartPassage::origines()[$f['origine']] ?? $f['origine'],
            'type_nom'    => PluginControledepartListe::types()[$f['type_appareil']] ?? $f['type_appareil'],
            'sortie_nom'  => PluginControledepartPassage::sorties()[$f['type_sortie']] ?? $f['type_sortie'],
            'decision'    => PluginControledepartDecision::pourFiche($f),
            'active'      => in_array($f['statut'], PluginControledepartPassage::ACTIFS, true),
            'url'         => PluginControledepartPassage::getFormURLWithID((int) $f['id']),
        ];
    }

    // ---- Fiche ----------------------------------------------------------------------------------------------------

    /** @return array<string,mixed> */
    public static function fiche(array $fields): array
    {
        global $DB;

        $f     = self::resume($fields);
        $data  = self::commun();
        $boss  = $data['responsable'];
        $lot   = (int) $f['plugin_controledepart_lots_id'] > 0
            ? $DB->request(['FROM' => PluginControledepartLot::getTable(), 'WHERE' => ['id' => $f['plugin_controledepart_lots_id']]])->current()
            : null;
        $peers = 0;
        if ($lot !== null) {
            $peers = countElementsInTable(PluginControledepartPassage::getTable(), ['plugin_controledepart_lots_id' => $lot['id'], 'NOT' => ['statut' => 'clos']]);
        }
        $inDraw = (int) $f['tirages_id'] > 0 && $f['statut'] === 'a_verifier'
            ? countElementsInTable(PluginControledepartPassage::getTable(), ['tirages_id' => $f['tirages_id'], 'statut' => 'a_verifier'])
            : 0;
        $waits  = $f['statut'] === 'a_verifier' && (int) $f['niveau_applique'] >= 3;
        // Un lot de neufs se valide en entier, sur sa page.
        $byLot  = $waits && $lot !== null && $f['origine'] !== 'sav' && $inDraw !== 1;
        $checks = PluginControledepartPassage::controles((int) $f['id']);
        $bons   = PluginControledepartBon::pourFiche((int) $f['id']);
        $wrong  = [];
        try {
            $wrong = PluginControledepartPasserelle::bonsDifferents($fields);
        } catch (Throwable $e) {
            // Un bon illisible ne ferme pas la fiche.
            PluginControledepartJournal::panne($e);
        }
        $open = (int) $f['tickets_id'] > 0 && PluginControledepartTicket::estOuvert((int) $f['tickets_id']);
        // Validé, mais son bon porte le numéro d'un autre : le même arrêt que pour une signature.
        $stop = $f['decision']['motif'] === 'valide' && $wrong !== [];
        $away = $f['statut'] === 'parti' && PluginControledepartDecision::envoyeConstructeur($f);

        return $data + [
            'f'         => $f,
            'lot'       => $lot === null ? null : $lot + ['url' => PluginControledepartLot::getFormURLWithID((int) $lot['id']), 'nb' => $peers],
            'controles' => $checks,
            'bons'      => $bons,
            'differents' => $f['active'] ? $wrong : [],
            'comparaisons' => PluginControledepartBon::comparaisons(),
            'ticket'    => (int) $f['tickets_id'] > 0 ? Ticket::getFormURLWithID((int) $f['tickets_id']) : '',
            'materiel'  => $f['itemtype'] !== '' && is_a($f['itemtype'], CommonDBTM::class, true) && (new $f['itemtype']())->can((int) $f['items_id'], READ)
                ? $f['itemtype']::getFormURLWithID((int) $f['items_id']) : '',
            'par_lot'   => $byLot,
            'a_decider' => $waits && !$byLot && $boss,
            'le_mien'   => (int) $f['users_id_tech'] === $data['moi'],
            'collegue'  => $waits && PluginControledepartResponsable::aCollegue(),
            'recu'      => self::clientRecu([$f], $data['corriger'] && $f['active']),
            'petite'    => PluginControledepartListe::points('responsable', (string) $f['type_appareil']),
            // PC neuf refusé : tous ceux de son lot qui attendent le sont avec lui, demandés ensemble ou non.
            'lot_entier' => $waits && $lot !== null && $f['origine'] !== 'sav'
                && countElementsInTable(PluginControledepartPassage::getTable(), ['plugin_controledepart_lots_id' => $lot['id'], 'statut' => 'a_verifier']) > 1,
            'actions'   => [
                'refaire'            => $data['peut_saisir'] && $f['active'] && (int) $f['niveau_applique'] >= 2,
                // Fiche terminée : le PC revenu, ou fermé par erreur, a une nouvelle fiche.
                'nouveau'            => $data['peut_saisir'] && !$f['active'] ? PluginControledepartPassage::getFormURL() . '?'
                    . http_build_query(['code' => $f['code']] + ($open ? ['origine' => 'sav', 'tickets_id' => (int) $f['tickets_id']] : [])) : '',
                'forcer'             => $boss && $f['active'] && (!$f['decision']['autorise'] || $f['decision']['avertissement'] || $stop),
                'clore'              => $boss && ($f['active'] || ($away && !PluginControledepartTicket::repasse($f))),
                'annuler_validation' => $boss && in_array($f['statut'], ['valide', 'force'], true),
                'depart'             => $data['peut_saisir'] && $f['active'] && $f['decision']['autorise'] && (!$stop || $f['decision']['niveau'] <= 3),
                // Revenu avec une nouvelle fiche : l'ancienne reste terminée.
                'annuler_depart'     => $boss && $f['statut'] === 'parti' && PluginControledepartMoteur::ficheActive((string) $f['code']) === null,
                'sortir_du_lot'      => $boss && $f['active'] && $lot !== null && $lot['genre'] !== 'sav' && $peers > 1,
                'dossier'            => $data['corriger'] && $f['active'],
                // Un bon arrive parfois après le départ.
                'bon'                => $data['corriger'] && $f['statut'] !== 'clos',
                'client'             => $f['origine'] !== 'sav' || (int) $f['tickets_id'] === 0,
                'ticket'             => $f['origine'] === 'sav' && (int) $f['tickets_id'] === 0,
                'feuille_numero'     => (bool) $f['numero_interne'],
                'feuille_bon'        => PluginControledepartFeuille::peutPartir($f),
            ],
        ];
    }

    // ---- Lot -----------------------------------------------------------------------------------------------------

    /** @return array<string,mixed> */
    public static function lot(array $lot): array
    {
        global $DB;

        $data  = self::commun();
        $table = PluginControledepartPassage::getTable();
        $rows  = [];
        $draws = [];
        foreach ($DB->request(['FROM' => $table, 'WHERE' => ['plugin_controledepart_lots_id' => $lot['id']], 'ORDER' => 'id']) as $row) {
            $rows[] = self::resume($row);
        }
        foreach ($DB->request(['FROM' => PluginControledepartSchema::PREFIX . 'tirages', 'WHERE' => ['lots_id' => $lot['id'], 'statut' => 'ouvert'], 'ORDER' => 'numero']) as $draw) {
            $pcs = array_values(array_filter($rows, static fn(array $f): bool => (int) $f['tirages_id'] === (int) $draw['id'] && $f['statut'] === 'a_verifier'));
            if ($pcs !== []) {
                foreach ($pcs as &$pc) {
                    $pc['le_mien'] = (int) $pc['users_id_tech'] === $data['moi'];
                    // Même règle que le moteur : la petite liste, pour ses propres PC à regarder.
                    $pc['petite']  = $pc['le_mien'] && ($pc['a_regarder'] || $lot['genre'] === 'sav')
                        ? PluginControledepartListe::points('responsable', (string) $pc['type_appareil']) : [];
                    // SAV : la liste du technicien et le contrôle de l'outil comptent tous les deux.
                    $pc['listes']  = !$pc['a_regarder'] ? [] : array_filter(PluginControledepartPassage::controles((int) $pc['id']), static fn(array $c): bool => $c['en_vigueur'] && $c['points'] !== []);
                }
                unset($pc);
                $draws[] = $draw + ['pcs' => $pcs, 'regarder' => array_values(array_filter($pcs, static fn(array $p): bool => (bool) $p['a_regarder'])),
                                    'autres' => array_values(array_filter($pcs, static fn(array $p): bool => !$p['a_regarder']))];
            }
        }
        $live    = PluginControledepartDecision::actuelles(array_filter($rows, static fn(array $f): bool => $f['statut'] !== 'clos'));
        $checked = count(array_filter($live, static fn(array $f): bool => in_array($f['statut'], PluginControledepartPassage::CONTROLES, true) || PluginControledepartDecision::chezConstructeur($f)));
        $loose   = count(array_filter($live, static fn(array $f): bool => $f['statut'] === 'a_verifier' && (int) $f['tirages_id'] === 0 && (int) $f['niveau_applique'] >= 3));
        $shown   = array_values(array_filter($rows, self::visible(...)));

        return $data + [
            'lot'       => $lot + ['client' => PluginControledepartPassage::client($lot), 'genre_nom' => PluginControledepartLot::genres()[$lot['genre']] ?? '',
                                   'ticket' => (int) $lot['tickets_id'] > 0 ? Ticket::getFormURLWithID((int) $lot['tickets_id']) : ''],
            'fiches'    => $shown,
            'masques'   => count($rows) - count($shown),
            'demandes'  => $draws,
            'lot_entier' => $lot['genre'] !== 'sav' && count(array_keys(array_column($rows, 'statut'), 'a_verifier', true)) > 1,
            'controles' => $checked,
            'presents'  => count($live),
            'attendus'  => $lot['quantite'] === null ? null : max((int) $lot['quantite'], count($live)),
            // PC contrôlés qui attendent la fin du lot : un responsable peut les vérifier sans attendre.
            'en_attente' => $loose,
            'decision'  => PluginControledepartDecision::pourPlusieurs($rows, $lot['quantite'] === null ? null : (int) $lot['quantite']),
            'recu'      => self::clientRecu($rows, $data['corriger']),
        ];
    }

    /** Client à compléter : ce que l'outil a envoyé, et les clients de GLPI qui y ressemblent. */
    private static function clientRecu(array $rows, bool $corriger): ?array
    {
        foreach ($corriger ? $rows : [] as $f) {
            if (!$f['client_connu'] && ($f['client_code'] ?? '') . ($f['client_nom'] ?? '') !== '') {
                return ['texte' => trim($f['client_code'] . ' ' . $f['client_nom']), 'clients' => PluginControledepartPassage::proposerClients((string) $f['client_code'], (string) $f['client_nom'])];
            }
        }
        return null;
    }

    // ---- Onglet d'un ticket ----------------------------------------------------------------------------------------

    /** @return array<string,mixed> */
    public static function ticket(Ticket $ticket): array
    {
        $id    = $ticket->getID();
        $rows  = array_map(self::resume(...), array_values(array_filter(PluginControledepartDecision::fichesDuTicket($id), self::visible(...))));
        $level = PluginControledepartConfig::niveau('sav', (int) $ticket->fields['entities_id']);
        $none  = PluginControledepartHistorique::lire(['tickets_id' => $id, 'action' => 'aucun_materiel'], 1)[0] ?? null;
        return self::commun() + [
            'tickets_id'  => $id,
            'fiches'      => $rows,
            'niveau'      => $level,
            'ouvert'      => PluginControledepartTicket::estOuvert($id),
            'attendu'     => PluginControledepartTicket::reponseAttendue($id, (int) $ticket->fields['entities_id']) > 0,
            'sans_materiel' => PluginControledepartTicket::sansMateriel($id) ? ($none ?? ['auteur' => '', 'date_creation' => null]) : null,
            'atelier'     => PluginControledepartTicket::estAtelier($id),
            'nouveau'     => PluginControledepartPassage::getFormURL() . '?origine=sav&tickets_id=' . $id,
        ];
    }

    // ---- Nouveau contrôle --------------------------------------------------------------------------------------------

    /**
     * Première page (numéro, client), puis deuxième (liste) quand tout ce qui précède est bon.
     *
     * @param array $in ce qui vient de l'adresse ou du formulaire
     * @return array<string,mixed>
     */
    public static function nouveau(array $in, string $erreur = ''): array
    {
        global $DB;

        $data   = self::commun();
        $text   = static fn(string $k, int $max = 255): string => is_scalar($in[$k] ?? null) ? mb_substr(trim((string) $in[$k]), 0, $max) : '';
        $values = [
            'fiches_id'   => (int) $text('fiches_id'),
            'code'        => $text('code'),
            'sans_numero' => !empty($in['sans_numero']),
            'origine'     => $text('origine') === 'sav' ? 'sav' : 'neuf',
            'tickets_id'  => (int) $text('tickets_id'),
            'entities_id' => $text('entities_id') === '' || (int) $text('entities_id') < 0 ? null : (int) $text('entities_id'),
            'commande'    => $text('commande'),
            'quantite'    => (int) $text('quantite') > 0 ? (int) $text('quantite') : null,
        ];
        $page = $data + ['etape' => 1, 'erreur' => $erreur, 'v' => $values, 'saisie' => $in, 'sav_possible' => true];
        if ($values['fiches_id'] === 0 && empty($in['etape'])) {
            return $page;
        }

        try {
            $page = self::etapeListe($values, $in) + $page;
        } catch (PluginControledepartRefus $e) {
            $page['erreur'] = $erreur !== '' ? $erreur : $e->getMessage();
        }
        if ($page['v']['entities_id'] !== null && !Session::haveAccessToEntity($page['v']['entities_id'])) {
            // Un client hors du périmètre n'est pas repris dans la page : son nom ne se montre pas.
            $page['v']['entities_id'] = null;
        }
        return $page;
    }

    /** @return array<string,mixed> */
    private static function etapeListe(array $v, array $in): array
    {
        global $DB;

        $code = PluginControledepartCode::nettoyer($v['code']);
        $f    = null;
        if ($v['fiches_id'] > 0) {
            $f = PluginControledepartMoteur::fiche($v['fiches_id']);
        } elseif ($code !== '' || !$v['sans_numero']) {
            if (PluginControledepartCode::estBidon($code)) {
                throw new PluginControledepartRefus($code === ''
                    ? __('Scanner ou taper le numéro de série. Si le PC n\'en a pas, choisir « PC sans numéro ».', 'controledepart')
                    : sprintf(__('« %s » n\'est pas un vrai numéro de série. Relire l\'étiquette, ou choisir « PC sans numéro ».', 'controledepart'), $v['code']));
            }
            $f = PluginControledepartMoteur::ficheActive($code);
        }
        $convert = $f !== null && $f['origine'] !== 'sav' && $v['origine'] === 'sav' && $v['fiches_id'] === 0;
        if ($f !== null) {
            $item = new PluginControledepartPassage();
            if (!$item->can((int) $f['id'], READ)) {
                throw new PluginControledepartRefus(__('Ce numéro est déjà suivi chez un client que ce compte ne voit pas. Demander à un responsable.', 'controledepart'));
            }
            if (!in_array($f['statut'], PluginControledepartPassage::ACTIFS, true)) {
                throw new PluginControledepartRefus(sprintf(__('La fiche du PC %s est terminée. Scanner son numéro pour un nouveau contrôle.', 'controledepart'), $f['code']));
            }
            if (!$convert && $v['origine'] === 'sav' && $v['tickets_id'] > 0 && (int) $f['tickets_id'] !== $v['tickets_id'] && (int) $f['tickets_id'] > 0) {
                // Ancien ticket encore ouvert : refusé. Résolu : c'est un nouveau passage, donc une nouvelle fiche.
                $elsewhere = PluginControledepartTicket::dejaAilleurs($f, $v['tickets_id']);
                if ($elsewhere !== '') {
                    throw new PluginControledepartRefus($elsewhere);
                }
                $f = null;
            }
        }

        $more  = [];
        $kept  = '';
        $order = PluginControledepartCode::commande($v['commande']);
        if ($f !== null && !$convert) {
            // Contrôle refait : le client, le bon de commande et le ticket de la fiche restent. Ce qui lui manquait est complété.
            $origine = (string) $f['origine'];
            $entity  = $f['client_connu'] ? (int) $f['entities_id'] : null;
            $level   = (int) $f['niveau_applique'];
            if ($origine === 'sav' && (int) $f['tickets_id'] === 0 && $v['origine'] === 'sav' && $v['tickets_id'] > 0) {
                $entity = (int) PluginControledepartTicket::exiger($v['tickets_id'])->fields['entities_id'];
                $more   = ['tickets_id' => $v['tickets_id'], 'entities_id' => $entity];
            } elseif ($entity === null && $v['entities_id'] !== null && Session::haveAccessToEntity($v['entities_id'])) {
                $entity = $v['entities_id'];
                $more   = ['entities_id' => $entity];
            }
            if (isset($more['entities_id'])) {
                $level = PluginControledepartConfig::niveau($origine, $entity);
            }
            if ($origine === 'neuf' && $f['commande'] === '' && $order !== '') {
                $more['commande'] = $order;
            }
            if (($v['entities_id'] !== null && $v['tickets_id'] === 0 && $entity !== $v['entities_id']) || ($origine === 'neuf' && $order !== '' && $order !== ($more['commande'] ?? $f['commande']))) {
                $kept = sprintf(__('Ce PC a déjà une fiche en cours : client « %1$s »%2$s. Ce qui vient d\'être tapé n\'est pas repris. Pour changer, ouvrir la fiche.', 'controledepart'),
                    PluginControledepartPassage::client($f), $f['commande'] !== '' ? sprintf(__(', bon de commande « %s »', 'controledepart'), $f['commande']) : '');
            }
        } else {
            $origine = $v['origine'];
            $entity  = $v['entities_id'];
            if ($origine === 'sav' && $v['tickets_id'] > 0) {
                $entity = (int) PluginControledepartTicket::exiger($v['tickets_id'])->fields['entities_id'];
            }
            if ($entity === null) {
                throw new PluginControledepartRefus($origine === 'sav' ? __('Indiquer le ticket, ou choisir le client.', 'controledepart') : __('Choisir le client.', 'controledepart'));
            }
            if (!Session::haveAccessToEntity($entity)) {
                throw new PluginControledepartRefus(__('Ce compte n\'a pas accès à ce client. Choisir un autre client.', 'controledepart'));
            }
            $level = PluginControledepartConfig::niveau($origine, $entity);
        }
        if ($level < 2) {
            throw new PluginControledepartRefus(sprintf(__('Pour ce client, le niveau est « %s » : aucun contrôle n\'est à faire ici.', 'controledepart'), PluginControledepartPassage::niveaux()[1]));
        }

        $boss     = $level >= 3 && PluginControledepartResponsable::est();
        $material = $f === null && $code !== '' ? PluginControledepartPassage::materielConnu($code) : null;
        $order    = $f !== null && !$convert ? (string) ($more['commande'] ?? $f['commande']) : $order;
        $lot      = $origine === 'neuf' && $order !== ''
            ? $DB->request(['FROM' => PluginControledepartLot::getTable(), 'WHERE' => ['cle' => 'C|' . ($entity ?? '?') . '|' . $order]])->current()
            : null;
        $typed    = static fn(string $k): string => is_scalar($in[$k] ?? null) ? trim((string) $in[$k]) : '';
        $type     = $typed('type_appareil') ?: ($f['type_appareil'] ?? '') ?: ($material['type'] ?? '');
        if ($f !== null && $f['date_controle'] === null && $typed('type_appareil') === '' && $type === 'autre') {
            $type = '';
        }

        return [
            'etape'   => 2,
            'pc'      => [
                'code'        => $f !== null ? $f['code'] : $code,
                'fiche'       => $f === null ? null : self::resume($f),
                'conversion'  => $convert,
                'origine'     => $origine,
                'origine_nom' => PluginControledepartPassage::origines()[$origine],
                'client'      => $entity === null ? PluginControledepartPassage::client($f ?? ['client_connu' => 0]) : PluginControledepartConfig::client($entity),
                'entities_id' => $entity,
                'commande'    => $order,
                'tickets_id'  => $f !== null && !$convert ? (int) ($more['tickets_id'] ?? $f['tickets_id']) : ($origine === 'sav' ? $v['tickets_id'] : 0),
                'complements' => $more,
                'garde'       => $kept,
                'niveau'      => $level,
                'marque'      => $typed('marque') ?: ($f['marque'] ?? '') ?: ($material['marque'] ?? ''),
                'modele'      => $typed('modele') ?: ($f['modele'] ?? '') ?: ($material['modele'] ?? ''),
                'type'        => in_array($type, PluginControledepartConfig::TYPES, true) ? $type : '',
                'sortie'      => $typed('type_sortie') ?: ($f['type_sortie'] ?? '') ?: 'normal',
                'ouvert'      => $typed('pc_ouvert'),
                'connu'       => $material !== null,
                'lot'         => $lot === null ? null : ['nom' => $lot['name'], 'quantite' => $lot['quantite'],
                    'nb' => countElementsInTable(PluginControledepartPassage::getTable(), ['plugin_controledepart_lots_id' => $lot['id'], 'NOT' => ['statut' => 'clos']])],
                'boss'        => $boss,
                'collegue'    => $boss && PluginControledepartResponsable::aCollegue(),
                'suivant'     => $f === null,
            ],
            'listes'  => self::listesPour($origine, $boss),
            'exclus'  => array_values(array_diff(PluginControledepartConfig::TYPES, PluginControledepartConfig::getList('types_concernes'))),
        ];
    }

    /**
     * Listes possibles pour un PC : la page montre celle du type d'appareil et du type de sortie choisis. Deux choix qui
     * mènent à la même liste n'en font qu'une.
     *
     * @return array<int,array{pour:string,points:array}>
     */
    public static function listesPour(string $origine, bool $boss): array
    {
        $lists = [];
        foreach (['normal', 'rendu_en_etat'] as $sortie) {
            $usage = PluginControledepartListe::usagePour($origine, $sortie, $boss);
            foreach (PluginControledepartConfig::TYPES as $type) {
                $points = PluginControledepartListe::points($usage, $type);
                $key    = md5(json_encode($points));
                $lists[$key] ??= ['pour' => [], 'points' => $points];
                $lists[$key]['pour'][] = "$sortie:$type";
            }
        }
        return array_map(static fn(array $l): array => ['pour' => implode(' ', $l['pour']), 'points' => $l['points']], array_values($lists));
    }

    // ---- Recherche par code --------------------------------------------------------------------------------------------

    /** @return array{url:string,choix:array,code:string,message:string} */
    public static function rechercher(string $brut): array
    {
        global $DB;

        // Cherché chez les clients visibles seulement : le même bon de commande chez un autre client ne gêne pas.
        $found = PluginControledepartCode::reconnaitre($brut, true);
        $rows  = [];
        if ($found['fiches'] !== []) {
            foreach ($DB->request(['FROM' => PluginControledepartPassage::getTable(), 'WHERE' => ['id' => $found['fiches']], 'ORDER' => 'id']) as $row) {
                $rows[] = self::resume($row);
            }
        }
        $lots = array_values(array_unique(array_column($rows, 'plugin_controledepart_lots_id')));
        $url  = match (true) {
            count($rows) === 1                                                                          => $rows[0]['url'],
            $rows !== [] && !$found['ambigu'] && count($lots) === 1 && (int) $lots[0] > 0                => PluginControledepartLot::getFormURLWithID((int) $lots[0]),
            default                                                                                     => '',
        };
        return [
            'url'     => $url,
            'choix'   => $url === '' ? $rows : [],
            'code'    => $found['code'],
            'message' => $rows === []
                ? sprintf(__('Aucun contrôle connu pour « %s ».', 'controledepart'), $found['code'])
                : ($url === '' ? sprintf(__('« %s » correspond à plusieurs PC. Choisir le bon.', 'controledepart'), $found['code']) : ''),
        ];
    }
}
