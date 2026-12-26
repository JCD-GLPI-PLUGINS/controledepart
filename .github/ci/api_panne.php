<?php

/**
 * Appel de l'API qui dépasse la mémoire permise : la réponse doit rester du JSON, « erreur_interne », sans détail.
 *
 * Usage : php api_panne.php <dossier GLPI>, la sortie est la réponse.
 */

$glpi = rtrim($argv[1] ?? '', '/');
chdir($glpi);
require "$glpi/vendor/autoload.php";
$kernel = new \Glpi\Kernel\Kernel(); // GLPI 12 le relit sous ce nom
$kernel->boot();

global $DB;
$DB = new class extends DB {
    public function doQuery($query): mysqli_result|true // signature de GLPI 12
    {
        return str_repeat('x', 1 << 40);
    }
};
$_SERVER['REQUEST_METHOD'] = 'GET';
$_SERVER['REMOTE_ADDR']    = '127.0.0.1';
PluginControledepartApi::servir('ping');
