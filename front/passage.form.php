<?php

use Glpi\Application\View\TemplateRenderer;
use Glpi\Exception\Http\AccessDeniedHttpException;

/**
 * Avec un identifiant : la fiche d'un PC. Sans : « Nouveau contrôle », ou contrôle refait (`refaire`).
 * Une adresse ne change jamais rien : seul l'envoi du formulaire enregistre un contrôle.
 */

$error = '';
if (isset($_POST['controler'])) {
    if (!PluginControledepartPassage::canCreate()) {
        throw new AccessDeniedHttpException();
    }
    try {
        // Mêmes vérifications qu'à l'affichage : ticket visible, client accessible, fiche en cours.
        $screen = PluginControledepartEcran::nouveau($_POST);
        if ($screen['etape'] !== 2) {
            throw new PluginControledepartRefus($screen['erreur']);
        }
        $pc     = $screen['pc'];
        $values = array_intersect_key($_POST, array_flip(['type_appareil', 'type_sortie', 'pc_ouvert', 'marque', 'modele', 'reponses', 'collegue']));
        if ($pc['fiche'] !== null && !$pc['conversion']) {
            $values += ['fiches_id' => (int) $pc['fiche']['id']] + $pc['complements'];
        } else {
            $values += ['code' => $pc['conversion'] ? $pc['code'] : $screen['v']['code'], 'sans_numero' => $screen['v']['sans_numero'], 'origine' => $pc['origine'],
                        'tickets_id' => $pc['tickets_id'], 'entities_id' => $pc['entities_id'], 'commande' => $pc['commande'], 'quantite' => $screen['v']['quantite']];
        }
        if (!in_array($values['type_appareil'] ?? '', PluginControledepartConfig::TYPES, true)) {
            throw new PluginControledepartRefus(__("Choisir le type d'appareil.", 'controledepart'));
        }
        $next = !empty($_POST['suivant']);
        $f    = PluginControledepartMoteur::controler($values + ['source' => 'glpi', 'attendre' => $next]);
        if ($f === null) {
            throw new PluginControledepartRefus(__('Pour ce client, aucun contrôle n\'est à faire.', 'controledepart'));
        }
        $alone = $f['statut'] === 'a_verifier' && PluginControledepartResponsable::manque();
        $lot   = new PluginControledepartLot();
        // Sans quantité, le plugin ne sait pas quand le lot est complet : une personne le dit.
        $endless = !$alone && $f['statut'] === 'a_verifier' && PluginControledepartMoteur::fiche((int) $f['id'])['date_demande'] === null
            && $lot->getFromDB((int) $f['plugin_controledepart_lots_id']) && $lot->fields['quantite'] === null;
        Session::addMessageAfterRedirect(htmlescape($alone ? sprintf(__('%s : contrôle enregistré, mais aucun responsable actif ne peut le valider. Prévenir un administrateur.', 'controledepart'), $f['code']) : match ($f['statut']) {
            'valide'     => sprintf(__('%s : validé.', 'controledepart'), $f['code']),
            'a_verifier' => $endless ? sprintf(__('%s : contrôle enregistré. Quand tous les PC sont contrôlés, ouvrir le lot et choisir « Lot terminé » : la demande part alors.', 'controledepart'), $f['code'])
                : ($f['date_demande'] !== null || PluginControledepartMoteur::fiche((int) $f['id'])['date_demande'] !== null
                ? sprintf(__('%s : contrôle enregistré, les responsables sont prévenus.', 'controledepart'), $f['code'])
                : sprintf(__('%s : contrôle enregistré. La demande part quand le lot est complet.', 'controledepart'), $f['code'])),
            'controle'   => sprintf(__('%s : contrôle enregistré, le PC peut partir.', 'controledepart'), $f['code']),
            default      => PluginControledepartDecision::enDefaut($f)
                ? sprintf(__('%s : contrôle enregistré, mais un point ne va pas. Corriger le PC, puis refaire le contrôle.', 'controledepart'), $f['code'])
                : __('Contrôle enregistré.', 'controledepart') . ' ' . PluginControledepartDecision::pourFiche($f)['message'],
        }) . ($endless ? ' <a href="' . htmlescape(PluginControledepartLot::getFormURLWithID($lot->getID())) . '">' . htmlescape(__('Ouvrir le lot', 'controledepart')) . '</a>' : ''), false, !$alone && in_array($f['statut'], ['valide', 'a_verifier', 'controle'], true) ? INFO : WARNING);
        Html::redirect($next && !$f['numero_interne']
            ? PluginControledepartPassage::getFormURL() . '?' . http_build_query(array_filter([
                'origine'     => $f['origine'],
                'tickets_id'  => (int) $f['tickets_id'] ?: null,
                'entities_id' => $f['origine'] === 'sav' && (int) $f['tickets_id'] > 0 ? null : $f['entities_id'],
                'commande'    => $f['commande'] ?: null,
            ], static fn($value): bool => $value !== null))
            : PluginControledepartPassage::getFormURLWithID((int) $f['id']));
    } catch (PluginControledepartRefus $e) {
        // La saisie reste à l'écran.
        $error = $e->getMessage();
    }
}

$id = (int) ($_GET['id'] ?? 0);
if ($id > 0 && $error === '') {
    PluginControledepartPassage::displayFullPageForItem($id, ['management', PluginControledepartMenu::class, 'fiche']);
    return;
}

if (!PluginControledepartPassage::canCreate()) {
    throw new AccessDeniedHttpException();
}
// Aucune réponse ne vient de l'adresse : un favori ne coche pas les points d'avance.
$input = $_POST !== [] ? $_POST : array_diff_key($_GET, ['reponses' => 1, 'pc_ouvert' => 1]);
if (isset($input['refaire'])) {
    $input['fiches_id'] = (int) $input['refaire'];
}
Html::header(__('Nouveau contrôle', 'controledepart'), '', 'management', PluginControledepartMenu::class, 'fiche');
TemplateRenderer::getInstance()->display('@controledepart/nouveau.html.twig', PluginControledepartEcran::nouveau($input, $error));
Html::footer();
