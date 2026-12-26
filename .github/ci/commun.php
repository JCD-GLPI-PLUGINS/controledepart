<?php

/** Commun aux essais : amorce GLPI, compte les résultats, crée les données fictives. Base d'essai seulement. */

use PluginControledepartConfig as Reglages;
use PluginControledepartDecision as Decision;
use PluginControledepartPassage as Fiche;
use PluginControledepartListe as Liste;
use PluginControledepartMoteur as Moteur;
use PluginControledepartRefus as Refus;

if (!defined('GLPI_ROOT')) {
    if (!is_file(($argv[1] ?? '') . '/bin/console')) {
        fwrite(STDERR, 'Usage : php ' . basename($argv[0]) . " <dossier GLPI> [partie…]\n");
        exit(2);
    }
    chdir($argv[1]);
    require './vendor/autoload.php';
    $kernel = new \Glpi\Kernel\Kernel(); // GLPI 12 le relit sous ce nom
    $kernel->boot();
}

global $DB, $CFG_GLPI;

/** Écrit sans « echo » : une sortie ordinaire empêcherait GLPI de changer de session. */
function dire(string $line): void
{
    fwrite(STDOUT, $line . "\n");
}

final class Essais
{
    public static int $ok = 0;
    /** @var string[] */
    public static array $ko = [];
    public static string $partie = '';

    public static function vrai(bool $test, string $quoi, $vu = null): void
    {
        if ($test) {
            self::$ok++;
            return;
        }
        self::$ko[] = $line = self::$partie . ' : ' . $quoi . ($vu !== null ? ' ; vu : ' . json_encode($vu, JSON_UNESCAPED_UNICODE) : '');
        dire("ECHEC  $line");
    }

    public static function egal($attendu, $vu, string $quoi): void
    {
        self::vrai($attendu === $vu, $quoi . ', attendu ' . json_encode($attendu, JSON_UNESCAPED_UNICODE), $vu);
    }

    public static function refuse(callable $action, string $quoi, string $contient = ''): void
    {
        try {
            $action();
            self::vrai(false, $quoi . ' aurait dû être refusé');
        } catch (Refus $e) {
            self::vrai($contient === '' || str_contains($e->getMessage(), $contient), $quoi, $e->getMessage());
        }
    }
}

// ---- Outils -----------------------------------------------------------------------------------------------------

$prefix = PluginControledepartSchema::PREFIX;
$suite  = strtoupper(bin2hex(random_bytes(3)));
$num    = static function (string $name) use ($suite): string {
    static $i = 0;
    return sprintf('EX%s%s%03d', $suite, $name, ++$i);
};
$login = static function (string $name): void {
    $auth = new Auth();
    $auth->auth_succeded = true;
    $auth->user = new User();
    $auth->user->getFromDBbyName($name);
    Session::init($auth, true); // temporaire : hors du web, GLPI 12 ne peut pas enregistrer une connexion
    $_SESSION['glpi_use_mode'] = 0;
    PluginControledepartProfile::initProfile();
};
$admin = static fn() => $login('glpi');
$user  = static function (string $name) use ($DB): int {
    $row = $DB->request(['FROM' => 'glpi_users', 'WHERE' => ['name' => $name]])->current();
    if ($row !== null) {
        return (int) $row['id'];
    }
    $id = (int) (new User())->add(['name' => $name, 'realname' => ucfirst(str_replace('.', ' ', $name)), 'is_active' => 1, '_profiles_id' => 4, '_entities_id' => 0, '_is_recursive' => 1]);
    $DB->update('glpi_users', ['profiles_id' => 4], ['id' => $id]);
    (new UserEmail())->add(['users_id' => $id, 'is_default' => 1, 'email' => "$name@exemple.invalid"]);
    return $id;
};
$entity = static function (string $name, int $parent = 0) use ($suite): int {
    return (int) (new Entity())->add(['name' => "$name $suite", 'entities_id' => $parent]);
};
$ticket = static function (int $entities_id, array $more = []) use ($suite): int {
    return (int) (new Ticket())->add($more + ['name' => "Panne $suite", 'content' => 'Essai', 'entities_id' => $entities_id, '_users_id_assign' => 2]);
};
$ok = static function (string $usage, string $type = 'portable', array $fautes = []): array {
    $answers = [];
    foreach (Liste::points($usage, $type) as $point) {
        $answers[$point['code']] = isset($fautes[$point['code']]) ? ['reponse' => 'defaut', 'commentaire' => $fautes[$point['code']]] : ['reponse' => 'ok'];
    }
    return $answers;
};
$niveaux = static function (int $neuf, int $sav, array $exceptions = []): void {
    Reglages::set(['niveau_neuf' => $neuf, 'niveau_sav' => $sav]);
    Reglages::writeExceptions($exceptions);
    Moteur::recalculerNiveaux();
};
$neuf = static fn(string $code, int $client, array $more = []): ?array => Moteur::controler($more + ['code' => $code, 'origine' => 'neuf', 'entities_id' => $client,
    'type_appareil' => 'portable', 'type_sortie' => 'normal', 'reponses' => $ok('neuf'), 'source' => 'glpi']);
$sav = static fn(string $code, int $tickets_id, array $more = []): ?array => Moteur::controler($more + ['code' => $code, 'origine' => 'sav', 'tickets_id' => $tickets_id,
    'entities_id' => (int) $DB->request(['FROM' => 'glpi_tickets', 'WHERE' => ['id' => $tickets_id]])->current()['entities_id'],
    'type_appareil' => 'portable', 'type_sortie' => 'normal', 'pc_ouvert' => 1, 'reponses' => $ok('sav'), 'source' => 'glpi']);
$lire   = static fn(array $f): array => Moteur::fiche((int) $f['id']);
$etat   = static fn(array $f): string => Moteur::fiche((int) $f['id'])['statut'];
$mails  = static function (string $event, ?callable $action = null) use ($DB): int {
    $where = ['itemtype' => Fiche::class, 'event' => $event];
    $avant = countElementsInTable('glpi_queuednotifications', $where);
    if ($action !== null) {
        $action();
    }
    return countElementsInTable('glpi_queuednotifications', $where) - $avant;
};
$tirage = static fn(array $f): array => iterator_to_array($DB->request(['FROM' => Fiche::getTable(), 'WHERE' => ['tirages_id' => Moteur::fiche((int) $f['id'])['tirages_id'], 'statut' => 'a_verifier']]), false);
$ids    = static fn(array $rows, ?callable $filter = null): array => array_map(static fn(array $f): int => (int) $f['id'], array_values(array_filter($rows, $filter ?? static fn(): bool => true)));
$motif  = static fn(string $name): int => (int) array_column(Liste::motifs(), 'id', 'name')[$name];

$CFG_GLPI['use_notifications']       = 1;
$CFG_GLPI['notifications_mailing']   = 1;

$admin();
$techA = $user('technicien.a');
$techB = $user('technicien.b');
$respA = $user('responsable.a');
$respB = $user('responsable.b');
$groups_id = (int) (new Group())->add(['name' => "Responsables $suite", 'entities_id' => 0, 'is_recursive' => 1]);
foreach ([$respA, $respB] as $id) {
    (new Group_User())->add(['users_id' => $id, 'groups_id' => $groups_id]);
}
Reglages::set(['groupes' => json_encode([$groups_id]), 'lot_min' => 2, 'lot_pct' => 10, 'lot_tous' => 0, 'transition_fin' => '', 'tickets_groupes' => '[]', 'tickets_categories' => '[]',
    'utilisateurs' => '[]', 'types_concernes' => json_encode(Reglages::TYPES), 'rapport_atelier' => 1, 'rapport_intervention' => 1]);
$client = $entity('Client exemple');
$autre  = $entity('Autre client');
$sous   = $entity('Site du client', $client);
$admin();

/** Lance les parties demandées, ou toutes, puis termine : 1 s'il y a un échec. */
function lancer(array $parties, array $choix): never
{
    $choix = array_values(array_intersect($choix, array_keys($parties)));
    foreach ($choix ?: array_keys($parties) as $name) {
        Essais::$partie = $name;
        $start = microtime(true);
        try {
            $parties[$name]();
        } catch (Throwable $e) {
            Essais::vrai(false, get_class($e) . ' : ' . $e->getMessage() . ' (' . basename($e->getFile()) . ':' . $e->getLine() . ')');
            dire($e->getTraceAsString());
        }
        dire(sprintf('%-12s %.1f s', $name, microtime(true) - $start));
    }
    dire(Essais::$ko === [] ? 'Tout est bon : ' . Essais::$ok . ' essais.' : count(Essais::$ko) . ' échec(s), ' . Essais::$ok . ' réussis.');
    exit(Essais::$ko === [] ? 0 : 1);
}
