<?php

if (!defined('GLPI_ROOT')) {
    die("Sorry. You can't access this file directly");
}

/**
 * Droits de profil : voir et saisir, voir le suivi, configurer. Valider et forcer ne sont pas des droits de profil : ils
 * viennent des responsables choisis dans les réglages.
 */
class PluginControledepartProfile extends Profile
{
    public static string $rightname = 'profile';

    public static function getTypeName($nb = 0)
    {
        return __('Contrôle départ', 'controledepart');
    }

    /** @return array<int,array<string,mixed>> */
    public static function getAllRights(): array
    {
        return [
            [
                'itemtype' => PluginControledepartPassage::class,
                'label'    => __('Contrôles', 'controledepart'),
                'field'    => 'plugin_controledepart',
                'rights'   => [
                    READ   => __('Read'),
                    CREATE => ['short' => __('Saisir', 'controledepart'), 'long' => __('Saisir un contrôle', 'controledepart')],
                    UPDATE => ['short' => __('Corriger', 'controledepart'), 'long' => __('Corriger le client, le bon de commande ou le numéro', 'controledepart')],
                ],
            ],
            [
                'itemtype' => PluginControledepartSuivi::class,
                'label'    => __('Suivi', 'controledepart'),
                'field'    => 'plugin_controledepart_suivi',
                'rights'   => [READ => __('Read')],
            ],
            [
                'itemtype' => PluginControledepartConfig::class,
                'label'    => __('Setup'),
                'field'    => 'plugin_controledepart_config',
                'rights'   => [UPDATE => __('Update')],
            ],
        ];
    }

    public function getTabNameForItem(CommonGLPI $item, $withtemplate = 0)
    {
        if ($item instanceof Profile && $item->getID() > 0 && ($item->fields['interface'] ?? '') === 'central') {
            return self::createTabEntry(self::getTypeName(), 0, null, PluginControledepartConfig::getIcon());
        }
        return '';
    }

    public static function displayTabContentForItem(CommonGLPI $item, $tabnum = 1, $withtemplate = 0)
    {
        if (!$item instanceof Profile) {
            return false;
        }
        $canedit = Session::haveRight('profile', UPDATE);
        $profile = new Profile();
        $profile->getFromDB($item->getID());

        echo '<div class="spaced">';
        if ($canedit) {
            echo '<form method="post" action="' . htmlescape(Profile::getFormURL()) . '">';
        }
        $profile->displayRightsChoiceMatrix(self::getAllRights(), [
            'canedit'       => $canedit,
            'default_class' => 'tab_bg_2',
            'title'         => self::getTypeName(),
        ]);
        echo '<p class="text-muted"><i class="ti ti-info-circle me-1"></i>'
            . htmlescape(__('Valider, refuser et forcer ne se règlent pas ici : ces actions viennent des responsables, choisis dans la configuration du plugin.', 'controledepart')) . '</p>';
        if ($canedit) {
            echo Html::hidden('id', ['value' => $item->getID()]);
            echo Html::submit(_sx('button', 'Save'), ['name' => 'update', 'class' => 'btn btn-primary']);
            Html::closeForm();
        }
        echo '</div>';
        return true;
    }

    /** @return string[] */
    private static function names(): array
    {
        return array_column(self::getAllRights(), 'field');
    }

    /**
     * Droits créés à 0 pour tous les profils ; le profil qui configure GLPI les reçoit tous. Rejouable : un droit déjà
     * réglé ne change pas.
     */
    public static function installRights(): void
    {
        global $DB;

        $known = [];
        foreach ($DB->request(['SELECT' => 'name', 'DISTINCT' => true, 'FROM' => 'glpi_profilerights', 'WHERE' => ['name' => self::names()]]) as $row) {
            $known[] = $row['name'];
        }
        $new = array_diff(self::names(), $known);
        if ($new === []) {
            return;
        }
        ProfileRight::addProfileRights(array_values($new));
        foreach ($DB->request([
            'SELECT' => 'profiles_id',
            'FROM'   => 'glpi_profilerights',
            'WHERE'  => ['name' => 'config', new \Glpi\DBAL\QueryExpression('(`rights` & ' . UPDATE . ') > 0')],
        ]) as $row) {
            $values = [];
            foreach (self::getAllRights() as $right) {
                if (in_array($right['field'], $new, true)) {
                    $values[$right['field']] = array_sum(array_keys($right['rights']));
                }
            }
            ProfileRight::updateProfileRights((int) $row['profiles_id'], $values);
        }
        self::initProfile();
    }

    public static function uninstallRights(): void
    {
        ProfileRight::deleteProfileRights(self::names());
        foreach (self::names() as $name) {
            unset($_SESSION['glpiactiveprofile'][$name]);
        }
    }

    /** Les droits du profil actif sont relus dans la session. */
    public static function initProfile(): void
    {
        global $DB;

        $profiles_id = (int) ($_SESSION['glpiactiveprofile']['id'] ?? 0);
        if ($profiles_id <= 0) {
            return;
        }
        foreach (self::names() as $name) {
            $_SESSION['glpiactiveprofile'][$name] = 0;
        }
        foreach ($DB->request(['FROM' => 'glpi_profilerights', 'WHERE' => ['profiles_id' => $profiles_id, 'name' => self::names()]]) as $row) {
            $_SESSION['glpiactiveprofile'][$row['name']] = (int) $row['rights'];
        }
    }

    /** Session ouverte avant l'activation du plugin : ses droits n'y sont pas encore. */
    public static function ensureSessionRights(): void
    {
        if (!isset($_SESSION['glpiactiveprofile']['plugin_controledepart_config'])) {
            self::initProfile();
        }
    }
}
