<?php

if (!defined('GLPI_ROOT')) {
    die("Sorry. You can't access this file directly");
}

/**
 * Feuilles A4 à imprimer : le numéro interne d'un PC sans étiquette, et « Bon à partir », facultative. Un papier
 * n'autorise jamais rien : seul l'état de la fiche compte.
 */
class PluginControledepartFeuille
{
    private const LOGO_MAX = 2 * 1024 * 1024;

    private const LOGO_TYPES = [IMAGETYPE_PNG => 'png', IMAGETYPE_JPEG => 'jpg', IMAGETYPE_WEBP => 'webp', IMAGETYPE_GIF => 'gif'];

    public static function peutPartir(array $f): bool
    {
        return (bool) PluginControledepartConfig::get('feuille_active') && in_array($f['statut'], ['valide', 'force'], true);
    }

    /** Logo choisi dans les réglages, en image intégrée à la page : pas de lien vers un document protégé. */
    public static function logo(): string
    {
        $document = new Document();
        $id       = (int) PluginControledepartConfig::get('feuille_logo');
        if ($id <= 0 || !$document->getFromDB($id)) {
            return '';
        }
        $path = GLPI_DOC_DIR . '/' . $document->fields['filepath'];
        $size = is_file($path) ? @getimagesize($path) : false;
        return $size !== false && isset(self::LOGO_TYPES[$size[2]]) ? 'data:' . $size['mime'] . ';base64,' . base64_encode((string) file_get_contents($path)) : '';
    }

    /** Logo retiré ou remplacé, plugin désinstallé : son document ne reste pas dans GLPI, sauf s'il sert ailleurs. */
    public static function effacerLogo(): void
    {
        $id = (int) PluginControledepartConfig::get('feuille_logo');
        PluginControledepartConfig::set(['feuille_logo' => 0]);
        if ($id > 0 && countElementsInTable('glpi_documents_items', ['documents_id' => $id]) === 0) {
            (new Document())->delete(['id' => $id], true);
        }
    }

    /** @return string[] erreurs */
    public static function enregistrerLogo(array $post): array
    {
        if (!empty($post['logo_retirer'])) {
            self::effacerLogo();
        }
        $file = $_FILES['logo'] ?? null;
        if (!is_array($file) || !is_string($file['tmp_name'] ?? null) || ($file['error'] ?? UPLOAD_ERR_NO_FILE) === UPLOAD_ERR_NO_FILE) {
            return [];
        }
        $size = $file['error'] === UPLOAD_ERR_OK && is_uploaded_file($file['tmp_name']) ? @getimagesize($file['tmp_name']) : false;
        if ($size === false || !isset(self::LOGO_TYPES[$size[2]]) || filesize($file['tmp_name']) > self::LOGO_MAX) {
            return [__('Logo : choisir une image PNG, JPG, GIF ou WebP de 2 Mo au plus.', 'controledepart')];
        }
        $name = uniqid('controledepart', true) . '_logo.' . self::LOGO_TYPES[$size[2]];
        if (!move_uploaded_file($file['tmp_name'], GLPI_TMP_DIR . '/' . $name)) {
            return [__('Le logo n\'a pas pu être enregistré. Recommencer, puis prévenir un administrateur.', 'controledepart')];
        }
        $id = (int) (new Document())->add(['name' => __('Logo de la feuille « Bon à partir »', 'controledepart'), 'entities_id' => 0, 'is_recursive' => 1, '_filename' => [$name]]);
        if ($id <= 0) {
            return [__('GLPI n\'accepte pas ce type d\'image. Choisir une autre image, ou autoriser ce type dans Configuration › Intitulés › Types de document.', 'controledepart')];
        }
        self::effacerLogo();
        PluginControledepartConfig::set(['feuille_logo' => $id]);
        return [];
    }
}
