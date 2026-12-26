<?php

/** Enregistre les réglages, puis revient à leur onglet (Configuration → Générale). */

Session::checkRight(PluginControledepartConfig::$rightname, UPDATE);

$errors = [];
$key    = '';
$card   = '';

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    $section = is_string($_POST['section'] ?? null) ? $_POST['section'] : '';
    $list    = (int) ($_POST['listes_id'] ?? 0);
    $card    = match ($section) {
        // La rubrique ouverte à l'écran ; les autres formulaires sont chacun dans la leur.
        'general' => in_array($_POST['onglet'] ?? '', array_keys(PluginControledepartConfig::onglets()), true) ? $_POST['onglet'] : '',
        'listes' => $list > 0 && !isset($_POST['liste_retirer']) ? 'liste-' . $list : 'listes', 'motifs' => 'motifs', 'liaisons' => 'cles', 'correspondances' => 'correspondances', '' => 'mails', default => '',
    };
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
            PluginControledepartListe::retirer($list);
        } else {
            $errors = match ($section) {
                'listes'          => PluginControledepartListe::enregistrer($list, $_POST),
                'motifs'          => PluginControledepartListe::enregistrerMotifs($_POST),
                'correspondances' => PluginControledepartCorrespondance::enregistrer($_POST),
                default           => PluginControledepartConfig::saveSection($section, $_POST),
            };
        }
    } catch (PluginControledepartRefus $e) {
        $errors = [$e->getMessage()];
    }
    if ($errors === [] && $key === '') {
        Session::addMessageAfterRedirect(htmlescape(__('Réglages enregistrés.', 'controledepart')));
        Html::redirect(PluginControledepartConfig::getConfigUrl($card));
    }
} elseif (Session::haveRight('config', READ)) {
    Html::redirect(PluginControledepartConfig::getConfigUrl());
}

// Une saisie refusée, une clé tout juste créée, ou un profil sans droit sur Configuration → Générale : la page seule.
Html::header(PluginControledepartConfig::getTypeName(), '', 'config', 'config');
PluginControledepartConfig::afficher($errors, $key, $card);
Html::footer();
