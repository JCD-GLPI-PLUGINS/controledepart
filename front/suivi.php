<?php

use Glpi\Application\View\TemplateRenderer;
use Glpi\Exception\Http\AccessDeniedHttpException;

/** Suivi : des nombres, chacun ouvre la liste native qui le compose. */

if (!PluginControledepartSuivi::canView()) {
    throw new AccessDeniedHttpException();
}
$days = (int) ($_GET['jours'] ?? 30);
Html::header(PluginControledepartSuivi::getTypeName(), '', 'management', PluginControledepartMenu::class, 'suivi');
TemplateRenderer::getInstance()->display('@controledepart/suivi.html.twig', PluginControledepartSuivi::donnees(in_array($days, PluginControledepartSuivi::PERIODES, true) ? $days : 30));
Html::footer();
