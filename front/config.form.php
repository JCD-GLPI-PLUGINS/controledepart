<?php

use Glpi\Application\View\TemplateRenderer;

/** Réglages : une page, sections courtes, chacune enregistrée à part. */

Session::checkRight(PluginControledepartConfig::$rightname, UPDATE);

$sections = [
    'niveaux'      => [__('Niveaux', 'controledepart'), 'ti-adjustments'],
    'responsables' => [__('Responsables', 'controledepart'), 'ti-user-check'],
    'listes'       => [__('Listes', 'controledepart'), 'ti-list-check'],
    'motifs'       => [__('Motifs de refus', 'controledepart'), 'ti-circle-x'],
    'lots'         => [__('Lots et rappel', 'controledepart'), 'ti-packages'],
    'materiel'     => [__('Matériel et tickets', 'controledepart'), 'ti-device-laptop'],
    'liaisons'     => [__('Liaisons', 'controledepart'), 'ti-plug-connected'],
    'feuille'      => [__('Feuille', 'controledepart'), 'ti-printer'],
    'mails'        => [__('Mails', 'controledepart'), 'ti-mail'],
];
$errors = [];
$key    = '';
$open   = (int) ($_GET['liste'] ?? 0);

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    $section = (string) ($_POST['section'] ?? '');
    $page    = match ($section) {
        'relance' => 'lots', 'correspondances' => 'liaisons', '' => 'mails', default => $section,
    };
    $extra   = [];
    try {
        if (PluginControledepartMailtemplate::handlePost(PluginControledepartNotificationTargetPassage::modeles())) {
            Html::redirect(PluginControledepartConfig::getConfigUrl('mails'));
        }
        if (isset($_POST['cle_creer'])) {
            // Montrée dans cette réponse et nulle part ailleurs : ni session, ni adresse, ni journal.
            $key = PluginControledepartLiaison::creer((string) ($_POST['cle_nom'] ?? ''), (string) ($_POST['cle_type'] ?? ''));
        } elseif (isset($_POST['cle_revoquer'])) {
            PluginControledepartLiaison::revoquer((int) $_POST['cle_revoquer']);
        } elseif (isset($_POST['liste_ajouter'])) {
            $errors = array_filter([PluginControledepartListe::ajouter((string) ($_POST['usage'] ?? ''), (string) ($_POST['type'] ?? ''))]);
        } elseif (isset($_POST['liste_retirer'])) {
            PluginControledepartListe::retirer((int) ($_POST['listes_id'] ?? 0));
        } else {
            $errors = match ($section) {
                'listes'          => PluginControledepartListe::enregistrer((int) ($_POST['listes_id'] ?? 0), $_POST),
                'motifs'          => PluginControledepartListe::enregistrerMotifs($_POST),
                'correspondances' => PluginControledepartCorrespondance::enregistrer($_POST),
                default           => PluginControledepartConfig::saveSection($section, $_POST),
            };
            $open = (int) ($_POST['listes_id'] ?? 0);
        }
    } catch (PluginControledepartRefus $e) {
        $errors = [$e->getMessage()];
    }
    if ($errors === [] && $key === '') {
        Session::addMessageAfterRedirect(htmlescape(__('Réglages enregistrés.', 'controledepart')));
        Html::redirect(PluginControledepartConfig::getConfigUrl($page) . ($open > 0 ? '&liste=' . $open : ''));
    }
} else {
    $page = is_string($_GET['section'] ?? null) ? $_GET['section'] : '';
}
if (!isset($sections[$page])) {
    $page = 'niveaux';
}

$values = [];
foreach (['niveau_neuf', 'niveau_sav', 'transition_fin', 'lot_min', 'lot_pct', 'lot_tous', 'relance_active', 'relance_heures', 'libelle_client', 'entite_defaut',
          'numeros_bidons', 'feuille_active', 'feuille_nom'] as $name) {
    $values[$name] = PluginControledepartConfig::get($name);
}
foreach (['groupes', 'types_concernes', 'tickets_groupes', 'tickets_categories'] as $name) {
    $values[$name] = PluginControledepartConfig::getList($name);
}
if ($errors !== []) {
    // La saisie refusée reste à l'écran, pour les champs simples.
    foreach ($values as $name => $value) {
        if (isset($_POST[$name]) && is_array($_POST[$name]) === is_array($value)) {
            $values[$name] = $_POST[$name];
        }
    }
    $values['transition_fin'] = !empty($_POST['transition_active']) ? (string) ($_POST['transition_fin'] ?? '') : $values['transition_fin'];
}

$data = [
    'web'      => PluginControledepartConfig::webDir(),
    'rev'      => PLUGIN_CONTROLEDEPART_ASSETS_REV,
    'page'     => PluginControledepartConfig::webDir() . '/front/config.form.php',
    'sections' => $sections,
    'section'  => $page,
    'erreurs'  => $errors,
    'v'        => $values,
    'niveaux'  => PluginControledepartPassage::niveaux(),
    'types'    => PluginControledepartListe::types(),
    'responsables' => array_map(getUserName(...), PluginControledepartResponsable::liste()),
];
switch ($page) {
    case 'niveaux':
        $data['exceptions'] = [];
        foreach (PluginControledepartConfig::exceptions() as $id => $levels) {
            $data['exceptions'][$id] = $levels + ['nom' => PluginControledepartConfig::client($id)];
        }
        break;
    case 'responsables':
        $data['remplacants'] = [];
        foreach (PluginControledepartResponsable::remplacants() as $id => $end) {
            $data['remplacants'][$id] = ['nom' => getUserName($id), 'fin' => $end, 'fini' => $end < date('Y-m-d')];
        }
        break;
    case 'listes':
        $data += ['listes' => PluginControledepartListe::pourReglages(), 'usages' => PluginControledepartListe::usages(), 'types_tous' => PluginControledepartListe::types(true),
                  'conseil' => PluginControledepartListe::CONSEIL, 'ouverte' => $open];
        break;
    case 'motifs':
        $data['motifs'] = PluginControledepartListe::motifs(false);
        break;
    case 'liaisons':
        $data += ['cle' => $key, 'outils' => PluginControledepartLiaison::etats(), 'cles' => PluginControledepartLiaison::liste(), 'types_cle' => PluginControledepartLiaison::types(),
                  'correspondances' => PluginControledepartCorrespondance::liste(), 'adresse_api' => PluginControledepartConfig::fullUrl('/api/'),
                  'evenements' => PluginControledepartHistorique::lire(['action' => 'liaison'], 20)];
        break;
    case 'feuille':
        $data['logo'] = PluginControledepartFeuille::logo();
        break;
    case 'mails':
        $data['mails'] = PluginControledepartMailtemplate::card(PluginControledepartNotificationTargetPassage::modeles(), $data['page']);
        break;
}

Html::header(PluginControledepartConfig::getTypeName(), '', 'config', 'plugins');
TemplateRenderer::getInstance()->display('@controledepart/reglages.html.twig', $data);
Html::footer();
