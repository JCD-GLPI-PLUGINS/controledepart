<?php

use Glpi\Exception\Http\AccessDeniedHttpException;

/** Lots : liste native. */

if (!PluginControledepartLot::canView()) {
    throw new AccessDeniedHttpException();
}
Html::header(PluginControledepartLot::getTypeName(2), '', 'management', PluginControledepartMenu::class, 'lot');
Search::show(PluginControledepartLot::class);
Html::footer();
