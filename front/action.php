<?php

/**
 * Toutes les actions des fiches et des lots, une par bouton. En POST seulement ; GLPI vérifie le jeton de la page avant
 * d'arriver ici. Chaque droit est revu ici ou dans le moteur, jamais supposé d'après ce que la page montrait.
 */

if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
    Html::redirect(PluginControledepartAverifier::getSearchURL());
}

$int    = static fn(string $key): int => is_scalar($_POST[$key] ?? null) ? (int) $_POST[$key] : 0;
$text   = static fn(string $key): string => is_scalar($_POST[$key] ?? null) ? trim((string) $_POST[$key]) : '';
$refuse = static fn() => throw new PluginControledepartRefus(__('Ce compte n\'a pas le droit de faire cette action. Demander à un responsable ou à un administrateur.', 'controledepart'));

$fiche = static function (int $id) use ($refuse): array {
    $item = new PluginControledepartPassage();
    if (!$item->can($id, READ)) {
        $refuse();
    }
    return $item->fields;
};
$lot = static function (int $id) use ($refuse): array {
    $item = new PluginControledepartLot();
    if (!$item->can($id, READ)) {
        $refuse();
    }
    return $item->fields;
};
$enter   = static fn() => PluginControledepartPassage::canCreate() ?: $refuse();
$correct = static fn() => PluginControledepartPassage::peutCorriger() ?: $refuse();
$client  = static function (string $value) use ($refuse): int {
    if ($value === '' || (int) $value < 0) {
        throw new PluginControledepartRefus(__('Choisir le client.', 'controledepart'));
    }
    return Session::haveAccessToEntity((int) $value) ? (int) $value : $refuse();
};
/** PC d'un lot visés par l'action : la personne a le droit de les voir tous, ou rien ne se fait. Un PC déjà parti ne gêne pas. */
$du_lot = static fn(int $id, array $statuts = PluginControledepartPassage::ACTIFS): array => array_map(
    static fn(array $f): int => (int) $fiche((int) $f['id'])['id'],
    array_values(array_filter(PluginControledepartDecision::actuelles(PluginControledepartMoteur::fichesDuLot((int) $lot($id)['id'])), static fn(array $f): bool => in_array($f['statut'], $statuts, true)))
);

$message = '';
$suite   = '';
try {
    switch ($text('action')) {
        case 'valider':
            if ($int('fiches_id') > 0) {
                $fiche($int('fiches_id'));
            } else {
                $row = $GLOBALS['DB']->request(['SELECT' => 'lots_id', 'FROM' => PluginControledepartSchema::PREFIX . 'tirages', 'WHERE' => ['id' => $int('tirages_id')]])->current();
                $du_lot((int) ($row['lots_id'] ?? 0), ['a_verifier']);
            }
            $seen    = array_map('intval', is_array($_POST['vus'] ?? null) ? $_POST['vus'] : []);
            $small   = is_array($_POST['petites'] ?? null) ? $_POST['petites'] : [];
            $count   = PluginControledepartMoteur::valider($int('fiches_id'), $int('tirages_id'), $seen, $small);
            $message = sprintf(_n('%d PC validé.', '%d PC validés.', $count, 'controledepart'), $count);
            break;

        case 'refuser':
            $f   = $fiche($int('fiches_id'));
            // Tout le lot est refusé avec lui.
            $ids = $f['origine'] !== 'sav' && (int) $f['plugin_controledepart_lots_id'] > 0
                ? $du_lot((int) $f['plugin_controledepart_lots_id'], ['a_verifier'])
                : [(int) $f['id']];
            $count   = PluginControledepartMoteur::refuser($int('fiches_id'), $int('motifs_id'), $text('precision'));
            $message = sprintf(_n('%d PC refusé, à recontrôler.', '%d PC refusés, à recontrôler.', $count, 'controledepart'), $count);
            $unknown = PluginControledepartMoteur::sansCompte($ids);
            if ($unknown !== []) {
                $message .= ' ' . sprintf(__('Aucun mail pour %s : ce nom n\'est relié à aucun compte GLPI. Prévenir la personne directement.', 'controledepart'), implode(', ', $unknown));
            }
            break;

        case 'forcer':
            if ($int('lots_id') > 0) {
                $ids = $du_lot($int('lots_id'));
            } else {
                $f   = $fiche($int('fiches_id'));
                $ids = [(int) $f['id']];
                PluginControledepartResponsable::exiger();
                PluginControledepartPasserelle::garderBonsDuPc(PluginControledepartMoteur::fiche($ids[0]));
            }
            $count   = PluginControledepartMoteur::forcer($ids, $text('motif'), $text('precision'));
            $message = sprintf(_n('Départ forcé pour %d PC.', 'Départ forcé pour %d PC.', $count, 'controledepart'), $count);
            break;

        case 'creer_forcer':
            // Mêmes vérifications que « Nouveau contrôle » : ticket visible, client accessible, fiche en cours.
            $screen = PluginControledepartEcran::nouveau(['etape' => 2] + $_POST);
            if ($screen['etape'] !== 2) {
                throw new PluginControledepartRefus($screen['erreur']);
            }
            if (!in_array($text('type_appareil'), PluginControledepartConfig::TYPES, true)) {
                throw new PluginControledepartRefus(__("Choisir le type d'appareil.", 'controledepart'));
            }
            $pc      = $screen['pc'];
            $id      = PluginControledepartMoteur::creerEtForcer(
                ['code' => $screen['v']['code'], 'sans_numero' => $screen['v']['sans_numero'], 'origine' => $pc['origine'], 'tickets_id' => $pc['tickets_id'],
                 'entities_id' => $pc['entities_id'], 'commande' => $pc['commande'], 'type_appareil' => $text('type_appareil')],
                $text('motif'),
                $text('precision')
            );
            $suite   = PluginControledepartPassage::getFormURLWithID($id);
            $message = __('Fiche créée, départ forcé.', 'controledepart');
            break;

        case 'clore':
            $fiche($int('fiches_id'));
            PluginControledepartMoteur::clore($int('fiches_id'), $text('motif'));
            $message = __('Fiche fermée.', 'controledepart');
            break;

        case 'annuler_validation':
            $fiche($int('fiches_id'));
            PluginControledepartMoteur::annulerValidation($int('fiches_id'), $text('raison'));
            $message = __('Validation annulée.', 'controledepart');
            break;

        case 'depart':
            $enter();
            $f = $fiche($int('fiches_id'));
            if (!in_array($text('mode'), ['technicien', 'transporteur'], true)) {
                throw new PluginControledepartRefus(__('Indiquer comment le PC est parti.', 'controledepart'));
            }
            // Lu avant le verrou : un PDF peut être long à lire.
            $wrong = PluginControledepartPasserelle::bonsDifferents(PluginControledepartMoteur::fiche((int) $f['id']));
            // Relu sous le verrou : la validation a pu être annulée depuis l'affichage.
            PluginControledepartMoteur::executer(static function () use ($f, $text, $wrong): void {
                $now = PluginControledepartDecision::pourFiche(PluginControledepartMoteur::fiche((int) $f['id']));
                if ($wrong !== [] && $now['motif'] === 'valide') {
                    // Validé, mais son bon porte le numéro d'un autre PC : même règle que pour une signature.
                    $now = PluginControledepartDecision::avecBon(PluginControledepartMoteur::fiche((int) $f['id']), 'different', implode(', ', $wrong));
                }
                if (!$now['autorise'] || ($f['type_sortie'] === 'envoi_constructeur' && $text('mode') !== 'transporteur' && $now['niveau'] >= 3)) {
                    throw new PluginControledepartRefus($now['message']);
                }
                PluginControledepartMoteur::enregistrerSortie([(int) $f['id']], ['source' => 'glpi', 'mode' => $text('mode')], [(int) $f['id'] => $now]);
            });
            $message = __('Départ enregistré.', 'controledepart');
            break;

        case 'annuler_depart':
            $fiche($int('fiches_id'));
            PluginControledepartMoteur::annulerDepart($int('fiches_id'), $text('raison'));
            $message = __('Départ annulé.', 'controledepart');
            break;

        case 'sortir_du_lot':
            $fiche($int('fiches_id'));
            PluginControledepartMoteur::sortirDuLot($int('fiches_id'));
            $message = __('PC sorti du lot.', 'controledepart');
            break;

        case 'dossier':
            $correct();
            $fiche($int('fiches_id'));
            $values = [];
            foreach (['commande', 'marque', 'modele'] as $key) {
                if (isset($_POST[$key])) {
                    $values[$key] = $text($key);
                }
            }
            if ($int('tickets_id') > 0) {
                // SAV saisi sans ticket : il prend celui-ci, et son client.
                $values = ['tickets_id' => $int('tickets_id'), 'entities_id' => (int) PluginControledepartTicket::exiger($int('tickets_id'))->fields['entities_id']] + $values;
            } elseif (isset($_POST['entities_id']) && $text('entities_id') !== '' && $int('entities_id') >= 0) {
                $values['entities_id'] = $client($text('entities_id'));
            }
            PluginControledepartMoteur::modifierDossier($int('fiches_id'), $values);
            $message = __('Fiche corrigée.', 'controledepart');
            break;

        case 'numero':
            $correct();
            $fiche($int('fiches_id'));
            PluginControledepartMoteur::changerNumero($int('fiches_id'), $text('code'));
            $message = __('Numéro corrigé.', 'controledepart');
            break;

        case 'bon_ajouter':
            $correct();
            $f   = $fiche($int('fiches_id'));
            // Un bon arrive parfois après le départ : les PC partis le prennent aussi.
            $ids = !empty($_POST['tout_le_lot']) && (int) $f['plugin_controledepart_lots_id'] > 0
                ? array_unique([(int) $f['id'], ...$du_lot((int) $f['plugin_controledepart_lots_id'], [...PluginControledepartPassage::ACTIFS, 'parti'])]) : [(int) $f['id']];
            if (mb_strlen($text('numero')) > PluginControledepartBon::MAX) {
                throw new PluginControledepartRefus(sprintf(__('Indiquer le numéro du bon de livraison (%d caractères au plus).', 'controledepart'), PluginControledepartBon::MAX));
            }
            PluginControledepartBon::rattacher($ids, $text('numero'));
            $message = sprintf(_n('Bon de livraison rattaché à %d PC.', 'Bon de livraison rattaché à %d PC.', count($ids), 'controledepart'), count($ids));
            break;

        case 'bon_retirer':
            $correct();
            $fiche(PluginControledepartBon::fiche($int('bons_id')));
            PluginControledepartBon::detacher($int('bons_id'));
            $message = __('Bon de livraison retiré.', 'controledepart');
            break;

        case 'verifier_maintenant':
            $du_lot($int('lots_id'), ['a_verifier']);
            PluginControledepartMoteur::verifierMaintenant($int('lots_id'));
            break;

        case 'terminer_lot':
            $enter();
            $lot($int('lots_id'));
            PluginControledepartMoteur::terminerLot($int('lots_id'));
            $message = __('Lot terminé.', 'controledepart');
            break;

        case 'quantite':
            $enter();
            $lot($int('lots_id'));
            PluginControledepartMoteur::changerQuantite($int('lots_id'), $int('quantite'));
            $message = __('Quantité enregistrée.', 'controledepart');
            break;

        case 'completer_client':
            $correct();
            $lot($int('lots_id'));
            $one = array_values(PluginControledepartMoteur::fichesDuLot($int('lots_id')))[0] ?? null;
            PluginControledepartMoteur::completerClient($int('lots_id'), $client($text('entities_id')));
            $message = __('Client enregistré.', 'controledepart');
            // Avec leur vrai client, les PC sont dans un autre lot : la page suit.
            $new = $one === null ? 0 : (int) PluginControledepartMoteur::fiche((int) $one['id'])['plugin_controledepart_lots_id'];
            if ($new > 0 && $new !== $int('lots_id')) {
                $suite = PluginControledepartLot::getFormURLWithID($new);
            }
            break;

        case 'sans_materiel':
            $enter();
            $ticket = new Ticket();
            if (!$ticket->can($int('tickets_id'), READ)) {
                $refuse();
            }
            PluginControledepartTicket::declarerSansMateriel($int('tickets_id'));
            $message = __('Aucun matériel concerné : réponse enregistrée.', 'controledepart');
            break;

        case 'sans_materiel_annuler':
            $enter();
            $ticket = new Ticket();
            if (!$ticket->can($int('tickets_id'), READ)) {
                $refuse();
            }
            PluginControledepartTicket::annulerSansMateriel($int('tickets_id'));
            break;

        default:
            throw new PluginControledepartRefus(__('Action inconnue. Recharger la page, puis recommencer.', 'controledepart'));
    }
    if ($message !== '') {
        Session::addMessageAfterRedirect(htmlescape($message));
    }
} catch (PluginControledepartRefus $e) {
    Session::addMessageAfterRedirect(htmlescape($e->getMessage()), false, ERROR);
}

if ($suite !== '') {
    Html::redirect($suite);
}
// Le lot a pu disparaître (dernier PC sorti) : retour à la liste.
$lots_id = $int('lots_id');
if ($lots_id > 0 && countElementsInTable(PluginControledepartLot::getTable(), ['id' => $lots_id]) === 0) {
    Html::redirect(PluginControledepartLot::getSearchURL());
}
Html::back();
