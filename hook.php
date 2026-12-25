<?php

/** Installation et mise à jour : tout est rejouable sans rien perdre. */
function plugin_controledepart_install(): bool
{
    PluginControledepartSchema::install();
    PluginControledepartProfile::installRights();
    PluginControledepartNotificationTargetPassage::install();
    PluginControledepartRelance::installTask();
    return true;
}

/** Désinstallation : tables, réglages, droits, modèles de mail et tâche automatique du plugin. */
function plugin_controledepart_uninstall(): bool
{
    PluginControledepartNotificationTargetPassage::uninstall();
    PluginControledepartProfile::uninstallRights();
    PluginControledepartSchema::uninstall();
    return true;
}

/** Recherche native : « En cours » réunit plusieurs états. */
function plugin_controledepart_addWhere($link, $nott, $itemtype, $ID, $val, $searchtype)
{
    if ($itemtype === PluginControledepartPassage::class && (int) $ID === 3) {
        $where = PluginControledepartPassage::condition(PluginControledepartPassage::getTable(), (string) $searchtype, (string) $val);
        return $where === '' ? '' : " $link $where";
    }
    return '';
}
