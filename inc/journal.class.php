<?php

if (!defined('GLPI_ROOT')) {
    die("Sorry. You can't access this file directly");
}

/** Pannes : gardées dans les journaux de GLPI, jamais montrées à l'écran ni renvoyées à un outil extérieur. */
class PluginControledepartJournal
{
    public static function panne(Throwable $e): void
    {
        \Glpi\Error\ErrorHandler::logCaughtException($e);
    }

    /** Une ligne dans files/_log/controledepart.log. Jamais de clé, ni de contenu reçu. */
    public static function noter(string $line): void
    {
        Toolbox::logInFile('controledepart', $line . "\n", true);
    }
}
