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
if ($values['transition_fin'] < date('Y-m-d')) {
    // Finie : la case se décoche, et le prochain enregistrement oublie la date.
    $values['transition_fin'] = '';
}
foreach (['groupes', 'types_concernes', 'tickets_groupes', 'tickets_categories'] as $name) {
    $values[$name] = PluginControledepartConfig::getList($name);
}
if ($errors !== []) {
    // La saisie refusée reste à l'écran : ici les champs simples, plus bas les lignes.
    foreach ($values as $name => $value) {
        if (isset($_POST[$name]) && is_array($_POST[$name]) === is_array($value)) {
            $values[$name] = $_POST[$name];
        }
    }
    $values['transition_fin'] = !empty($_POST['transition_active']) ? (string) ($_POST['transition_fin'] ?? '') : $values['transition_fin'];
}

/** Lignes tapées dans un tableau que l'enregistrement vient de refuser, dans leur ordre à l'écran ; null sinon. */
$typed = static function (string $section, string $name) use ($errors): ?array {
    if ($errors === [] || ($_POST['section'] ?? '') !== $section || !is_array($_POST[$name] ?? null)) {
        return null;
    }
    $rows = array_values(array_filter($_POST[$name], is_array(...)));
    $rows = array_map(static fn(array $row): array => array_filter($row, is_scalar(...)), $rows);
    usort($rows, static fn(array $a, array $b): int => (int) ($a['rang'] ?? 0) <=> (int) ($b['rang'] ?? 0));
    return $rows;
};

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
        $lines = $typed('niveaux', 'exceptions');
        foreach ($lines === null ? PluginControledepartConfig::exceptions() : [] as $id => $levels) {
            $data['exceptions'][$id] = $levels + ['nom' => PluginControledepartConfig::client($id)];
        }
        foreach ($lines ?? [] as $line) {
            $id = (int) ($line['entities_id'] ?? -1);
            if ($id >= 0 && empty($line['retirer']) && Session::haveAccessToEntity($id)) {
                $data['exceptions'][$id] = ['neuf' => (int) ($line['neuf'] ?? 0), 'sav' => (int) ($line['sav'] ?? 0), 'nom' => PluginControledepartConfig::client($id)];
            }
        }
        break;
    case 'responsables':
        $data['remplacants'] = [];
        $lines  = $typed('responsables', 'remplacants');
        $people = $lines === null ? PluginControledepartResponsable::remplacants()
            : array_column(array_map(static fn(array $l): array => $l + ['users_id' => 0, 'date_fin' => ''], $lines), 'date_fin', 'users_id');
        foreach ($people as $id => $end) {
            if ((int) $id > 0) {
                $data['remplacants'][(int) $id] = ['nom' => getUserName((int) $id), 'fin' => $end, 'fini' => $end !== '' && $end < date('Y-m-d')];
            }
        }
        break;
    case 'listes':
        $data += ['listes' => PluginControledepartListe::pourReglages(), 'usages' => PluginControledepartListe::usages(), 'types_tous' => PluginControledepartListe::types(true),
                  'conseil' => PluginControledepartListe::CONSEIL, 'ouverte' => $open];
        $lines = $typed('listes', 'points');
        foreach ($data['listes'] as $i => $list) {
            if ($lines !== null && (int) $list['id'] === $open) {
                $data['listes'][$i]['points'] = array_map(static fn(array $l): array => ['id' => (int) ($l['id'] ?? 0), 'libelle' => (string) ($l['libelle'] ?? ''),
                    'obligatoire' => empty($l['obligatoire']) ? 0 : 1, 'is_active' => empty($l['is_active']) ? 0 : 1], $lines);
            }
        }
        break;
    case 'motifs':
        $lines = $typed('motifs', 'motifs');
        $data['motifs'] = $lines === null ? PluginControledepartListe::motifs(false)
            : array_map(static fn(array $l): array => ['id' => (int) ($l['id'] ?? 0), 'name' => (string) ($l['name'] ?? ''),
                'avec_texte' => empty($l['avec_texte']) ? 0 : 1, 'is_active' => empty($l['is_active']) ? 0 : 1], $lines);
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
