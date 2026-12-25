<?php

use Glpi\Exception\Http\AccessDeniedHttpException;

/** Tous les contrôles : liste native. */

if (!PluginControledepartPassage::canView()) {
    throw new AccessDeniedHttpException();
}
Html::header(PluginControledepartPassage::getTypeName(2), '', 'management', PluginControledepartMenu::class, 'fiche');
Search::show(PluginControledepartPassage::class);
Html::footer();
