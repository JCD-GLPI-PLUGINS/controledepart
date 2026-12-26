<?php

/**
 * Contrôle départ : aucun PC, neuf ou réparé, ne part sans avoir été vérifié.
 *
 * Marche seul. Les plugins RP et Gestion, l'outil de déploiement Socle et un poste de scan (kiosque) s'y relient quand
 * ils sont là ; aucun n'est nécessaire.
 */

use Glpi\Http\Firewall;
use Glpi\Http\SessionManager;
use Glpi\Plugin\Hooks;

define('PLUGIN_CONTROLEDEPART_VERSION', '1.0.0');
define('PLUGIN_CONTROLEDEPART_MIN_GLPI', '11.0.0');
// Borne exclue : GLPI 12 aura sa propre branche.
define('PLUGIN_CONTROLEDEPART_MAX_GLPI', '12.0.0');
define('PLUGIN_CONTROLEDEPART_DIR', __DIR__);
// À augmenter à chaque changement d'un fichier de public/ : sinon le navigateur garde l'ancien.
define('PLUGIN_CONTROLEDEPART_ASSETS_REV', '3');

/**
 * Appels des outils reliés : ni session ni cookie, chaque script vérifie lui-même sa clé de liaison. À déclarer ici :
 * GLPI ouvre la session avant d'appeler plugin_init_controledepart().
 */
function plugin_controledepart_boot(): void
{
    Firewall::addPluginStrategyForLegacyScripts('controledepart', '#^/api/[a-z]+\.php$#', Firewall::STRATEGY_NO_CHECK);
    SessionManager::registerPluginStatelessPath('controledepart', '#^/api/#');
}

function plugin_init_controledepart(): void
{
    global $PLUGIN_HOOKS;

    $key = 'controledepart';

    $PLUGIN_HOOKS[Hooks::CHANGE_PROFILE][$key] = [PluginControledepartProfile::class, 'initProfile'];

    if (!Plugin::isPluginActive($key)) {
        return;
    }
    // Fuseau de GLPI, relevé avant qu'un autre plugin n'en change le temps d'un PDF.
    defined('PLUGIN_CONTROLEDEPART_FUSEAU') || define('PLUGIN_CONTROLEDEPART_FUSEAU', date_default_timezone_get());

    // Déclarés hors session aussi : les notifications partent d'une tâche automatique ou d'un appel extérieur.
    Plugin::registerClass(PluginControledepartPassage::class, [
        'notificationtemplates_types' => true,
        'document_types'              => true,
    ]);

    // Ce qui arrive au ticket concerne ses PC : rouvert, changé de client, supprimé, résolu.
    $PLUGIN_HOOKS[Hooks::PRE_ITEM_UPDATE][$key]    = [Ticket::class => [PluginControledepartTicket::class, 'avantModification']];
    $PLUGIN_HOOKS[Hooks::POST_PREPAREUPDATE][$key] = [Ticket::class => [PluginControledepartTicket::class, 'apresRegles']];
    $PLUGIN_HOOKS[Hooks::ITEM_UPDATE][$key]        = [Ticket::class => [PluginControledepartTicket::class, 'apresModification']];
    $PLUGIN_HOOKS[Hooks::PRE_ITEM_ADD][$key]       = [ITILSolution::class => [PluginControledepartTicket::class, 'avantSolution']];
    $PLUGIN_HOOKS[Hooks::ITEM_TRANSFER][$key]      = [PluginControledepartTicket::class, 'apresTransfert'];
    $PLUGIN_HOOKS[Hooks::ITEM_DELETE][$key]        = [Ticket::class => [PluginControledepartTicket::class, 'apresSuppression']];
    $PLUGIN_HOOKS[Hooks::PRE_ITEM_PURGE][$key]     = [Group::class => [PluginControledepartResponsable::class, 'avantPurgeGroupe']];
    $PLUGIN_HOOKS[Hooks::ITEM_PURGE][$key]         = [
        Ticket::class => [PluginControledepartTicket::class, 'apresPurge'],
        Entity::class => [PluginControledepartConfig::class, 'apresPurgeEntite'],
        User::class   => [PluginControledepartResponsable::class, 'apresPurgeUtilisateur'],
        Group::class  => [PluginControledepartResponsable::class, 'apresPurgeGroupe'],
    ];

    if (Session::getLoginUserID() === false || Session::getCurrentInterface() !== 'central') {
        return;
    }

    $PLUGIN_HOOKS[Hooks::PRE_ITEM_FORM][$key] = [PluginControledepartTicket::class, 'formulaireSolution'];

    PluginControledepartProfile::ensureSessionRights();
    Plugin::registerClass(PluginControledepartProfile::class, ['addtabon' => Profile::class]);
    Plugin::registerClass(PluginControledepartTicket::class, ['addtabon' => Ticket::class]);

    if (Session::haveRight(PluginControledepartConfig::$rightname, UPDATE)) {
        Plugin::registerClass(PluginControledepartConfig::class, ['addtabon' => Config::class]);
        // Onglet de Configuration → Générale. Sans droit sur cette page de GLPI, les mêmes réglages s'ouvrent seuls.
        $PLUGIN_HOOKS[Hooks::CONFIG_PAGE][$key] = Session::haveRight('config', READ)
            ? '../../front/config.form.php?forcetab=' . urlencode(PluginControledepartConfig::class . '$1') : 'front/config.form.php';
    }
    $PLUGIN_HOOKS[Hooks::MENU_TOADD][$key] = ['management' => PluginControledepartMenu::class];
}

function plugin_version_controledepart(): array
{
    return [
        'name'         => 'Contrôle départ',
        'version'      => PLUGIN_CONTROLEDEPART_VERSION,
        'author'       => 'REINERT Joris',
        'license'      => 'GPLv3+',
        'homepage'     => 'https://jcd-glpi-plugins.github.io/controledepart/',
        'requirements' => [
            'glpi' => ['min' => PLUGIN_CONTROLEDEPART_MIN_GLPI, 'max' => PLUGIN_CONTROLEDEPART_MAX_GLPI],
            'php'  => ['min' => '8.2.0'],
        ],
    ];
}

function plugin_controledepart_check_prerequisites(): bool
{
    if (version_compare(GLPI_VERSION, PLUGIN_CONTROLEDEPART_MIN_GLPI, '<')
        || version_compare(GLPI_VERSION, PLUGIN_CONTROLEDEPART_MAX_GLPI, '>=')) {
        echo 'Ce plugin demande GLPI ' . PLUGIN_CONTROLEDEPART_MIN_GLPI . ' ou plus, avant ' . PLUGIN_CONTROLEDEPART_MAX_GLPI . '.';
        return false;
    }
    return true;
}

function plugin_controledepart_check_config($verbose = false): bool
{
    return true;
}
