<?php

/** Tous les contrôles : liste native. */

if (!PluginControledepartPassage::canView()) {
    Html::displayRightError();
}
Html::header(PluginControledepartPassage::getTypeName(2), '', 'management', PluginControledepartMenu::class, 'fiche');
Search::show(PluginControledepartPassage::class);
Html::footer();
