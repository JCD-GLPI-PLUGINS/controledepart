<?php

/** Lots : liste native. */

if (!PluginControledepartLot::canView()) {
    Html::displayRightError();
}
Html::header(PluginControledepartLot::getTypeName(2), '', 'management', PluginControledepartMenu::class, 'lot');
Search::show(PluginControledepartLot::class);
Html::footer();
