<?php

if (!defined('GLPI_ROOT')) {
    die("Sorry. You can't access this file directly");
}

/** Menu « Gestion › Contrôle départ ». Absent tant que le niveau est « Rapport seul » partout. */
class PluginControledepartMenu extends CommonGLPI
{
    public static $rightname = 'plugin_controledepart';

    public static function getTypeName($nb = 0)
    {
        return __('Contrôle départ', 'controledepart');
    }

    public static function getMenuName()
    {
        return self::getTypeName();
    }

    public static function getIcon()
    {
        return PluginControledepartConfig::getIcon();
    }

    public static function getMenuContent()
    {
        $view   = PluginControledepartPassage::canView();
        $config = Session::haveRight(PluginControledepartConfig::$rightname, UPDATE);
        if (!PluginControledepartConfig::estUtilise() || (!$view && !$config)) {
            return false;
        }
        $settings = $config ? ['config' => PluginControledepartConfig::getConfigUrl()] : [];
        $first    = $view ? PluginControledepartAverifier::getSearchURL(false) : PluginControledepartConfig::getConfigUrl();
        $menu     = ['title' => self::getMenuName(), 'page' => $first, 'icon' => self::getIcon(), 'links' => ['search' => $first] + $settings, 'options' => []];
        if (!$view) {
            return $menu;
        }

        $new = PluginControledepartPassage::canCreate() ? ['add' => PluginControledepartPassage::getFormURL(false)] : [];
        foreach (['averifier' => PluginControledepartAverifier::class, 'fiche' => PluginControledepartPassage::class, 'lot' => PluginControledepartLot::class] as $key => $class) {
            $menu['options'][$key] = [
                'title' => $class::getMenuName(),
                'page'  => $class::getSearchURL(false),
                'icon'  => $class::getIcon(),
                'links' => ['search' => $class::getSearchURL(false)] + ($key === 'lot' ? [] : $new) + $settings,
            ];
        }
        $menu['links'] += $new;
        if (PluginControledepartSuivi::canView()) {
            $menu['options']['suivi'] = ['title' => PluginControledepartSuivi::getTypeName(), 'page' => PluginControledepartSuivi::url(), 'icon' => PluginControledepartSuivi::getIcon(),
                                         'links' => $settings];
        }
        return $menu;
    }

    /** Le menu est gardé dans la session : il se refait à la prochaine page quand un réglage le change. */
    public static function refresh(): void
    {
        unset($_SESSION['glpimenu']);
    }
}
