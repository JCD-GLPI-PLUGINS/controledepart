<?php

/**
 * Essais des règles du plugin, sur une base d'essai seulement (elle est remplie de données fictives).
 *
 * Usage : php test_moteur.php <dossier GLPI> [partie…]. Sans partie : toutes. Sort avec 1 s'il y a un échec.
 */

use PluginControledepartCode as Code;
use PluginControledepartConfig as Reglages;
use PluginControledepartDecision as Decision;
use PluginControledepartPassage as Fiche;
use PluginControledepartListe as Liste;
use PluginControledepartMoteur as Moteur;
use PluginControledepartRefus as Refus;
use PluginControledepartResponsable as Responsable;
use PluginControledepartTicket as Lien;

if (!defined('GLPI_ROOT')) {
    if (!is_file(($argv[1] ?? '') . '/bin/console')) {
        fwrite(STDERR, "Usage : php test_moteur.php <dossier GLPI> [partie…]\n");
        exit(2);
    }
    chdir($argv[1]);
    require './vendor/autoload.php';
    (new \Glpi\Kernel\Kernel())->boot();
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
    Session::init($auth);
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
Reglages::set(['groupes' => json_encode([$groups_id]), 'lot_min' => 2, 'lot_pct' => 10, 'lot_tous' => 0, 'transition_fin' => '', 'tickets_groupes' => '[]', 'tickets_categories' => '[]']);
$client = $entity('Client exemple');
$autre  = $entity('Autre client');
$sous   = $entity('Site du client', $client);
$admin();

$parties = [];

// ---- Codes ------------------------------------------------------------------------------------------------------

$parties['codes'] = static function () use ($num, $neuf, $client, $autre, $niveaux, $login, $DB): void {
    Essais::egal('5CG-0001', Code::nettoyer(" 5cg-0001\u{200B}\r\n"), 'majuscules, espaces et invisibles retirés, tirets gardés');
    Essais::egal('ABC1', Code::nettoyer("ab\u{00A0}c1"), 'espace insécable');
    Essais::egal('', Code::nettoyer(['x']), 'un tableau n\'est pas un code');
    foreach (['', '  ', 'abc', '0000000', 'To be filled by O.E.M.', 'TO BE FILLED BY OEM', 'default string', 'N/A', 'Not Applicable', '123456789', 'System Serial Number', 'oem', 'None'] as $bidon) {
        Essais::vrai(Code::estBidon($bidon), "« $bidon » est un faux numéro");
    }
    foreach (['5CG0000EX1', 'G-000123', 'S-7K2F-000123', 'A1B2'] as $bon) {
        Essais::vrai(!Code::estBidon($bon), "« $bon » est un vrai numéro");
    }
    Reglages::set(['numeros_bidons' => "O.E.M. standard\nXXYYZZ"]);
    Essais::vrai(Code::estBidon('oem STANDARD') && Code::estBidon('xxyyzz'), 'faux numéros ajoutés dans les réglages');
    Reglages::set(['numeros_bidons' => '']);

    $niveaux(4, 4);
    $login('technicien.a');
    $bc = 'BC' . $num('C');
    $a  = $neuf(strtolower($num('A')), $client, ['commande' => " $bc "]);
    $b  = $neuf($num('B'), $autre, ['commande' => strtolower($bc)]);
    $r  = Code::reconnaitre(' ' . strtolower($a['code']));
    Essais::egal(['numero_serie', [(int) $a['id']], false], [$r['type'], $r['fiches'], $r['ambigu']], 'numéro reconnu, brut');
    $r = Code::reconnaitre(strtolower($bc) . ' ');
    Essais::egal(['commande', true, 2], [$r['type'], $r['ambigu'], count($r['fiches'])], 'même bon de commande chez deux clients : ambigu');
    PluginControledepartBon::rattacher([(int) $a['id']], ' bl-' . $a['id'] . ' ');
    $r = Code::reconnaitre('BL-' . $a['id']);
    Essais::egal(['bl', [(int) $a['id']]], [$r['type'], $r['fiches']], 'bon de livraison reconnu');
    Essais::egal('inconnu', Code::reconnaitre('JAMAIS-VU-1')['type'], 'code inconnu');
    $i = $neuf('', $client, ['sans_numero' => true]);
    Essais::vrai(preg_match('/^G-\d{6}$/', $i['code']) === 1 && (int) $i['numero_interne'] === 1, 'numéro interne créé', $i['code']);
    Essais::egal('numero_interne', Code::reconnaitre(strtolower($i['code']))['type'], 'numéro interne reconnu');
    $svg = Code::codeBarres($i['code']);
    Essais::vrai(str_starts_with($svg, '<svg') && substr_count($svg, '<rect') > 30, 'code-barres dessiné');
    Essais::egal(1, countElementsInTable(Fiche::getTable(), ['code_actif' => $a['code']]), 'une seule fiche active');
    try {
        $DB->insert(Fiche::getTable(), ['code' => $a['code'], 'code_actif' => $a['code']]);
        Essais::vrai(false, 'la base refuse une deuxième fiche active');
    } catch (Throwable) {
        Essais::vrai(true, 'la base refuse une deuxième fiche active');
    }
};

// ---- Niveaux ----------------------------------------------------------------------------------------------------

$parties['niveaux'] = static function () use ($num, $neuf, $sav, $ticket, $client, $autre, $sous, $niveaux, $login, $admin, $etat, $lire, $ok): void {
    $niveaux(1, 1);
    $login('technicien.a');
    Essais::egal(null, $neuf($num('A'), $client), 'niveau 1 : aucune fiche');

    $niveaux(2, 4);
    $f = $neuf($num('B'), $client);
    $d = Decision::pourFiche($lire($f));
    Essais::egal(['controle', true, false, 'niveau_libre', 2], [$etat($f), $d['autorise'], $d['avertissement'], $d['motif'], $d['niveau']], 'niveau 2 : libre');

    $niveaux(3, 4);
    Essais::egal('controle', $etat($f), 'monter le niveau ne touche pas les PC déjà là');
    $f = $neuf($num('C'), $client);
    $d = Decision::pourFiche($lire($f));
    Essais::egal(['a_verifier', true, true, 'a_verifier'], [$etat($f), $d['autorise'], $d['avertissement'], $d['motif']], 'niveau 3 : libre avec avertissement');

    $niveaux(4, 2);
    $g = $neuf($num('D'), $client);
    $d = Decision::pourFiche($lire($g));
    Essais::egal(['a_verifier', false, false], [$etat($g), $d['autorise'], $d['avertissement']], 'niveau 4 : bloqué');
    $s = $sav($num('E'), $ticket($client));
    Essais::egal('controle', $etat($s), 'neufs et SAV réglés à part');

    $niveaux(2, 2);
    Essais::egal(['controle', 2, 4], [$etat($g), (int) $lire($g)['niveau_applique'], (int) $lire($g)['niveau']], 'baisser le niveau libère le PC en attente et garde son niveau de départ');
    $niveaux(4, 2);
    Essais::egal('a_verifier', $etat($g), 'niveau remis : le PC attend de nouveau');
    Essais::egal('a_verifier', $etat($f), 'niveau 3 à sa création : reste au plus bas des deux');
    Essais::egal(3, (int) $lire($f)['niveau_applique'], 'plus bas des deux');

    $niveaux(4, 4, [$client => ['neuf' => 2, 'sav' => 0]]);
    Essais::egal([2, 2, 4, 4], [Reglages::niveau('neuf', $client), Reglages::niveau('neuf', $sous), Reglages::niveau('sav', $client), Reglages::niveau('neuf', $autre)], 'exception et héritage');
    Essais::egal(4, Reglages::niveau('neuf', null), 'client inconnu : niveau général');
    $niveaux(4, 4, [$client => ['neuf' => 2, 'sav' => 0], $sous => ['neuf' => 4, 'sav' => 0]]);
    Essais::egal(4, Reglages::niveau('neuf', $sous), 'l\'exception la plus proche gagne');

    // Enregistrement refusé sans responsable, accepté avec.
    $admin();
    $groupes = Reglages::get('groupes');
    Reglages::set(['groupes' => '[]']);
    $errors = Reglages::saveSection('niveaux', ['niveau_neuf' => 3, 'niveau_sav' => 1]);
    Essais::vrai(count($errors) === 1 && str_contains($errors[0], 'responsable'), 'niveau 3 refusé sans responsable', $errors);
    Essais::egal(4, (int) Reglages::get('niveau_neuf'), 'rien d\'enregistré après un refus');
    Reglages::set(['groupes' => $groupes]);
    Essais::egal([], Reglages::saveSection('niveaux', ['niveau_neuf' => 4, 'niveau_sav' => 4]), 'niveau 4 accepté avec un responsable');
    Essais::vrai(Reglages::saveSection('responsables', ['groupes' => []]) !== [], 'retirer le dernier responsable au niveau 4 est refusé');
    Essais::vrai(Reglages::saveSection('niveaux', ['niveau_neuf' => 4, 'niveau_sav' => 4, 'transition_active' => 1, 'transition_fin' => '']) !== [], 'transition sans date refusée');
    Essais::egal([], Reglages::saveSection('niveaux', ['niveau_neuf' => 4, 'niveau_sav' => 4, 'transition_active' => 1, 'transition_fin' => date('Y-m-d')]), 'transition jusqu\'à aujourd\'hui');
    Essais::vrai(Reglages::enTransition(), 'transition en cours, dernier jour compris');
    Reglages::set(['transition_fin' => date('Y-m-d', strtotime('-1 day'))]);
    Essais::vrai(!Reglages::enTransition(), 'transition finie');

    Reglages::set(['transition_fin' => '', 'types_concernes' => '["portable","fixe","tout_en_un"]']);
    $login('technicien.a');
    $e = $neuf($num('F'), $client === 0 ? 0 : $autre, ['type_appareil' => 'autre', 'reponses' => $ok('neuf', 'autre')]);
    Essais::egal(['controle', 'non_concerne', true], [$etat($e), Decision::pourFiche($lire($e))['motif'], Decision::pourFiche($lire($e))['autorise']], 'type de matériel exclu');
    Reglages::set(['types_concernes' => json_encode(Reglages::TYPES)]);
};

// ---- SAV --------------------------------------------------------------------------------------------------------

$parties['sav'] = static function () use ($num, $sav, $ticket, $client, $niveaux, $login, $etat, $lire, $ok, $mails, $motif, $techA, $tirage, $DB): void {
    $niveaux(4, 4);
    $login('technicien.a');
    $t = $ticket($client);
    Essais::refuse(static fn() => $sav($num('X'), $t, ['pc_ouvert' => null]), 'PC ouvert sans réponse', 'PC ouvert');
    Essais::refuse(static fn() => $sav($num('X'), $t, ['reponses' => array_slice($ok('sav'), 1)]), 'réponse manquante', 'Panne');
    Essais::refuse(static fn() => $sav($num('X'), $t, ['reponses' => ['panne' => ['reponse' => 'defaut', 'commentaire' => ' ']] + $ok('sav')]), 'défaut sans commentaire');
    Essais::refuse(static fn() => $sav('Default string', $t), 'faux numéro', 'sans numéro');

    $f = null;
    Essais::egal(2, $mails('demande', static function () use (&$f, $sav, $num, $t): void { $f = $sav($num('A'), $t); }), 'demande : un mail par responsable');
    Essais::egal(['a_verifier', $techA], [$etat($f), (int) $lire($f)['users_id_tech']], 'SAV à vérifier, au nom du technicien');
    Essais::refuse(static fn() => Moteur::valider((int) $f['id'], 0, []), 'le technicien ne valide pas', 'responsable');
    Essais::refuse(static fn() => Moteur::refuser((int) $f['id'], $motif('Écran')), 'le technicien ne refuse pas');
    Essais::refuse(static fn() => Moteur::forcer([(int) $f['id']], 'Autre', 'x'), 'le technicien ne force pas');
    Essais::refuse(static fn() => Moteur::clore((int) $f['id'], 'x'), 'le technicien ne ferme pas');

    $login('responsable.a');
    Essais::refuse(static fn() => Moteur::refuser((int) $f['id'], 0), 'refus sans motif', 'motif');
    Essais::refuse(static fn() => Moteur::refuser((int) $f['id'], $motif('Autre')), 'motif « Autre » sans texte', 'préciser');
    Essais::egal(1, $mails('refus', static fn() => Moteur::refuser((int) $f['id'], $motif('Nappe ou câble'), 'Nappe écran')), 'refus : un mail au technicien');
    Essais::egal(['refuse', 'Nappe ou câble', 1, 1], [$etat($f), $lire($f)['refus_motif'], (int) $lire($f)['deja_refuse'], (int) $lire($f)['nb_refus']], 'refusé avec son motif');
    $login('responsable.b');
    Essais::refuse(static fn() => Moteur::valider((int) $f['id'], 0, []), 'valider un PC déjà refusé', 'déjà refusé par');

    $login('technicien.a');
    $sav($f['code'], $t);
    Essais::egal('a_verifier', $etat($f), 'recontrôlé, de nouveau à vérifier');
    $login('responsable.a');
    Essais::egal(1, Moteur::valider((int) $f['id'], 0, []), 'validé');
    Essais::egal(['valide', 0], [$etat($f), (int) $lire($f)['auto_valide']], 'état validé');
    $login('responsable.b');
    Essais::refuse(static fn() => Moteur::valider((int) $f['id'], 0, []), 'deuxième responsable', 'déjà validé par');

    // Rapport régénéré à l'identique, puis contrôle refait.
    $login('technicien.a');
    $sav($f['code'], $t, ['source' => 'rapport']);
    Essais::egal('valide', $etat($f), 'rapport régénéré sans changement : la validation reste');
    $sav($f['code'], $t, ['source' => 'rapport', 'reponses' => $ok('sav', 'portable', ['batterie' => 'Batterie à 20 %'])]);
    Essais::egal('en_preparation', $etat($f), 'rapport avec un défaut : la validation tombe');
    $sav($f['code'], $t);
    $login('responsable.a');
    Moteur::valider((int) $f['id'], 0, []);
    $login('technicien.a');
    $sav($f['code'], $t);
    Essais::egal('a_verifier', $etat($f), 'contrôle refait : à revalider');

    // Trois PC : un seul mail quand le dernier est prêt, PC non ouvert validé dans le même clic.
    $t = $ticket($client);
    [$a, $b, $c] = [$num('A'), $num('B'), $num('C')];
    $rows = [];
    Essais::egal(2, $mails('demande', static function () use (&$rows, $sav, $t, $a, $b, $c): void {
        $rows[] = $sav($a, $t, ['attendre' => true]);
        $rows[] = $sav($b, $t, ['attendre' => true, 'pc_ouvert' => 0]);
        $rows[] = $sav($c, $t);
    }), 'trois PC : une seule demande');
    $draw = (int) $lire($rows[0])['tirages_id'];
    Essais::egal([1, 0, 1], array_map(static fn(array $r): int => (int) $lire($r)['a_regarder'], $rows), 'SAV : seuls les PC ouverts sont regardés');
    $login('responsable.a');
    Essais::refuse(static fn() => Moteur::valider(0, $draw, [(int) $rows[0]['id']]), 'valider sans avoir tout regardé', $c);
    Moteur::refuser((int) $rows[2]['id'], $motif('Écran'));
    Essais::egal(['a_verifier', 'a_verifier', 'refuse'], array_map($etat, $rows), 'SAV : seul le PC refusé est à refaire');
    Essais::egal(2, Moteur::valider(0, $draw, [(int) $rows[0]['id']]), 'les autres se valident');
    Essais::vrai(!Decision::pourPlusieurs(Decision::fichesDuTicket($t))['autorise'], 'le ticket attend le dernier');
    $login('technicien.a');
    $sav($c, $t);
    $login('responsable.a');
    Essais::egal(1, Moteur::valider(0, (int) $lire($rows[2])['tirages_id'], [(int) $rows[2]['id']]), 'complément validé');
    Essais::vrai(Decision::pourPlusieurs(Decision::fichesDuTicket($t))['autorise'], 'ticket autorisé');

    // Types de sortie.
    $login('technicien.a');
    $e = $sav($num('D'), $ticket($client), ['type_sortie' => 'envoi_constructeur', 'reponses' => [], 'pc_ouvert' => null]);
    Essais::egal(['controle', 'non_concerne', true], [$etat($e), Decision::pourFiche($lire($e))['motif'], Decision::pourFiche($lire($e))['autorise']], 'envoi constructeur : libre et tracé');
    $r = $sav($num('E'), $ticket($client), ['type_sortie' => 'rendu_en_etat', 'reponses' => $ok('rendu')]);
    Essais::egal('a_verifier', $etat($r), 'rendu en l\'état : liste courte et validation');

    // PC repris sur un autre ticket.
    $t1 = $ticket($client);
    $t2 = $ticket($client);
    $f  = $sav($num('F'), $t1);
    Essais::refuse(static fn() => $sav($f['code'], $t2), 'même PC sur deux tickets ouverts', (string) $t1);
    $DB->update('glpi_tickets', ['status' => Ticket::CLOSED], ['id' => $t1]);
    $g = $sav($f['code'], $t2);
    Essais::vrai((int) $g['id'] !== (int) $f['id'] && $etat($f) === 'clos' && $etat($g) === 'a_verifier', 'ancien ticket clos : nouveau passage, nouvelle fiche', [$etat($f), $etat($g)]);
};

// ---- Responsable ------------------------------------------------------------------------------------------------

$parties['responsable'] = static function () use ($num, $neuf, $sav, $ticket, $client, $niveaux, $login, $admin, $etat, $lire, $ok, $mails, $techB, $respA, $DB, $prefix): void {
    $niveaux(4, 4);
    $login('responsable.a');
    $f = null;
    Essais::egal(0, $mails('demande', static function () use (&$f, $sav, $num, $ticket, $client, $ok): void {
        $f = $sav($num('A'), $ticket($client), ['reponses' => $ok('responsable')]);
    }), 'son propre PC : aucun mail');
    Essais::egal(['valide', 1, $respA], [$etat($f), (int) $lire($f)['auto_valide'], (int) $lire($f)['users_id_valide']], 'son propre PC : auto-validé');
    Essais::refuse(static fn() => $sav($num('B'), $ticket($client), ['reponses' => $ok('sav')]), 'la petite liste est obligatoire');

    $g = $neuf($num('C'), $client, ['reponses' => $ok('responsable'), 'collegue' => true]);
    Essais::egal('a_verifier', $etat($g), 'faire vérifier par un collègue');
    Essais::refuse(static fn() => Moteur::valider((int) $g['id'], 0, []), 'valider son propre PC sans la petite liste', 'réponse');
    Essais::refuse(static fn() => Moteur::valider((int) $g['id'], 0, [], [(int) $g['id'] => $ok('responsable', 'portable', ['nappes' => 'Vis en trop'])]), 'petite liste avec un défaut', 'défaut');
    Essais::egal('a_verifier', $etat($g), 'un refus ne change rien');
    Moteur::valider((int) $g['id'], 0, [], [(int) $g['id'] => $ok('responsable')]);
    Essais::egal(['valide', 1], [$etat($g), (int) $lire($g)['auto_valide']], 'avec la petite liste : auto-validé');

    // Départ forcé : motif et précision, autres responsables prévenus.
    $login('technicien.a');
    $h = $neuf($num('D'), $client);
    $login('responsable.a');
    Essais::refuse(static fn() => Moteur::forcer([(int) $h['id']], 'Urgence du client', ''), 'forcer sans précision');
    Essais::egal(1, $mails('force', static fn() => Moteur::forcer([(int) $h['id']], 'Urgence du client', 'Départ ce soir')), 'départ forcé : l\'autre responsable est prévenu');
    Essais::egal(['force', true], [$etat($h), Decision::pourFiche($lire($h))['autorise']], 'départ forcé');
    Moteur::annulerValidation((int) $h['id'], 'Erreur');
    Essais::egal('a_verifier', $etat($h), 'validation annulée : à vérifier de nouveau');

    // Remplaçants.
    $admin();
    Responsable::enregistrerRemplacants([$techB => date('Y-m-d')]);
    Essais::vrai(Responsable::est($techB), 'remplaçant, dernier jour compris');
    Responsable::enregistrerRemplacants([$techB => date('Y-m-d', strtotime('-1 day'))]);
    Essais::vrai(!Responsable::est($techB), 'remplaçant expiré');
    $login('technicien.b');
    Essais::refuse(static fn() => Moteur::valider((int) $h['id'], 0, []), 'remplaçant expiré qui valide', 'responsable');
    $DB->update('glpi_users', ['is_active' => 0], ['id' => $respA]);
    Essais::vrai(!Responsable::est($respA), 'compte désactivé : plus responsable');
    $DB->update('glpi_users', ['is_active' => 1], ['id' => $respA]);
    $admin();
    Responsable::enregistrerRemplacants([]);

    // Rien ne passe par les chemins ordinaires de GLPI.
    $_SESSION['MESSAGE_AFTER_REDIRECT'] = [];
    Essais::vrai(!(new Fiche())->update(['id' => $h['id'], 'statut' => 'valide']), 'modification directe refusée');
    Essais::vrai(!(new Fiche())->add(['code' => 'X', 'statut' => 'valide']), 'création directe refusée');
    Essais::egal('a_verifier', $etat($h), 'état inchangé');
    Essais::vrai(!(new Fiche())->can((int) $h['id'], PURGE), 'suppression impossible');
    $_SESSION['MESSAGE_AFTER_REDIRECT'] = [];
    Essais::vrai(countElementsInTable($prefix . 'evenements', ['fiches_id' => $h['id']]) >= 5, 'tout est dans l\'historique');
};

// ---- Lots -------------------------------------------------------------------------------------------------------

$parties['lots'] = static function () use ($num, $neuf, $client, $autre, $niveaux, $login, $etat, $lire, $mails, $motif, $tirage, $ids, $DB, $ok): void {
    $niveaux(4, 4);
    $table = PluginControledepartLot::getTable();
    $lot   = static fn(array $f): array => Moteur::lot((int) Moteur::fiche((int) $f['id'])['plugin_controledepart_lots_id']);

    // Quantité connue : la demande part au dixième.
    $login('technicien.a');
    $bc   = 'BC' . $num('A');
    $rows = [];
    Essais::egal(0, $mails('demande', static function () use (&$rows, $neuf, $num, $client, $bc): void {
        for ($i = 0; $i < 9; $i++) {
            $rows[] = $neuf($num('P'), $client, ['commande' => $bc, 'quantite' => 10, 'pc_ouvert' => $i === 0 ? 1 : 0]);
        }
    }), 'lot en cours : aucun mail');
    Essais::egal(2, $mails('demande', static function () use (&$rows, $neuf, $num, $client, $bc): void { $rows[] = $neuf($num('P'), $client, ['commande' => $bc]); }), 'dixième PC : un mail par responsable');
    $draw = $tirage($rows[0]);
    $look = $ids($draw, static fn(array $f): bool => (bool) $f['a_regarder']);
    Essais::egal([10, 3], [count($draw), count($look)], '10 PC : 2 tirés, plus le PC ouvert');
    Essais::vrai(in_array((int) $rows[0]['id'], $look, true), 'le PC ouvert est regardé');
    $login('responsable.a');
    Essais::refuse(static fn() => Moteur::verifierMaintenant((int) $lot($rows[0])['id']), 'relancer le tirage');
    Essais::refuse(static fn() => Moteur::valider((int) $rows[1]['id'], 0, []), 'valider un PC seul du lot', 'lot');
    Essais::refuse(static fn() => Moteur::valider(0, (int) $draw[0]['tirages_id'], array_slice($look, 1)), 'valider sans tout regarder');

    // Un PC tiré quitte le lot : un autre est désigné, les PC déjà désignés le restent.
    $gone = array_values(array_diff($look, [(int) $rows[0]['id']]))[0];
    Moteur::sortirDuLot($gone);
    $new = $ids($tirage($rows[0]), static fn(array $f): bool => (bool) $f['a_regarder']);
    Essais::egal(3, count($new), 'il reste assez de PC à regarder');
    Essais::egal([], array_values(array_diff($look, $new, [$gone])), 'les PC désignés le restent');
    Essais::egal(9, (int) $lot($rows[0])['quantite'], 'PC sorti : un de moins attendu');
    Essais::egal(['a_verifier', 0], [Moteur::fiche($gone)['statut'], (int) Moteur::fiche($gone)['plugin_controledepart_lots_id']], 'PC sorti : validé à part');
    Moteur::valider($gone, 0, []);
    Essais::egal('valide', Moteur::fiche($gone)['statut'], 'PC sorti validé seul');

    // Un défaut : tout le lot est refusé, le même tirage revient avec le PC refusé.
    $bad = (int) $rows[0]['id'];
    Essais::egal(9, Moteur::refuser($bad, $motif('Vis manquante')), 'un défaut : tout le lot est à recontrôler');
    $left = array_filter($rows, static fn(array $f): bool => (int) $f['id'] !== $gone);
    Essais::egal(['refuse'], array_values(array_unique(array_map($etat, $left))), 'neuf PC refusés');
    Essais::egal([1, 8], [countElementsInTable(Fiche::getTable(), ['plugin_controledepart_lots_id' => $lot($rows[0])['id'], 'deja_refuse' => 1]), countElementsInTable(Fiche::getTable(), ['plugin_controledepart_lots_id' => $lot($rows[0])['id'], 'deja_refuse' => 0])], 'seul le PC en défaut compte comme refusé');
    $login('technicien.a');
    Essais::egal(2, $mails('demande', static function () use ($left, $neuf, $client, $bc): void {
        foreach ($left as $f) {
            $neuf($f['code'], $client, ['commande' => $bc]);
        }
    }), 'lot recontrôlé : une seule demande');
    $again = $ids($tirage($rows[0]), static fn(array $f): bool => (bool) $f['a_regarder']);
    Essais::egal([], array_values(array_diff($new, $again)), 'les mêmes PC restent à regarder');
    $login('responsable.b');
    Essais::egal(9, Moteur::valider(0, (int) $lire($rows[0])['tirages_id'], $again), 'lot validé en un clic');

    // PC en plus : complément.
    $login('technicien.a');
    $late = $neuf($num('P'), $client, ['commande' => $bc]);
    Essais::egal(['a_verifier', 1, 'valide'], [$etat($late), count($tirage($late)), $etat($rows[1])], 'PC en plus : complément, les autres restent validés');
    Essais::egal(1, (int) $lire($late)['a_regarder'], 'complément de 1 : ce PC');

    // Trente PC : 10 % = 3. Tous : 30.
    foreach ([[0, 3], [1, 12]] as [$tous, $attendu]) {
        Reglages::set(['lot_tous' => $tous]);
        $n  = $tous ? 12 : 30;
        $bc = 'BC' . $num('T');
        for ($i = 0; $i < $n; $i++) {
            $f = $neuf($num('T'), $client, ['commande' => $bc, 'quantite' => $n]);
        }
        Essais::egal($attendu, count($ids($tirage($f), static fn(array $r): bool => (bool) $r['a_regarder'])), "$n PC : nombre à regarder");
    }
    Reglages::set(['lot_tous' => 0]);

    // Sans quantité : « Lot terminé », puis client à compléter.
    $bc = 'BC' . $num('Q');
    $a  = $neuf($num('Q'), $client, ['commande' => $bc, 'entities_id' => null]);
    $b  = $neuf($num('Q'), $client, ['commande' => $bc, 'entities_id' => null]);
    Essais::egal([0, (int) $lire($b)['plugin_controledepart_lots_id']], [(int) $lire($a)['client_connu'], (int) $lire($a)['plugin_controledepart_lots_id']], 'client inconnu : même lot « à compléter »');
    Moteur::terminerLot((int) $lot($a)['id']);
    Essais::egal([2, 1], [(int) $lot($a)['quantite'], (int) $lot($a)['termine']], 'lot terminé au nombre présent');
    $old = (int) $lot($a)['id'];
    $login('responsable.a');
    Moteur::completerClient($old, $client);
    Essais::vrai((int) $lire($a)['client_connu'] === 1 && $lot($a)['cle'] === "C|$client|$bc" && (int) $lot($a)['quantite'] === 2, 'client complété : vrai lot, même quantité', $lot($a));
    Essais::egal(0, countElementsInTable($table, ['id' => $old]), 'l\'ancien lot vide disparaît');
    Essais::egal(2, count($tirage($a)), 'la demande suit les PC');

    // Vérifier ceux qui sont là, avant la fin.
    $login('technicien.a');
    $bc = 'BC' . $num('V');
    $v  = [];
    for ($i = 0; $i < 3; $i++) {
        $v[] = $neuf($num('V'), $client, ['commande' => $bc, 'quantite' => 5]);
    }
    Essais::egal(0, (int) $lire($v[0])['tirages_id'], 'lot incomplet : pas encore demandé');
    $d = Decision::pourPlusieurs(Moteur::fichesDuLot((int) $lot($v[0])['id']), 5);
    Essais::egal([false, 'incomplet', 5, 0], [$d['autorise'], $d['motif'], $d['total'], $d['valides']], 'lot incomplet : pas autorisé');
    $login('responsable.a');
    Moteur::verifierMaintenant((int) $lot($v[0])['id']);
    Moteur::valider(0, (int) $lire($v[0])['tirages_id'], $ids($tirage($v[0])));
    $d = Decision::pourPlusieurs(Moteur::fichesDuLot((int) $lot($v[0])['id']), 5);
    Essais::egal([false, 'incomplet', 5, 3], [$d['autorise'], $d['motif'], $d['total'], $d['valides']], '3 validés sur 5');
    Moteur::clore((int) $v[2]['id'], 'PC cassé');
    Essais::egal(4, (int) $lot($v[0])['quantite'], 'PC fermé : un de moins attendu');

    // Sans bon de commande : seul, ou regroupé à la main.
    $login('technicien.a');
    $m = [$neuf($num('M'), $client), $neuf($num('M'), $client), $neuf($num('M'), $autre)];
    Essais::vrai((int) $lire($m[0])['plugin_controledepart_lots_id'] === 0 && $lire($m[0])['date_demande'] !== null, 'sans bon de commande : demande tout de suite');
    Essais::refuse(static fn() => Moteur::regrouper($ids($m), ''), 'regrouper deux clients', 'même client');
    $lots_id = Moteur::regrouper($ids(array_slice($m, 0, 2)), 'Lot à la main');
    Essais::egal([2, $lots_id], [count($tirage($m[0])), (int) $lire($m[1])['plugin_controledepart_lots_id']], 'regroupés à la main : une demande');
    Moteur::modifierDossier((int) $m[0]['id'], ['commande' => 'BC' . $num('N')]);
    Essais::vrai((int) $lire($m[0])['plugin_controledepart_lots_id'] !== $lots_id, 'bon de commande ajouté : son propre lot');
};

// ---- Dossier et numéro --------------------------------------------------------------------------------------------

$parties['dossier'] = static function () use ($num, $neuf, $sav, $ticket, $client, $autre, $niveaux, $login, $etat, $lire, $ok): void {
    $niveaux(4, 4, [$autre => ['neuf' => 2, 'sav' => 0]]);
    $login('technicien.a');
    $f = $neuf($num('A'), $client);
    $login('responsable.a');
    Moteur::valider((int) $f['id'], 0, []);
    Moteur::modifierDossier((int) $f['id'], ['commande' => 'bc-corrige', 'modele' => 'Modèle exemple']);
    Essais::egal(['valide', 'BC-CORRIGE', 'Modèle exemple'], [$etat($f), $lire($f)['commande'], $lire($f)['modele']], 'dossier corrigé : la validation reste');
    Moteur::changerNumero((int) $f['id'], $new = $num('B'));
    Essais::egal(['en_preparation', $new, $new], [$etat($f), $lire($f)['code'], $lire($f)['code_actif']], 'numéro corrigé : à recontrôler');
    $g = $neuf($num('C'), $client, ['reponses' => $ok('responsable')]);
    Essais::refuse(static fn() => Moteur::changerNumero((int) $f['id'], $g['code']), 'numéro déjà pris', 'déjà une fiche');

    $login('technicien.a');
    $h = $neuf($num('D'), $client);
    Moteur::modifierDossier((int) $h['id'], ['entities_id' => $autre]);
    Essais::egal(['controle', 2], [$etat($h), (int) $lire($h)['niveau_applique']], 'client au niveau 2 : plus de validation');
    Moteur::modifierDossier((int) $h['id'], ['entities_id' => $client]);
    Essais::egal('a_verifier', $etat($h), 'client au niveau 4 : validation demandée');

    // Neuf qui passe en SAV.
    $bc = 'BC' . $num('E');
    $p  = $neuf($num('F'), $client, ['commande' => $bc, 'quantite' => 3]);
    $q  = $neuf($num('F'), $client, ['commande' => $bc]);
    $t  = $ticket($client);
    $s  = $sav($p['code'], $t);
    Essais::egal([(int) $p['id'], 'sav', $t, 'a_verifier'], [(int) $s['id'], $lire($p)['origine'], (int) $lire($p)['tickets_id'], $etat($p)], 'neuf puis SAV : même fiche');
    Essais::egal(2, (int) Moteur::lot((int) $lire($q)['plugin_controledepart_lots_id'])['quantite'], 'son lot de neufs attend un PC de moins');
    Essais::egal(2, count(Fiche::controles((int) $p['id'])), 'les deux contrôles sont gardés');
};

// ---- Départ -------------------------------------------------------------------------------------------------------

$parties['depart'] = static function () use ($num, $neuf, $client, $niveaux, $login, $etat, $lire, $mails, $DB, $prefix): void {
    $niveaux(4, 4);
    $login('technicien.a');
    $f = $neuf($num('A'), $client);
    $r = null;
    Essais::egal(2, $mails('non_controle', static function () use (&$r, $f): void { $r = Moteur::enregistrerSortie([(int) $f['id']], ['mode' => 'transporteur', 'source' => 'essai']); }), 'départ non contrôlé : responsables prévenus');
    Essais::egal(['parti', 1, [(int) $f['id']]], [$etat($f), (int) $lire($f)['depart_non_controle'], $r['non_autorises']], 'départ enregistré quand même');
    $r = Moteur::enregistrerSortie([(int) $f['id']], []);
    Essais::egal([[(int) $f['id']], 1], [$r['deja'], countElementsInTable($prefix . 'sorties', ['fiches_id' => $f['id']])], 'pas compté deux fois');
    Essais::egal('deja_parti', Decision::pourFiche($lire($f))['motif'], 'déjà parti');

    Essais::refuse(static fn() => Moteur::annulerDepart((int) $f['id'], 'Client absent'), 'le technicien n\'annule pas un départ');
    $login('responsable.a');
    Moteur::annulerDepart((int) $f['id'], 'Client absent');
    Essais::egal(['a_verifier', $f['code'], 1], [$etat($f), $lire($f)['code_actif'], countElementsInTable($prefix . 'sorties', ['fiches_id' => $f['id'], 'annulee' => 1])], 'revenu : état d\'avant');
    Moteur::valider((int) $f['id'], 0, []);
    Moteur::enregistrerSortie([(int) $f['id']], ['mode' => 'technicien']);
    Moteur::annulerDepart((int) $f['id'], 'Client absent');
    Essais::egal('valide', $etat($f), 'revenu : reste validé');
    Moteur::enregistrerSortie([(int) $f['id']], ['mode' => 'technicien']);

    // Revient des mois plus tard : nouvelle fiche, ancienne validation oubliée.
    $login('technicien.a');
    $g = $neuf($f['code'], $client);
    Essais::vrai((int) $g['id'] !== (int) $f['id'] && $etat($g) === 'a_verifier' && $etat($f) === 'parti', 'nouveau passage : nouvelle fiche');
    $login('responsable.a');
    Essais::refuse(static fn() => Moteur::annulerDepart((int) $f['id'], 'x'), 'annuler le départ d\'un PC déjà revenu', 'nouvelle fiche');

    $niveaux(3, 3);
    $login('technicien.a');
    $h = $neuf($num('B'), $client);
    Moteur::enregistrerSortie([(int) $h['id']], []);
    Essais::egal(['parti', 0, 1], [$etat($h), (int) $lire($h)['depart_non_controle'], (int) $lire($h)['aurait_bloque']], 'niveau 3 : compté « aurait été bloqué »');
    $login('responsable.a');
    Moteur::clore((int) $g['id'], 'Installé sur place');
    Essais::egal(['clos', null], [$etat($g), $lire($g)['code_actif']], 'fermé sans départ');
};

// ---- Tickets ------------------------------------------------------------------------------------------------------

$parties['tickets'] = static function () use ($num, $sav, $ticket, $client, $autre, $niveaux, $login, $admin, $etat, $lire, $DB, $suite): void {
    global $CFG_GLPI;

    $niveaux(4, 4);
    $statut  = static fn(int $id): int => (int) $DB->request(['FROM' => 'glpi_tickets', 'WHERE' => ['id' => $id]])->current()['status'];
    $message = static function (): string {
        $text = json_encode($_SESSION['MESSAGE_AFTER_REDIRECT'] ?? [], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
        $_SESSION['MESSAGE_AFTER_REDIRECT'] = [];
        return $text;
    };
    $admin();
    $t = $ticket($client);
    $f = $sav($num('A'), $t);
    $message();
    foreach (['résolu' => Ticket::SOLVED, 'clos' => Ticket::CLOSED] as $name => $status) {
        Essais::vrai(!(new Ticket())->update(['id' => $t, 'status' => $status]) && $statut($t) !== $status, "ticket $name bloqué");
        $text = $message();
        Essais::vrai(str_contains($text, 'ne peut pas encore') && str_contains($text, 'passage.form.php?id=' . $f['id']), "message avec un lien ($name)", $text);
    }
    Essais::vrai(!(new ITILSolution())->add(['itemtype' => 'Ticket', 'items_id' => $t, 'content' => 'Réparé']), 'solution bloquée');
    Essais::egal([0, Ticket::ASSIGNED], [countElementsInTable('glpi_itilsolutions', ['itemtype' => 'Ticket', 'items_id' => $t]), $statut($t)], 'aucune solution enregistrée');
    $message();
    Essais::vrai((new Ticket())->update(['id' => $t, 'name' => 'Autre titre']), 'le reste du ticket se modifie');

    // Une règle de GLPI qui résout le ticket.
    $rule = new RuleTicket();
    $rid  = (int) $rule->add(['name' => "Essai $suite", 'sub_type' => 'RuleTicket', 'match' => 'AND', 'is_active' => 1, 'condition' => RuleTicket::ONUPDATE, 'entities_id' => 0, 'is_recursive' => 1]);
    (new RuleCriteria())->add(['rules_id' => $rid, 'criteria' => 'name', 'condition' => Rule::PATTERN_IS, 'pattern' => "Declenche $suite"]);
    (new RuleAction())->add(['rules_id' => $rid, 'action_type' => 'assign', 'field' => 'status', 'value' => Ticket::SOLVED]);
    SingletonRuleList::getInstance('RuleTicket', $client)->load = 0;
    (new Ticket())->update(['id' => $t, 'name' => "Declenche $suite"]);
    Essais::vrai($statut($t) !== Ticket::SOLVED, 'règle qui résout : bloquée', $statut($t));
    Essais::egal("Declenche $suite", $DB->request(['FROM' => 'glpi_tickets', 'WHERE' => ['id' => $t]])->current()['name'], 'le reste de la mise à jour passe');
    (new RuleTicket())->delete(['id' => $rid], true);
    $message();

    $login('responsable.a');
    Moteur::valider((int) $f['id'], 0, []);
    $admin();
    Essais::vrai((int) (new ITILSolution())->add(['itemtype' => 'Ticket', 'items_id' => $t, 'content' => 'Réparé']) > 0 && $statut($t) !== Ticket::ASSIGNED, 'validé : le ticket se résout', $message());

    // Rouvert, puis transféré, puis supprimé.
    (new Ticket())->update(['id' => $t, 'status' => Ticket::ASSIGNED]);
    Essais::egal('en_preparation', $etat($f), 'ticket rouvert : à recontrôler');
    $sav($f['code'], $t);
    (new Ticket())->update(['id' => $t, 'entities_id' => $autre]);
    Essais::egal($autre, (int) $lire($f)['entities_id'], 'ticket changé d\'entité : la fiche suit');
    // Un transfert coupe les notifications de GLPI jusqu'à la fin de la requête : on les remet pour la suite des essais.
    $reglages = $CFG_GLPI;
    (new Transfer())->moveItems(['Ticket' => [$t => $t]], $client, ['keep_ticket' => 2, 'keep_history' => 1]);
    $CFG_GLPI = $reglages;
    Essais::egal($client, (int) $lire($f)['entities_id'], 'ticket transféré : la fiche suit');
    (new Ticket())->delete(['id' => $t], true);
    Essais::egal([0, 'a_verifier'], [(int) $lire($f)['tickets_id'], $etat($f)], 'ticket supprimé : la fiche reste');

    // Clôture automatique jamais gênée, tickets sans PC jamais bloqués.
    $u = $ticket($client);
    $g = $sav($num('B'), $u);
    $DB->update('glpi_tickets', ['status' => Ticket::SOLVED], ['id' => $u]);
    Essais::vrai((new Ticket())->update(['id' => $u, 'status' => Ticket::CLOSED, '_auto_update' => true]) && $statut($u) === Ticket::CLOSED, 'résolu vers clos : pas gêné');
    $v = $ticket($client);
    Essais::vrai((new Ticket())->update(['id' => $v, 'status' => Ticket::SOLVED]), 'ticket sans PC : libre');

    // Tickets d'atelier.
    $cat = (int) (new ITILCategory())->add(['name' => "Atelier $suite", 'entities_id' => 0, 'is_recursive' => 1]);
    Reglages::set(['tickets_categories' => json_encode([$cat])]);
    $w = $ticket($client, ['itilcategories_id' => $cat]);
    $message();
    Essais::vrai(!(new Ticket())->update(['id' => $w, 'status' => Ticket::SOLVED]), 'ticket d\'atelier sans PC : une réponse est attendue');
    Essais::vrai(str_contains($message(), 'Aucun matériel concerné'), 'le message dit quoi faire');
    Lien::declarerSansMateriel($w);
    Essais::vrai((new Ticket())->update(['id' => $w, 'status' => Ticket::SOLVED]), '« Aucun matériel concerné » : le ticket se résout');
    Reglages::set(['tickets_categories' => '[]']);

    $niveaux(3, 3);
    $x = $ticket($client);
    $h = $sav($num('C'), $x);
    $message();
    Essais::vrai((new Ticket())->update(['id' => $x, 'status' => Ticket::SOLVED]), 'niveau 3 : le ticket se résout');
    Essais::vrai(str_contains($message(), 'aurait été bloqué') && (int) $lire($h)['aurait_bloque'] === 1, 'niveau 3 : averti et compté');
};

// ---- Relance ------------------------------------------------------------------------------------------------------

$parties['relance'] = static function () use ($num, $neuf, $sav, $ticket, $client, $niveaux, $login, $lire, $mails, $DB, $prefix): void {
    $niveaux(4, 4);
    $DB->update(Fiche::getTable(), ['statut' => 'clos', 'code_actif' => null], ['statut' => 'a_verifier']);
    $login('technicien.a');
    $a = $neuf($num('A'), $client);
    $b = $neuf($num('B'), $client);
    $task = new CronTask();
    $task->getFromDBbyName(PluginControledepartRelance::class, 'relance');
    $run  = static fn(): int => PluginControledepartRelance::cronRelance($task);
    Essais::egal(0, $mails('relance', $run), 'trop tôt : aucun rappel');
    $DB->update(Fiche::getTable(), ['date_demande' => date('Y-m-d H:i:s', time() - 3 * HOUR_TIMESTAMP)], ['id' => [$a['id'], $b['id']]]);
    Essais::egal(2, $mails('relance', $run), 'deux PC en retard : un seul rappel par responsable');
    Essais::egal(0, $mails('relance', $run), 'pas de rafale');
    Reglages::set(['relance_active' => 0]);
    $DB->update(Fiche::getTable(), ['date_relance' => date('Y-m-d H:i:s', time() - 3 * HOUR_TIMESTAMP)], ['id' => $a['id']]);
    Essais::egal(0, $mails('relance', $run), 'rappel arrêté dans les réglages');
    Reglages::set(['relance_active' => 1]);
    $c = $sav($num('C'), $ticket($client), ['attendre' => true]);
    Essais::egal(0, (int) $lire($c)['tirages_id'], '« d\'autres PC suivent » : pas encore demandé');
    $DB->update(Fiche::getTable(), ['date_controle' => date('Y-m-d H:i:s', time() - 3 * HOUR_TIMESTAMP)], ['id' => $c['id']]);
    Essais::egal(2, $mails('demande', $run), 'demande oubliée : envoyée');
};

// ---------------------------------------------------------------------------------------------------------------------

$choix = array_values(array_intersect(array_slice($argv ?? [], 1), array_keys($parties)));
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
