<?php

if (!defined('GLPI_ROOT')) {
    die("Sorry. You can't access this file directly");
}

/** Menu « Gestion › Contrôle départ ». Absent tant que le niveau est « Rapport seul » partout. */
class PluginControledepartMenu extends CommonGLPI
{
    public static string $rightname = 'plugin_controledepart';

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

        // GLPI n'affiche pas les sous-pages d'un menu : ces liens sont en haut de chaque page, sauf celui de la page ouverte.
        $pages = ['fiche' => PluginControledepartPassage::class, 'lot' => PluginControledepartLot::class]
            + (PluginControledepartSuivi::canView() ? ['suivi' => PluginControledepartSuivi::class] : []);
        $links = static function (string $here) use ($pages): array {
            $found = [];
            foreach (array_diff_key($pages, [$here => 1]) as $key => $class) {
                $name = $key === 'suivi' ? $class::getTypeName() : $class::getMenuName();
                $found['<i class="' . htmlescape($class::getIcon()) . '" aria-hidden="true"></i><span class="ms-1">' . htmlescape($name) . '</span>']
                    = $key === 'suivi' ? $class::url() : $class::getSearchURL(false);
            }
            return $found;
        };
        $new = PluginControledepartPassage::canCreate() ? ['add' => PluginControledepartPassage::getFormURL(false)] : [];
        foreach (['averifier' => PluginControledepartAverifier::class, 'fiche' => PluginControledepartPassage::class, 'lot' => PluginControledepartLot::class] as $key => $class) {
            $menu['options'][$key] = [
                'title' => $class::getMenuName(),
                'page'  => $class::getSearchURL(false),
                'icon'  => $class::getIcon(),
                'links' => ['search' => $class::getSearchURL(false)] + ($key === 'lot' ? [] : $new) + $links($key) + $settings,
            ];
        }
        $menu['links'] = ['search' => $first] + $new + $links('') + $settings;
        if (PluginControledepartSuivi::canView()) {
            $menu['options']['suivi'] = ['title' => PluginControledepartSuivi::getTypeName(), 'page' => PluginControledepartSuivi::url(), 'icon' => PluginControledepartSuivi::getIcon(),
                                         'links' => $links('suivi') + $settings];
        }
        return $menu;
    }

    /** Le menu est gardé dans la session : il se refait à la prochaine page quand un réglage le change. */
    public static function refresh(): void
    {
        unset($_SESSION['glpimenu']);
    }
}
