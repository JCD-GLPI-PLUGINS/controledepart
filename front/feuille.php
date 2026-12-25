<?php

use Glpi\Application\View\TemplateRenderer;

/** Feuille A4 à imprimer : numéro interne, ou « Bon à partir ». */

$item = new PluginControledepartPassage();
$item->check((int) ($_GET['id'] ?? 0), READ);
$f    = PluginControledepartEcran::resume($item->fields);
$type = ($_GET['type'] ?? '') === 'bon' ? 'bon' : 'numero';
if ($type === 'bon' && !PluginControledepartFeuille::peutPartir($f)) {
    Session::addMessageAfterRedirect(htmlescape(__('Cette feuille n\'est proposée que pour un PC validé, si elle est activée dans les réglages.', 'controledepart')), false, ERROR);
    Html::redirect($f['url']);
}

$lines = [
    [__('Client', 'controledepart'), $f['client']],
    [__('Modèle', 'controledepart'), trim($f['marque'] . ' ' . $f['modele'])],
    [__('Bon de commande', 'controledepart'), $f['commande']],
    [__('Ticket'), (int) $f['tickets_id'] > 0 ? (string) $f['tickets_id'] : ''],
];
if ($type === 'bon') {
    $lines[] = [$f['statut'] === 'force' ? __('Départ forcé par', 'controledepart') : __('Validé par', 'controledepart'), $f['valide_par'] . ', ' . Html::convDateTime($f['date_valide'])];
}
header('Cache-Control: no-store');
TemplateRenderer::getInstance()->display('@controledepart/feuille.html.twig', [
    'type'   => $type,
    'f'      => $f,
    'barres' => PluginControledepartCode::codeBarres((string) $f['code']),
    'lignes' => $lines,
    'nom'    => (string) PluginControledepartConfig::get('feuille_nom'),
    'logo'   => PluginControledepartFeuille::logo(),
]);
