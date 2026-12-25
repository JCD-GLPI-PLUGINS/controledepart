<?php

use Glpi\Application\View\TemplateRenderer;
use Glpi\Exception\Http\AccessDeniedHttpException;

/** « À vérifier » : champ de scan, puis la liste native. Lecture seule. */

if (!PluginControledepartAverifier::canView()) {
    throw new AccessDeniedHttpException();
}

$result = null;
$code   = is_string($_GET['code'] ?? null) ? trim($_GET['code']) : '';
if ($code !== '') {
    $result = PluginControledepartEcran::rechercher($code);
    if ($result['url'] !== '') {
        Html::redirect($result['url']);
    }
}

Html::header(PluginControledepartAverifier::getTypeName(), '', 'management', PluginControledepartMenu::class, 'averifier');
TemplateRenderer::getInstance()->display('@controledepart/scan.html.twig', [
    'web'         => PluginControledepartConfig::webDir(),
    'rev'         => PLUGIN_CONTROLEDEPART_ASSETS_REV,
    'peut_saisir' => PluginControledepartPassage::canCreate(),
    'resultat'    => $result,
    'manque'      => PluginControledepartResponsable::manque(),
]);
unset($_GET['code']);
Search::show(PluginControledepartAverifier::class);
Html::footer();
