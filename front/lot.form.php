<?php

/** Page d'un lot. Les actions passent par action.php. */

PluginControledepartLot::displayFullPageForItem((int) ($_GET['id'] ?? 0), ['management', PluginControledepartMenu::class, 'lot']);
