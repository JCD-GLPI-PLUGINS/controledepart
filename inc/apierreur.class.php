<?php

if (!defined('GLPI_ROOT')) {
    die("Sorry. You can't access this file directly");
}

/** Refus d'un appel extérieur : code HTTP, code d'erreur du contrat, phrase lisible et champ en cause. */
class PluginControledepartApiErreur extends RuntimeException
{
    public function __construct(
        public readonly int $http,
        public readonly string $erreur,
        string $message,
        public readonly string $champ = '',
        public readonly int $attendre = 0,
    ) {
        parent::__construct($message);
    }

    public static function champ(string $champ, string $message, string $erreur = 'champ_invalide'): self
    {
        return new self(422, $erreur, $champ . ' : ' . $message, $champ);
    }
}
