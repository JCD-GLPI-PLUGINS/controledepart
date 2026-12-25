<?php

if (!defined('GLPI_ROOT')) {
    die("Sorry. You can't access this file directly");
}

/**
 * Action refusée par une règle du plugin. Son message est écrit pour la personne à l'écran : il dit ce qui se passe et
 * quoi faire. Toute autre exception est une panne, journalisée et montrée sans détail.
 */
class PluginControledepartRefus extends RuntimeException
{
}
