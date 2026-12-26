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

require __DIR__ . '/commun.php';

$parties = [];

// ---- Codes ------------------------------------------------------------------------------------------------------

$parties['codes'] = static function () use ($num, $neuf, $client, $autre, $niveaux, $login, $lire, $DB): void {
    Essais::egal('5CG-0001', Code::nettoyer(" 5cg-0001\u{200B}\r\n"), 'majuscules, espaces et invisibles retirés, tirets gardés');
    Essais::egal('ABC1', Code::nettoyer("ab\u{00A0}c1"), 'espace insécable');
    Essais::egal('', Code::nettoyer(['x']), 'un tableau n\'est pas un code');
    foreach (['', '  ', 'abc', '0000000', 'To be filled by O.E.M.', 'TO BE FILLED BY OEM', 'default string', 'N/A', 'Not Applicable', '123456789', 'System Serial Number', 'oem', 'None', 'NULL', 'null'] as $bidon) {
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

    // GLPI confond le mot « NULL » avec une absence de valeur : une fiche terminée n'a plus de numéro actif.
    $f = $neuf($num('N'), $client, ['marque' => 'NULL', 'modele' => ' null ', 'commande' => 'Null']);
    Essais::egal(['', '', ''], [$f['marque'], $f['modele'], $f['commande']], 'marque, modèle et commande « NULL » : vides');
    $login('responsable.a');
    Moteur::clore((int) $f['id'], 'PC gardé');
    Essais::refuse(static fn() => Moteur::clore((int) $a['id'], 'null'), 'fermer pour le motif « null »', 'pourquoi');
    $login('technicien.a');
    Essais::egal([null, null], [$lire($f)['code_actif'], Moteur::ficheActive('NULL')], 'numéro « NULL » : aucune fiche trouvée, même s\'il y en a de terminées');
    Essais::egal(['', 'NULLE PART', 'ab'], [Code::texte(" null\n"), Code::texte(' NULLE PART '), Code::texte('abc', 2)], 'texte tapé');
    try {
        $DB->insert(Fiche::getTable(), ['code' => $a['code'], 'code_actif' => $a['code']]);
        Essais::vrai(false, 'la base refuse une deuxième fiche active');
    } catch (Throwable) {
        Essais::vrai(true, 'la base refuse une deuxième fiche active');
    }
};

// ---- Niveaux ----------------------------------------------------------------------------------------------------

$parties['niveaux'] = static function () use ($num, $neuf, $sav, $ticket, $client, $autre, $sous, $niveaux, $login, $admin, $etat, $lire, $ok, $user, $respA, $DB): void {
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
    // Une personne choisie sans groupe suffit, seule ou avec un groupe.
    $seule = $user('responsable.c');
    Essais::egal([], Reglages::saveSection('responsables', ['groupes' => [], 'utilisateurs' => [(string) $seule]]), 'un utilisateur, aucun groupe : accepté au niveau 4');
    Essais::egal([[$seule], false, true], [Responsable::liste(), Responsable::manque(), Responsable::est($seule)], '… il est responsable');
    Essais::egal([], Reglages::saveSection('responsables', ['groupes' => Reglages::getList('groupes') ?: json_decode($groupes, true), 'utilisateurs' => [$seule, $seule, $respA]]), 'un groupe et des utilisateurs : accepté');
    $liste = Responsable::liste();
    Essais::egal([true, true, count(array_unique($liste))], [in_array($seule, $liste, true), in_array($respA, $liste, true), count($liste)], '… tous responsables, une seule fois chacun');
    $DB->update('glpi_users', ['is_active' => 0], ['id' => $seule]);
    Essais::vrai(!Responsable::est($seule), 'compte désactivé : plus responsable');
    $DB->update('glpi_users', ['is_active' => 1], ['id' => $seule]);
    // Hors du web, GLPI 11 ne sait pas supprimer un compte : le signal qu'il envoie, puis la ligne.
    $compte = new User();
    $compte->getFromDB($seule);
    Plugin::doHook(\Glpi\Plugin\Hooks::ITEM_PURGE, $compte);
    $DB->delete('glpi_users', ['id' => $seule]);
    Essais::egal([$respA], Reglages::getList('utilisateurs'), 'utilisateur supprimé de GLPI : retiré des réglages');
    Essais::vrai(Reglages::saveSection('responsables', ['groupes' => [], 'utilisateurs' => [$seule]]) !== [], 'un utilisateur supprimé ne suffit pas');
    Essais::egal([], Reglages::saveSection('responsables', ['groupes' => json_decode($groupes, true)]), 'le groupe seul, comme avant');
    Essais::egal([], Reglages::getList('utilisateurs'), '… plus d\'utilisateur');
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
    $others = array_values(array_diff(Responsable::liste(), [$respA]));
    $login('responsable.a');
    Essais::vrai($others !== [] && Responsable::aCollegue(), 'deux responsables : un collègue peut vérifier');
    $DB->update('glpi_users', ['is_active' => 0], ['id' => $others]);
    Essais::vrai(!Responsable::aCollegue() && Responsable::est(), 'société avec une seule personne : pas de collègue proposé');
    $DB->update('glpi_users', ['is_active' => 0], ['id' => $respA]);
    Essais::vrai(PluginControledepartEcran::fiche($lire($h))['manque'] === true, 'plus aucun responsable actif : la fiche le dit');
    $DB->update('glpi_users', ['is_active' => 1], ['id' => [$respA, ...$others]]);
    Essais::vrai(PluginControledepartEcran::fiche($lire($h))['manque'] === false, '… et ne le dit plus ensuite');
    $admin();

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
    Essais::egal([1, $old], [countElementsInTable($table, ['commande' => $bc]), (int) $lot($a)['id']], 'client complété : le même lot, pas un deuxième');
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
    // Un transfert coupe les notifications de GLPI jusqu'à la fin de la requête : on les remet ensuite, une à une ($CFG_GLPI est un objet).
    $reglages = array_filter(is_array($CFG_GLPI) ? $CFG_GLPI : $CFG_GLPI->getArrayCopy(), static fn(string $k): bool => str_contains($k, 'notifications'), ARRAY_FILTER_USE_KEY);
    (new Ticket())->update(['id' => $t, 'entities_id' => $autre]);
    Essais::egal($autre, (int) $lire($f)['entities_id'], 'ticket changé d\'entité : la fiche suit');
    (new Transfer())->moveItems(['Ticket' => [$t => $t]], $client, ['keep_ticket' => 2, 'keep_history' => 1]);
    foreach ($reglages as $k => $v) {
        $CFG_GLPI[$k] = $v;
    }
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

// ---- SAV à plusieurs PC -------------------------------------------------------------------------------------------

$parties['savlot'] = static function () use ($num, $sav, $neuf, $ticket, $client, $niveaux, $login, $admin, $etat, $lire, $ok, $motif, $user, $DB): void {
    $niveaux(4, 4);
    $login('technicien.a');
    $t = $ticket($client);
    $a = $sav($num('A'), $t);
    $b = $sav($num('B'), $t, ['reponses' => $ok('sav', 'portable', ['batterie' => 'Usée'])]);
    Essais::egal(['a_verifier', 'en_preparation'], [$etat($a), $etat($b)], 'un PC prêt, l\'autre non');
    $login('responsable.a');
    Essais::egal(1, Moteur::valider((int) $a['id'], 0, []), 'le PC prêt se valide sans attendre l\'autre');
    Essais::vrai(!Decision::pourPlusieurs(Decision::fichesDuTicket($t))['autorise'], 'le ticket attend le second');

    // Un rapport régénéré par une autre personne ne casse pas la validation.
    foreach (['technicien.b', 'responsable.b'] as $name) {
        $login($name);
        $sav($a['code'], $t, ['source' => 'rapport']);
        Essais::egal('valide', $etat($a), "rapport régénéré par $name : la validation reste");
    }
    $sav($a['code'], $t, ['source' => 'rapport', 'reponses' => []]);
    Essais::egal('valide', $etat($a), 'rapport sans aucune réponse reçue : rien ne change');

    // Fiche SAV créée sans ticket, complétée ensuite : le ticket est alors tenu.
    $login('technicien.a');
    $c = Moteur::controler(['code' => $num('C'), 'origine' => 'sav', 'entities_id' => $client, 'type_appareil' => 'portable', 'type_sortie' => 'normal', 'pc_ouvert' => 0,
                            'reponses' => $ok('sav'), 'source' => 'glpi']);
    $u = $ticket($client);
    $sav($c['code'], $u);
    Essais::egal([$u, 1], [(int) $lire($c)['tickets_id'], count(Decision::ticket($u)['bloquants'])], 'SAV sans ticket, puis rattaché : le ticket est bloqué');

    // Numéro corrigé : ce que Socle a fait, ou devait faire, valait pour l'ancien numéro.
    $DB->update(Fiche::getTable(), ['socle_attendu' => 1, 'socle_ok' => 1, 'socle_ts' => 5], ['id' => $c['id']]);
    Moteur::changerNumero((int) $c['id'], $num('D'));
    $f = $lire($c);
    Essais::egal([null, 0, null, 'en_preparation'], [$f['socle_ok'], (int) $f['socle_attendu'], $f['socle_ts'], $f['statut']], 'numéro corrigé : contrôle de Socle oublié');
    $sav($f['code'], $u);
    Essais::egal('a_verifier', $etat($c), 'liste refaite : le PC attend un responsable, pas Socle');

    // PC inconnu au moment du départ : créé et forcé, sans réponses inventées.
    Essais::refuse(static fn() => Moteur::creerEtForcer(['code' => $num('E'), 'origine' => 'neuf', 'entities_id' => $client], 'Autre', 'x'), 'le technicien ne crée pas une fiche forcée', 'responsable');
    $login('responsable.a');
    Essais::refuse(static fn() => Moteur::creerEtForcer(['code' => $num('E'), 'origine' => 'neuf', 'entities_id' => $client], 'Autre', ''), 'forcer sans précision');
    $id = Moteur::creerEtForcer(['code' => $num('E'), 'origine' => 'neuf', 'entities_id' => $client, 'type_appareil' => 'fixe'], 'Autre', 'Préparé avant la mise en place');
    $f  = Moteur::fiche($id);
    Essais::egal(['force', 'fixe', 0], [$f['statut'], $f['type_appareil'], count(Fiche::controles($id))], 'créée et forcée, sans contrôle');
};

// ---- Lots : corrections, départs partiels, PC de plusieurs niveaux --------------------------------------------------

$parties['lots2'] = static function () use ($num, $neuf, $client, $autre, $niveaux, $login, $etat, $lire, $mails, $motif, $tirage, $ids, $DB, $ok): void {
    $lot  = static fn(array $f): array => Moteur::lot((int) Moteur::fiche((int) $f['id'])['plugin_controledepart_lots_id']);
    $serie = static function (int $n, string $bc, array $more = []) use ($neuf, $num, $client): array {
        $rows = [];
        for ($i = 0; $i < $n; $i++) {
            $rows[] = $neuf($num('L'), $client, $more + ['commande' => $bc]);
        }
        return $rows;
    };
    $niveaux(4, 4);

    // Regroupés à la main après être sortis de leur lot : ils y restent, et seule la part réglée est à regarder.
    $login('technicien.a');
    $bc   = 'BC' . $num('R');
    $rows = $serie(12, $bc, ['quantite' => 12]);
    $login('responsable.a');
    $out  = array_slice($rows, 0, 10);
    foreach ($out as $f) {
        Moteur::sortirDuLot((int) $f['id']);
    }
    $main = Moteur::regrouper($ids($out), '');
    $look = array_filter($tirage($out[0]), static fn(array $f): bool => (bool) $f['a_regarder']);
    Essais::vrai(count($tirage($out[0])) === 10 && count($look) >= 2 && count($look) < 10, 'lot fait à la main : une part à regarder, pas tous', count($look));
    Moteur::refuser((int) array_values($look)[0]['id'], $motif('Écran'));
    $login('technicien.a');
    foreach ($out as $f) {
        $neuf($f['code'], $client);
    }
    Essais::egal([$main, 10], [(int) $lire($out[3])['plugin_controledepart_lots_id'], count($tirage($out[0]))], 'contrôle refait : les PC restent dans le lot fait à la main');

    // Un PC change de client : il ne reste pas dans le lot de l'ancien client, et le compte suit.
    Moteur::modifierDossier((int) $out[0]['id'], ['entities_id' => $autre]);
    Essais::egal([true, 9], [(int) $lire($out[0])['plugin_controledepart_lots_id'] !== $main, (int) Moteur::lot($main)['quantite']], 'client changé : sorti du lot fait à la main');

    // Lot terminé : un bon de commande corrigé fait baisser le compte.
    $rows = $serie(3, 'BC' . $num('S'));
    $id   = (int) $lot($rows[0])['id'];
    Moteur::terminerLot($id);
    Moteur::modifierDossier((int) $rows[2]['id'], ['commande' => 'BC' . $num('S')]);
    Essais::egal([2, 2], [(int) Moteur::lot($id)['quantite'], count(Moteur::fichesDuLot($id))], 'lot terminé : un PC parti ailleurs n\'est plus attendu');

    // Complément puis retrait : jamais sous le nombre de PC présents.
    $rows = $serie(2, $bc = 'BC' . $num('T'), ['quantite' => 2]);
    $more = $serie(1, $bc)[0];
    $id   = (int) $lot($more)['id'];
    $login('responsable.a');
    Moteur::sortirDuLot((int) $more['id']);
    Essais::egal(2, (int) Moteur::lot($id)['quantite'], 'complément retiré : deux PC attendus, deux présents');

    // Client complété alors que des PC sont déjà partis.
    $login('technicien.a');
    $rows = [];
    $bc   = 'BC' . $num('U');
    for ($i = 0; $i < 4; $i++) {
        $rows[] = $neuf($num('U'), $client, ['commande' => $bc, 'quantite' => 4, 'entities_id' => null]);
    }
    $login('responsable.a');
    Moteur::valider(0, (int) $lire($rows[0])['tirages_id'], $ids($tirage($rows[0])));
    Moteur::enregistrerSortie($ids(array_slice($rows, 0, 2)), []);
    $id = (int) $lot($rows[3])['id'];
    Moteur::completerClient($id, $client);
    $d = Decision::pourPlusieurs(Moteur::fichesDuLot((int) $lot($rows[3])['id']), (int) $lot($rows[3])['quantite']);
    Essais::egal([true, 2, 2], [$d['autorise'], $d['total'], $d['valides']], 'client complété après un départ partiel : les deux PC restants partent');
    Essais::egal([$client, 1], [(int) $lire($rows[0])['entities_id'], (int) $lire($rows[0])['client_connu']], 'les PC partis suivent leur client');

    // Même bon de commande déjà ouvert chez le bon client : les deux lots se réunissent.
    $login('technicien.a');
    $bc = 'BC' . $num('V');
    $a  = $neuf($num('V'), $client, ['commande' => $bc, 'quantite' => 3]);
    $b  = $neuf($num('V'), $client, ['commande' => $bc, 'entities_id' => null]);
    Moteur::completerClient((int) $lot($b)['id'], $client);
    Essais::egal([(int) $lot($a)['id'], 3], [(int) $lot($b)['id'], (int) $lot($b)['quantite']], 'lots réunis, quantité gardée');

    // Client corrigé PC par PC sur un lot complet : la demande repart.
    $rows = $serie(2, 'BC' . $num('W'), ['quantite' => 2]);
    Moteur::completerClient((int) $lot($rows[0])['id'], $autre);
    Essais::egal([2, $autre, 'a_verifier'], [(int) $lot($rows[1])['quantite'], (int) $lot($rows[1])['entities_id'], $etat($rows[1])], 'client du lot corrigé : même quantité, demande gardée');

    // Niveaux 3 et 4 dans le même lot.
    $niveaux(3, 3);
    $bc = 'BC' . $num('X');
    $a  = $neuf($num('X'), $client, ['commande' => $bc]);
    $niveaux(4, 4);
    $b = $neuf($num('X'), $client, ['commande' => $bc, 'quantite' => 2]);
    $d = Decision::pourPlusieurs(Moteur::fichesDuLot((int) $lot($b)['id']), 2);
    Essais::egal([false, 4], [$d['autorise'], $d['niveau']], 'niveaux 3 et 4 : le PC de niveau 4 bloque');
    $login('responsable.a');
    Moteur::forcer([(int) $b['id']], 'Autre', 'x');
    $d = Decision::pourPlusieurs(Moteur::fichesDuLot((int) $lot($b)['id']), 2);
    Essais::egal([true, true], [$d['autorise'], $d['avertissement']], 'il ne reste que du niveau 3 : autorisé avec un avertissement');

    // Bon de commande scanné : seulement les PC encore dans le lot.
    $login('technicien.a');
    $rows = $serie(3, $bc = 'BC' . $num('Y'), ['quantite' => 3]);
    $login('responsable.a');
    Moteur::sortirDuLot((int) $rows[0]['id']);
    $r = Code::reconnaitre($bc);
    Essais::egal([[(int) $rows[1]['id'], (int) $rows[2]['id']], false], [$r['fiches'], $r['ambigu']], 'bon de commande : les PC de son lot');

    // Types concernés changés : les fiches suivent dans les deux sens.
    $login('technicien.a');
    $f = $neuf($num('Z'), $client);
    Essais::egal([], Reglages::saveSection('materiel', ['types_concernes' => ['fixe']]), 'types concernés enregistrés');
    Essais::egal('controle', $etat($f), 'type retiré : plus de validation');
    Reglages::saveSection('materiel', ['types_concernes' => Reglages::TYPES]);
    Essais::egal('a_verifier', $etat($f), 'type remis : validation demandée');

    // Fiche fermée, et le PC part quand même.
    $login('responsable.a');
    Moteur::clore((int) $f['id'], 'Créée par erreur');
    $r = null;
    Essais::egal(2, $mails('non_controle', static function () use (&$r, $f): void { $r = Moteur::enregistrerSortie([(int) $f['id']], []); }), 'départ d\'une fiche fermée : responsables prévenus');
    Essais::egal([[(int) $f['id']], [(int) $f['id']], 'clos', 1], [$r['partis'], $r['non_autorises'], $etat($f), (int) $lire($f)['depart_non_controle']], 'départ d\'une fiche fermée : enregistré, fiche toujours fermée');
    Essais::egal([(int) $f['id']], Moteur::enregistrerSortie([(int) $f['id']], [])['deja'], 'et pas deux fois');
};

// ---- Client supprimé, groupe supprimé --------------------------------------------------------------------------------

$parties['suppressions'] = static function () use ($num, $neuf, $sav, $ticket, $entity, $niveaux, $login, $admin, $etat, $lire, $groups_id, $techA, $respA, $suite, $DB): void {
    $niveaux(4, 4);
    foreach ([false, true] as $remplace) {
        $admin();
        [$old, $new] = [$entity('Client fermé ' . (int) $remplace), $entity('Client repreneur ' . (int) $remplace)];
        $admin();
        $bc = 'BC' . $num('A');
        $a  = $neuf($num('A'), $old, ['commande' => $bc, 'quantite' => 2]);
        $b  = $neuf($num('A'), $old);
        $g  = $neuf($num('A'), $old);
        Moteur::enregistrerSortie([(int) $g['id']], []);
        $_SESSION['MESSAGE_AFTER_REDIRECT'] = [];
        (new Entity())->delete(['id' => $old] + ($remplace ? ['_replace_by' => $new] : []), true);
        $what = $remplace ? 'client remplacé' : 'client supprimé';
        Essais::egal(0, countElementsInTable('glpi_entities', ['id' => $old]), "$what : supprimé dans GLPI");
        $admin();
        $f = $lire($a);
        Essais::egal($remplace ? [$new, 1, "C|$new|$bc"] : [Fiche::entiteParDefaut(), 0, "C|?|$bc"],
            [(int) $f['entities_id'], (int) $f['client_connu'], Moteur::lot((int) $f['plugin_controledepart_lots_id'])['cle']], "$what : la fiche et son lot suivent");
        Essais::egal(2, (int) Moteur::lot((int) $f['plugin_controledepart_lots_id'])['quantite'], "$what : quantité gardée");
        Essais::egal($remplace ? $new : Fiche::entiteParDefaut(), (int) $lire($b)['entities_id'], "$what : PC sans lot");
        Essais::egal(['parti', $remplace ? $new : Fiche::entiteParDefaut()], [$etat($g), (int) $lire($g)['entities_id']], "$what : PC déjà parti");
        Essais::vrai((new Fiche())->can((int) $a['id'], READ), "$what : fiche lisible");
        if (!$remplace) {
            Essais::vrai(str_contains((string) $f['client_nom'], 'Client fermé'), 'ancien nom du client gardé', $f['client_nom']);
        }
        Essais::egal(0, countElementsInTable(Fiche::getTable(), ['entities_id' => $old]) + countElementsInTable(PluginControledepartLot::getTable(), ['entities_id' => $old]), "$what : rien d'orphelin");
        Essais::vrai(!str_contains(json_encode($_SESSION['MESSAGE_AFTER_REDIRECT'] ?? []), 'propres boutons'), "$what : aucun message parasite", $_SESSION['MESSAGE_AFTER_REDIRECT'] ?? []);
    }

    // Le groupe des derniers responsables ne se supprime pas ; un remplaçant prend sa place.
    $group = new Group();
    $_SESSION['MESSAGE_AFTER_REDIRECT'] = [];
    Essais::vrai(!$group->delete(['id' => $groups_id], true) && countElementsInTable('glpi_groups', ['id' => $groups_id]) === 1, 'groupe des responsables : suppression refusée');
    Essais::vrai(str_contains(json_encode($_SESSION['MESSAGE_AFTER_REDIRECT'], JSON_UNESCAPED_UNICODE), 'autre groupe'), 'le message dit quoi faire');
    Reglages::set(['utilisateurs' => json_encode([$techA])]);
    $seul = (int) (new Group())->add(['name' => "Doublé $suite", 'entities_id' => 0, 'is_recursive' => 1]);
    (new Group_User())->add(['users_id' => $respA, 'groups_id' => $seul]);
    $garde = Reglages::get('groupes');
    Reglages::set(['groupes' => json_encode([$seul])]);
    Essais::vrai((new Group())->delete(['id' => $seul], true), 'groupe des responsables : supprimé quand un utilisateur l\'est aussi');
    Reglages::set(['groupes' => $garde, 'utilisateurs' => '[]']);
    $_SESSION['MESSAGE_AFTER_REDIRECT'] = [];
    $extra = (int) $group->add(['name' => "Atelier $suite", 'entities_id' => 0, 'is_recursive' => 1]);
    $by    = (int) (new Group())->add(['name' => "Repreneur $suite", 'entities_id' => 0, 'is_recursive' => 1]);
    Reglages::set(['groupes' => json_encode([$groups_id, $extra]), 'tickets_groupes' => json_encode([$extra])]);
    Essais::vrai((new Group())->delete(['id' => $extra, '_replace_by' => $by], true), 'autre groupe : supprimé');
    Essais::egal([[$groups_id, $by], [$by]], [Reglages::getList('groupes'), Reglages::getList('tickets_groupes')], 'réglages : le groupe repreneur prend la place');
    Reglages::set(['groupes' => json_encode([$groups_id]), 'tickets_groupes' => '[]']);
    Essais::vrai(!Responsable::manque(), 'il y a des responsables');
    Reglages::set(['groupes' => json_encode([$by])]);
    Essais::vrai(Responsable::manque(), 'groupe vide au niveau 4 : alerte');
    Reglages::set(['groupes' => json_encode([$groups_id])]);

    // Ordinateur supprimé : pas de lien mort.
    $serial = $num('M');
    $pc     = (int) (new Computer())->add(['name' => 'PC', 'serial' => $serial, 'entities_id' => 0]);
    $f      = $neuf($serial, 0);
    Essais::vrai(PluginControledepartEcran::fiche($lire($f))['materiel'] !== '', 'ordinateur connu : lien');
    (new Computer())->delete(['id' => $pc], true);
    Essais::egal('', PluginControledepartEcran::fiche($lire($f))['materiel'], 'ordinateur supprimé : plus de lien');
};

// ---- Tickets : fusion, reprise, client connecté, tâche automatique -----------------------------------------------------

$parties['tickets2'] = static function () use ($num, $sav, $ticket, $client, $autre, $niveaux, $login, $admin, $etat, $lire, $DB, $prefix, $suite): void {
    $niveaux(4, 4);
    $statut  = static fn(int $id): int => (int) $DB->request(['FROM' => 'glpi_tickets', 'WHERE' => ['id' => $id]])->current()['status'];
    $message = static function (): string {
        $text = json_encode($_SESSION['MESSAGE_AFTER_REDIRECT'] ?? [], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
        $_SESSION['MESSAGE_AFTER_REDIRECT'] = [];
        return $text;
    };
    $admin();
    [$a, $b] = [$ticket($client), $ticket($client)];
    $f       = $sav($num('A'), $a);
    $status  = [];
    $recu    = [];
    $GLOBALS['PLUGIN_HOOKS']['controledepart_ticket']['controledepart'] = static function (array $data) use (&$recu): void {
        $recu[$data['tickets_id']] = $data['vers'];
    };
    Ticket::merge($b, [$a], $status, ['link_type' => 0, 'append_actors' => [], 'followups' => false, 'tasks' => false, 'documents' => false]);
    Essais::egal([0 => $b, 1 => 1], [(int) $lire($f)['tickets_id'], countElementsInTable('glpi_tickets', ['id' => $a, 'is_deleted' => 1])], 'tickets fusionnés : la fiche passe sur le ticket gardé');
    unset($GLOBALS['PLUGIN_HOOKS']['controledepart_ticket']['controledepart']);
    ksort($recu);
    Essais::egal([$a => $b, $b => 0], $recu, '… les autres plugins savent dans quel ticket');
    $message();
    Essais::vrai(!(new Ticket())->update(['id' => $b, 'status' => Ticket::SOLVED]) && $statut($b) !== Ticket::SOLVED, 'le ticket gardé est bloqué à son tour');
    Essais::egal('T|' . $b, Moteur::lot((int) $lire($f)['plugin_controledepart_lots_id'])['cle'], 'lot du ticket gardé');

    // Simple corbeille : rien ne bouge.
    $c = $ticket($client);
    $g = $sav($num('B'), $c);
    (new Ticket())->delete(['id' => $c]);
    Essais::egal($c, (int) $lire($g)['tickets_id'], 'corbeille : la fiche reste sur son ticket');

    // Un changement que le plugin n'a pas pu suivre est repris par la tâche automatique.
    $d = $ticket($client);
    $h = $sav($num('C'), $d);
    $login('responsable.a');
    Moteur::valider((int) $h['id'], 0, []);
    Moteur::aReprendre('rouvert', $d);
    Essais::egal(['valide', 1], [$etat($h), Moteur::reprendreTickets()], 'reprise notée puis faite');
    Essais::egal(['en_preparation', 0], [$etat($h), countElementsInTable($prefix . 'reprises')], 'ticket rouvert repris : à recontrôler');

    // Niveau 3 : compté seulement si GLPI a vraiment résolu le ticket.
    $admin();
    $niveaux(3, 3);
    $e = $ticket($client);
    $i = $sav($num('D'), $e);
    $message();
    $solution = new ITILSolution();
    (new Ticket())->update(['id' => $e, 'name' => 'Sans changement d\'état']);
    Essais::egal(0, (int) $lire($i)['aurait_bloque'], 'autre modification : rien de compté');
    $solution->add(['itemtype' => 'Ticket', 'items_id' => $e, 'content' => 'Réparé']);
    Essais::egal([1, 1], [(int) $lire($i)['aurait_bloque'], countElementsInTable($prefix . 'evenements', ['fiches_id' => $i['id'], 'action' => 'aurait_bloque'])], 'solution : compté une fois');
    Essais::vrai(str_contains($message(), 'aurait été bloqué'), 'solution : averti');
    $niveaux(4, 4);

    // Client connecté à l'interface simplifiée : ni PC, ni nom, ni motif, et aucune trace.
    $k = $ticket($client);
    $j = $sav($num('E'), $k);
    $message();
    $avant = $_SESSION['glpiactiveprofile']['interface'];
    $_SESSION['glpiactiveprofile']['interface'] = 'helpdesk';
    $nb = countElementsInTable($prefix . 'evenements', ['fiches_id' => $j['id']]);
    (new Ticket())->update(['id' => $k, 'status' => Ticket::SOLVED]);
    Essais::vrai($statut($k) !== Ticket::SOLVED && $_SESSION['MESSAGE_AFTER_REDIRECT'] === [], 'interface simplifiée : bloqué, sans rien dire du contrôle', $_SESSION['MESSAGE_AFTER_REDIRECT']);
    $_SESSION['glpiactiveprofile']['interface'] = $avant;
    Essais::egal($nb, countElementsInTable($prefix . 'evenements', ['fiches_id' => $j['id']]), 'interface simplifiée : aucune trace');

    // « Aucun matériel concerné » répondu par erreur.
    $l = $ticket($client);
    Lien::declarerSansMateriel($l);
    Essais::vrai(Lien::sansMateriel($l), 'réponse gardée');
    Lien::annulerSansMateriel($l);
    Essais::vrai(!Lien::sansMateriel($l), 'réponse annulée');
    Essais::refuse(static fn() => Lien::annulerSansMateriel($l), 'annuler deux fois', 'déjà annulée');
};

// ---- Recherche et rappels ---------------------------------------------------------------------------------------------

$parties['recherche'] = static function () use ($num, $neuf, $sav, $ticket, $client, $autre, $niveaux, $login, $admin, $lire, $mails, $techA, $techB, $respA, $respB, $user, $groups_id, $entity, $DB, $ok, $suite): void {
    $niveaux(4, 4);
    $DB->update(Fiche::getTable(), ['statut' => 'clos', 'code_actif' => null], ['statut' => Fiche::ACTIFS]);
    $nb = static function (string $class, array $criteria): int {
        $data = Search::getDatas($class, ['criteria' => $criteria, 'reset' => 'reset', 'is_deleted' => 0, 'start' => 0]);
        return (int) ($data['data']['totalcount'] ?? -1);
    };
    $login('technicien.a');
    $bc = 'BC' . $num('A');
    $a  = $neuf($num('A'), $client, ['commande' => $bc, 'quantite' => 2]);
    $login('technicien.b');
    $b = $neuf($num('A'), $client, ['commande' => $bc, 'type_appareil' => 'fixe', 'reponses' => $ok('neuf', 'fixe')]);
    $admin();
    $tout = countElementsInTable(Fiche::getTable());
    $crit = static fn(int $field, string $type, $value, string $link = 'AND'): array => [['link' => $link, 'field' => $field, 'searchtype' => $type, 'value' => $value]];
    Essais::egal([2, $tout - 2, $tout - 2, 2], [
        $nb(Fiche::class, $crit(3, 'equals', 'actives')), $nb(Fiche::class, $crit(3, 'notequals', 'actives')),
        $nb(Fiche::class, $crit(3, 'equals', 'actives', 'AND NOT')), $nb(Fiche::class, $crit(3, 'notequals', 'actives', 'AND NOT')),
    ], 'état « En cours » : est, n\'est pas, sauf, sauf n\'est pas');

    $vue = PluginControledepartAverifier::class;
    Essais::egal([1, 1, 1, 0], [$nb($vue, []), $nb($vue, $crit(11, 'equals', $techA)), $nb($vue, $crit(11, 'equals', $techB)), $nb($vue, $crit(11, 'equals', $respA))], '« À vérifier » : lot trouvé par chacun de ses techniciens');
    Essais::egal([1, 1, 0, 0], [$nb($vue, $crit(7, 'equals', 'portable')), $nb($vue, $crit(7, 'equals', 'fixe')), $nb($vue, $crit(7, 'equals', 'tablette')), $nb($vue, $crit(7, 'notequals', 'fixe'))], '« À vérifier » : lot trouvé par chacun de ses types');

    // Refus et motifs : pour les responsables seulement.
    $options = static fn(): array => array_column((new Fiche())->rawSearchOptions(), 'id');
    $login('technicien.a');
    Essais::egal([], array_values(array_intersect([17, 18, 29], $options())), 'technicien : ni refus, ni motifs, ni défauts dans la recherche');
    $login('responsable.a');
    Essais::egal(3, count(array_intersect([17, 18, 29], $options())), 'responsable : les trois');

    // Rappels : un seul mail pour tout ce qui attend, et chacun ne voit que ses clients.
    $admin();
    $task = new CronTask();
    $task->getFromDBbyName(PluginControledepartRelance::class, 'relance');
    $run  = static fn(): int => PluginControledepartRelance::cronRelance($task);
    $c    = $neuf($num('B'), $autre, ['modele' => '<a href="https://exemple.invalid">PC</a>']);
    $old  = date('Y-m-d H:i:s', time() - 3 * HOUR_TIMESTAMP);
    $DB->update(Fiche::getTable(), ['date_demande' => $old], ['id' => $a['id']]);
    Essais::egal(2, $mails('relance', $run), 'un PC en retard, deux qui attendent : un seul rappel par responsable');
    $mail = $DB->request(['FROM' => 'glpi_queuednotifications', 'WHERE' => ['itemtype' => Fiche::class, 'event' => 'relance'], 'ORDER' => 'id DESC', 'LIMIT' => 1])->current();
    Essais::vrai(str_contains($mail['body_text'], $a['code']) && str_contains($mail['body_text'], $c['code']), 'rappel : tous les PC qui attendent');
    Essais::vrai(!str_contains($mail['body_html'], '<a href="https://exemple.invalid"'), 'rappel : un modèle tapé ne devient pas un lien');
    Essais::vrai(str_contains($mail['body_text'], Html::convDateTime($old)), 'rappel : date la plus ancienne', $mail['body_text']);
    Essais::egal(0, $mails('relance', $run), 'pas de rafale');

    // Un responsable limité à un client.
    $limite = (int) (new User())->add(['name' => "resp.limite.$suite", 'realname' => 'Limité', 'is_active' => 1, '_profiles_id' => 4, '_entities_id' => $autre, '_is_recursive' => 1]);
    $DB->delete('glpi_profiles_users', ['users_id' => $limite, 'NOT' => ['entities_id' => $autre]]);
    (new UserEmail())->add(['users_id' => $limite, 'is_default' => 1, 'email' => "limite.$suite@exemple.invalid"]);
    (new Group_User())->add(['users_id' => $limite, 'groups_id' => $groups_id]);
    $DB->update(Fiche::getTable(), ['date_demande' => $old, 'date_relance' => null], ['id' => [$a['id'], $b['id'], $c['id']]]);
    $avant = (int) $DB->request(['SELECT' => ['MAX' => 'id AS id'], 'FROM' => 'glpi_queuednotifications'])->current()['id'];
    $run();
    $sent = iterator_to_array($DB->request(['FROM' => 'glpi_queuednotifications', 'WHERE' => ['id' => ['>', $avant], 'event' => 'relance', 'recipient' => "limite.$suite@exemple.invalid"]]), false);
    Essais::vrai(count($sent) === 1 && str_contains($sent[0]['body_text'], $c['code']) && !str_contains($sent[0]['body_text'], $a['code']), 'responsable limité : ses clients seulement', array_column($sent, 'body_text'));
    (new User())->delete(['id' => $limite], true);

    // Refus d'un lot : le mail dit quel PC est en défaut.
    $login('responsable.a');
    Moteur::refuser((int) $b['id'], (int) array_column(Liste::motifs(), 'id', 'name')['Écran']);
    foreach ($DB->request(['FROM' => 'glpi_queuednotifications', 'WHERE' => ['itemtype' => Fiche::class, 'event' => 'refus'], 'ORDER' => 'id DESC', 'LIMIT' => 2]) as $row) {
        Essais::vrai(preg_match('/PC en défaut\s*:?\s*' . preg_quote($b['code'], '/') . '/u', $row['body_text']) === 1, 'refus : le PC en défaut est nommé', $row['body_text']);
    }

    // Matériel d'un autre client : ni marque ni modèle ne se devinent en tapant un numéro.
    $admin();
    $brand  = (int) (new Manufacturer())->add(['name' => "Marque $suite"]);
    $serial = $num('S');
    (new Computer())->add(['name' => 'PC', 'serial' => $serial, 'entities_id' => $client, 'manufacturers_id' => $brand]);
    Essais::egal("Marque $suite", Fiche::materielConnu($serial)['marque'], 'matériel visible : marque reprise');
    Session::changeActiveEntities($autre);
    Essais::vrai(($vu = Fiche::materielConnu($serial)) === null || ($vu['marque'] ?? '') === '', 'matériel d\'un autre client : rien n\'est dit', $vu);
    $admin();
};

// ---- Numéro de série et bon de livraison ------------------------------------------------------------------------------

$parties['bons'] = static function () use ($num, $neuf, $client, $niveaux, $login, $DB, $prefix): void {
    $cas = [
        ['conforme', "Bon de livraison BL-1\nPortable exemple  N° de série : 5CG0000EX1", '5cg0000ex1'],
        ['conforme', 'Quantité 1  5CG 0000 EX1 Portable', '5CG0000EX1'],
        ['conforme', "S/N: AAA0000001, AAA0000002 AAA0000003", 'AAA0000003'],
        ['different', 'N° de série : 5CG0000EX2', '5CG0000EX1'],
        ['different', 'Serial number 5CG0000EX10', '5CG0000EX1'],
        ['different', 'Numéros de série : 5CG0000EX2 5CG0000EX3', '5CG0000EX1'],
        ['non_verifiable', 'Livraison de 3 portables, bon 123456', '5CG0000EX1'],
        ['non_verifiable', '', '5CG0000EX1'],
        ['non_verifiable', "  \u{00A0}\n", '5CG0000EX1'],
        ['non_verifiable', 'N° de série : voir le carton', '5CG0000EX1'],
        ['non_verifiable', "N° de série :\nBL206743", '5CG0000EX1'],
        ['non_verifiable', "N° de série :\nCommande CC123456 du 12/12/2026", '5CG0000EX1'],
        ['non_verifiable', 'N° de série : BC123456', '5CG0000EX1'],
        ['conforme', "N° de série :\n5CG0000EX1", '5CG0000EX1'],
    ];
    foreach ($cas as [$attendu, $texte, $code]) {
        Essais::egal($attendu, PluginControledepartBon::comparer($texte, $code), "« $texte » et $code");
    }
    Essais::egal('non_verifiable', PluginControledepartBon::comparer('N° de série : 5CG0000EX2', 'G-000123', true), 'numéro interne : jamais sur un bon');
    Essais::egal('non_verifiable', PluginControledepartBon::comparer('N° de série : LIV20260001', '5CG0000EX1', false, 'LIV20260001'), 'le numéro du bon n\'est pas un numéro de série');

    $niveaux(4, 4);
    $login('technicien.a');
    $f = $neuf($num('A'), $client);
    PluginControledepartBon::rattacher([(int) $f['id']], $bl = 'BL' . $num('B'));
    PluginControledepartBon::verifier((int) $f['id'], $bl, 'N° de série : ' . $f['code']);
    Essais::egal('conforme', PluginControledepartBon::pourFiche((int) $f['id'])[0]['comparaison'], 'résultat gardé');
    $login('responsable.a');
    Moteur::changerNumero((int) $f['id'], $num('C'));
    Essais::egal('', PluginControledepartBon::pourFiche((int) $f['id'])[0]['comparaison'], 'numéro corrigé : à comparer de nouveau');
};

// ---- Classe appelée par RP et Gestion ---------------------------------------------------------------------------------

$parties['facade'] = static function () use ($num, $sav, $neuf, $ticket, $client, $niveaux, $login, $admin, $etat, $lire, $mails, $DB, $prefix, $suite): void {
    $serie  = static fn(string ...$codes): string => "Bon de livraison\nPortable exemple\nN° de série : " . implode(' ', $codes);
    $toner  = 'Toner noir, quantité 2';
    $i      = 0;
    $bon    = static function (string $texte, string $nom = '') use (&$i, $suite): array {
        return ['numero' => $nom !== '' ? $nom : 'BL' . $suite . ++$i, 'texte' => $texte];
    };
    $seul   = static fn(int $t, array $bons, array $autres = []): array => ['tickets_id' => $t, 'bons' => $bons, 'autres' => $autres, 'rapport' => false];
    $avant  = static fn(array $sujet): array => PluginControledepartPasserelle::avantSignature($sujet, 'Essai');
    $sortie = static fn(array $sujet, array $c = []): array => PluginControledepartPasserelle::enregistrerSortie($sujet, $c + ['source' => 'essai', 'mode' => 'signature']);
    $valide = static function (array $f) use ($login): void {
        $login('responsable.a');
        Moteur::valider((int) $f['id'], 0, []);
        $login('technicien.a');
    };
    $niveaux(4, 4);
    $login('technicien.a');

    // Un essai refusé ne rattache personne au bon d'un autre.
    $t = $ticket($client);
    $a = $sav($num('A'), $t);
    $valide($a);
    $z  = $num('Z');
    $bz = $bon($serie($z));
    Essais::vrai(!$avant($seul($t, [$bz]))['autorise'], 'bon d\'un PC sans contrôle : refusé');
    $f = $sav($z, $t);
    $valide($f);
    $d = $avant($seul($t, [$bz]));
    Essais::vrai($d['autorise'], 'PC contrôlé ensuite : le bon se signe', $d['message']);
    $r = $sortie($seul($t, [$bz]));
    Essais::egal([[(int) $f['id']], 'valide'], [$r['partis'], $etat($a)], 'seul le PC du bon part');

    // Un PC déjà parti, puis son bon signé : un PC qui a son propre bon n'y est pour rien.
    $t = $ticket($client);
    [$a, $b] = [$sav($num('A'), $t), $sav($num('B'), $t)];
    $valide($b);
    Moteur::enregistrerSortie([(int) $b['id']], ['mode' => 'technicien']);
    [$ba, $bb] = [$bon($serie($a['code'])), $bon($serie($b['code']))];
    $d = $avant($seul($t, [$bb], [$ba]));
    Essais::vrai($d['autorise'], 'bon d\'un PC déjà parti : accepté malgré un autre PC en attente', $d['message']);
    $sortie($seul($t, [$bb], [$ba]));
    Essais::egal(['a_verifier', 1], [$etat($a), countElementsInTable($prefix . 'sorties', ['fiches_id' => $b['id']])], 'l\'autre PC reste, pas de deuxième départ');

    // Bon de fournitures : il ne nomme aucun PC, et celui du ticket a son propre bon.
    $t  = $ticket($client);
    $b  = $sav($num('B'), $t);
    $b2 = $bon($serie($b['code']));
    $b3 = $bon($toner);
    $d  = $avant($seul($t, [$b3], [$b2]));
    Essais::vrai($d['autorise'], 'bon sans PC : pas arrêté par le PC d\'un autre bon', $d['message']);
    $valide($b);
    $sortie($seul($t, [$b3], [$b2]));
    Essais::egal('valide', $etat($b), 'bon sans PC : le PC d\'un autre bon ne part pas avec');

    // Un PC nommé par aucun bon arrête tous les bons, même après un essai.
    $t = $ticket($client);
    [$a, $c] = [$sav($num('A'), $t), $sav($num('C'), $t)];
    $valide($a);
    [$b1, $b3] = [$bon($serie($a['code'])), $bon($toner)];
    Essais::vrai(!$avant($seul($t, [$b1], [$b3]))['autorise'], 'PC sans bon, en attente : le bon attend');
    Essais::vrai(!$avant($seul($t, [$b3], [$b1]))['autorise'], '… l\'autre aussi');
    Essais::vrai(!$avant($seul($t, [$b1], [$b3]))['autorise'], '… et l\'essai n\'a rien débloqué');

    // Avec le rapport : tout part, sauf le PC d'un bon pas encore signé.
    $d = $sortie(['tickets_id' => $t, 'bons' => [$b1], 'rapport' => true]);
    Essais::egal([['parti', 'parti'], [(int) $c['id']]], [[$etat($a), $etat($c)], $d['non_autorises']], 'rapport et bon : le PC sans bon part aussi, « non contrôlé »');
    $t = $ticket($client);
    [$a, $c] = [$sav($num('A'), $t), $sav($num('C'), $t)];
    $sortie(['tickets_id' => $t, 'bons' => [$bon($serie($a['code']))], 'autres' => static fn(): array => [$bon($serie($c['code']))], 'rapport' => true]);
    Essais::egal(['parti', 'a_verifier'], [$etat($a), $etat($c)], 'rapport et bon : le PC d\'un bon pas signé reste');
    Essais::egal(0, countElementsInTable($prefix . 'evenements', ['fiches_id' => $c['id'], 'action' => 'non_controle']), '… il n\'arrête pas la signature : aucune alerte');

    // Rapport et bons : décocher le bon d'un PC pas validé fait signer les autres. Le rapport seul parle de tous les PC.
    $t = $ticket($client);
    [$a, $b, $c] = [$sav($num('A'), $t), $sav($num('B'), $t), $sav($num('C'), $t)];
    $valide($a);
    $valide($b);
    [$ba, $bb, $bc] = [$bon($serie($a['code'])), $bon($serie($b['code'])), $bon($serie($c['code']))];
    $tous = ['tickets_id' => $t, 'bons' => [$ba, $bb, $bc], 'rapport' => true];
    $d    = $avant($tous);
    Essais::egal([false, [$bc['numero']]], [$d['autorise'], array_keys($d['bons'])], 'rapport et trois bons : un seul bon en cause');
    $deux = ['tickets_id' => $t, 'bons' => [$ba, $bb], 'autres' => static fn(): array => [$bc], 'rapport' => true];
    $d    = $avant($deux);
    Essais::vrai($d['autorise'], '… décoché, les deux autres se signent avec le rapport', $d['message']);
    $sortie($deux);
    Essais::egal(['parti', 'parti', 'a_verifier'], [$etat($a), $etat($b), $etat($c)], '… et partent, le troisième reste');
    Essais::vrai(!$avant(['tickets_id' => $t, 'autres' => [$bc]])['autorise'] && !$avant($seul($t, [$bc]))['autorise'], '… son bon, ou le rapport seul, l\'attend toujours');

    // Nom de bon très long.
    $long = 'BON ' . str_repeat('X', 180) . $suite;
    $t    = $ticket($client);
    $a    = $sav($num('L'), $t);
    $valide($a);
    Essais::vrai($avant($seul($t, [$bon($serie($a['code']), $long)]))['autorise'], 'nom de 190 caractères : accepté');
    $sortie($seul($t, [$bon($serie($a['code']), $long)]));
    Essais::egal('parti', $etat($a), '… et son départ est noté');

    // Ticket d'atelier signé sans aucun contrôle : le départ existe quand même.
    $t = $ticket($client);
    Essais::egal(['autorise' => false], array_intersect_key($avant(['tickets_id' => $t, 'atelier' => true]), ['autorise' => 1]), 'atelier sans contrôle : arrêté');
    $n = $mails('non_controle', static fn() => $sortie(['tickets_id' => $t, 'atelier' => true], ['mode' => 'hors_ligne']));
    $f = $DB->request(['FROM' => Fiche::getTable(), 'WHERE' => ['tickets_id' => $t]])->current();
    Essais::egal(['parti', 1, 1, 2], [$f['statut'] ?? '', (int) ($f['numero_interne'] ?? 0), (int) ($f['depart_non_controle'] ?? 0), $n], '… reçu hors ligne : fiche « non contrôlée » et alerte');
    $sortie(['tickets_id' => $t, 'atelier' => true], ['mode' => 'hors_ligne']);
    Essais::egal(1, countElementsInTable(Fiche::getTable(), ['tickets_id' => $t]), '… une seule fois');

    // Ticket rouvert après le départ.
    $t = $ticket($client);
    $a = $sav($num('R'), $t);
    $valide($a);
    $sortie(['tickets_id' => $t]);
    $admin();
    (new Ticket())->update(['id' => $t, 'status' => Ticket::SOLVED]);
    sleep(1);
    (new Ticket())->update(['id' => $t, 'status' => Ticket::ASSIGNED]);
    $login('technicien.a');
    Essais::egal([true, 0, 4], [Lien::peutEtreRevenu($lire($a)), Lien::reponseAttendue($t), Lien::reponseAttendue($t, null, true)], 'ticket rouvert : contrôle exigé seulement si le PC est à l\'atelier');
    Essais::vrai($avant(['tickets_id' => $t])['autorise'] && !$avant(['tickets_id' => $t, 'atelier' => true])['autorise'], '… la signature suit la même règle');
    $b = $sav($a['code'], $t);
    Essais::vrai((int) $b['id'] !== (int) $a['id'] && Lien::reponseAttendue($t, null, true) === 0, '… nouveau contrôle, nouvelle fiche');

    // Niveau 3 : un PC validé, signé avec le bon d'un autre.
    $niveaux(3, 3);
    $t = $ticket($client);
    $a = $sav($num('N'), $t);
    $valide($a);
    $x = $bon($serie($num('AUTRE')));
    $d = $avant($seul($t, [$x]));
    $n = $mails('non_controle', static fn() => $sortie($seul($t, [$x])));
    $f = $lire($a);
    Essais::egal([true, true, 'parti', 1, 0, 0], [$d['autorise'], $d['avertissement'], $f['statut'], (int) $f['aurait_bloque'], (int) $f['depart_non_controle'], $n], 'niveau 3, bon d\'un autre PC : compté « aurait été bloqué », sans alerte');

    // La carte suit le niveau de la fiche, pas celui du client.
    $niveaux(2, 2);
    $t = $ticket($client);
    $a = $sav($num('E'), $t, ['reponses' => (static function (): array {
        $answers = [];
        foreach (Liste::points('sav', 'portable') as $n => $point) {
            $answers[$point['code']] = $n === 0 ? ['reponse' => 'defaut', 'commentaire' => 'Vis manquante'] : ['reponse' => 'ok'];
        }
        return $answers;
    })()]);
    $niveaux(4, 4);
    $login('responsable.a');
    $data = PluginControledepartCarte::donnees($t, 'atelier', ['codes' => [$a['code']]]);
    Essais::egal([false, 2, 'questions'], [$data['pcs'][0]['boss'], $data['pcs'][0]['niveau'], $data['pcs'][0]['mode']], 'fiche au niveau 2 : liste du technicien, même pour un responsable');
    $data = PluginControledepartCarte::donnees($t, 'rapport', ['codes' => [$a['code']], 'atelier' => true]);
    Essais::egal(false, $data['ferme'], '… et la signature reste ouverte');
    $niveaux(1, 1);
    $DB->update(Fiche::getTable(), ['niveau_applique' => 1], ['id' => $a['id']]);
    Essais::egal(null, PluginControledepartCarte::donnees($t, 'atelier', ['codes' => [$a['code']]]), 'niveau 1 : aucune carte');

    // Fenêtre sans signature : rien à y fermer.
    $niveaux(4, 4);
    $login('technicien.a');
    $t = $ticket($client);
    $a = $sav($num('S'), $t);
    Essais::egal([true, false], [PluginControledepartCarte::donnees($t, 'rapport', [])['ferme'], PluginControledepartCarte::donnees($t, 'rapport', ['signature' => false])['ferme']], 'rapport sans signature : rien n\'est fermé');
};

// ---- Phrases affichées -------------------------------------------------------------------------------------------------

$parties['phrases'] = static function () use ($num, $neuf, $sav, $ticket, $client, $niveaux, $login, $lire, $ok): void {
    $niveaux(4, 4);
    $login('technicien.a');
    $dit = static fn(array $f): string => Decision::pourFiche($lire($f))['message'];
    $un  = static fn(string $usage): array => $ok($usage, 'portable', [array_key_first($ok($usage)) => 'Écran rayé']);
    Essais::vrai(str_contains($dit($neuf($num('A'), $client, ['reponses' => $un('neuf')])), 'un point en défaut'), 'PC neuf avec un défaut');
    $t = $ticket($client);
    $a = $sav($num('B'), $t, ['reponses' => $un('sav')]);
    Essais::vrai(str_contains($dit($a), 'un point en défaut'), 'SAV avec un défaut');
    $pc = PluginControledepartCarte::donnees($t, 'rapport', ['codes' => [$a['code']], 'atelier' => true])['pcs'][0];
    Essais::vrai($pc['mode'] === 'questions' && str_contains($pc['note'], 'aucune demande n\'est partie'), '… la carte dit que la demande n\'est pas partie', $pc['note']);
    $b = $neuf($num('C'), $client);
    $login('responsable.a');
    Moteur::valider((int) $b['id'], (int) $lire($b)['tirages_id'], [(int) $b['id']]);
    Moteur::recevoirDeploiement($b['code'], time() + 1);
    Essais::vrai($lire($b)['statut'] === 'en_preparation' && str_contains($dit($b), 'après réinstallation'), 'PC neuf validé puis réinstallé', $dit($b));

    // Fiche terminée : un responsable et un technicien ont le bouton pour refaire un contrôle.
    $login('technicien.a');
    $c = $neuf($num('E'), $client);
    $login('responsable.a');
    Moteur::clore((int) $c['id'], 'Essai');
    foreach (['responsable.a', 'technicien.a'] as $name) {
        $login($name);
        Essais::vrai(str_contains((string) PluginControledepartEcran::fiche($lire($c))['actions']['nouveau'], 'code=' . $c['code']), "fiche fermée, $name : « Nouveau contrôle »");
    }
};

// ---- Retour du constructeur, numéro corrigé, solution refusée -----------------------------------------------------------

$parties['retours'] = static function () use ($num, $sav, $ticket, $client, $niveaux, $login, $admin, $etat, $lire, $ok, $mails, $DB, $prefix): void {
    $avant  = static fn(array $sujet): array => PluginControledepartPasserelle::avantSignature($sujet, 'Essai');
    $sortie = static fn(array $sujet, array $c = []): array => PluginControledepartPasserelle::enregistrerSortie($sujet, $c + ['source' => 'essai', 'mode' => 'signature']);
    $point  = static fn(int $t): array => array_intersect_key(PluginControledepartPasserelle::etat($t), ['autorise' => 1, 'constructeur' => 1, 'a_faire' => 1]);
    $envoi  = ['type_sortie' => 'envoi_constructeur', 'reponses' => [], 'pc_ouvert' => null];
    $valide = static function (array $f) use ($login): void {
        $login('responsable.a');
        Moteur::valider((int) $f['id'], 0, []);
        $login('technicien.a');
    };
    $niveaux(4, 4);
    $login('technicien.a');

    // Départ pas encore noté, puis noté : le client ne signe pas sans nouveau contrôle.
    $t = $ticket($client);
    $a = $sav($num('A'), $t, $envoi);
    $d = $avant(['tickets_id' => $t]);
    Essais::vrai(!$d['autorise'] && str_contains($d['message'], 'refaire le contrôle'), 'envoi constructeur : le client ne signe pas', $d['message']);
    Essais::egal(['autorise' => false, 'a_faire' => false, 'constructeur' => true], $point($t), '… rien à livrer');
    Essais::vrai(Decision::ticket($t)['bloquants'] === [] && Decision::pourFiche($lire($a))['autorise'], '… le ticket se résout, et le départ chez le constructeur reste libre');
    Moteur::enregistrerSortie([(int) $a['id']], ['mode' => 'transporteur']);
    $d = $avant(['tickets_id' => $t]);
    Essais::vrai(!$d['autorise'] && str_contains($d['message'], 'parti chez le constructeur'), 'départ noté : le client ne signe pas non plus', $d['message']);
    Essais::egal(['autorise' => false, 'a_faire' => true, 'constructeur' => true], $point($t), '… un contrôle reste à faire');
    $carte = PluginControledepartCarte::donnees($t, 'rapport', ['codes' => [$a['code']]]);
    Essais::egal([true, 'resume', true], [$carte['ferme'], $carte['pcs'][0]['mode'], $carte['pcs'][0]['refaire']], '… signature fermée, avec le bouton pour refaire le contrôle');
    $n = $mails('non_controle', static fn() => $sortie(['tickets_id' => $t], ['mode' => 'hors_ligne']));
    Essais::egal(['parti', 2, 1], [$etat($a), $n, countElementsInTable($prefix . 'evenements', ['fiches_id' => $a['id'], 'action' => 'non_controle'])], '… signé hors ligne : les responsables sont prévenus');
    $b = $sav($a['code'], $t);
    Essais::vrai((int) $b['id'] !== (int) $a['id'] && $etat($b) === 'a_verifier' && !$avant(['tickets_id' => $t])['autorise'], 'contrôle refait au retour : nouvelle fiche, en attente');
    $valide($b);
    Essais::egal([true, false], [$avant(['tickets_id' => $t])['autorise'], $point($t)['constructeur']], '… validé : le client signe, et la livraison peut se créer');
    $sortie(['tickets_id' => $t]);
    Essais::egal(['parti', 'signature', true], [$etat($b), $lire($b)['sortie_mode'], $avant(['tickets_id' => $t])['autorise']], '… parti, et une deuxième signature ne demande plus rien');

    // Deux PC : celui qui est chez le constructeur ne gêne pas l'autre, et ne part pas avec le client.
    $t = $ticket($client);
    [$a, $b] = [$sav($num('B'), $t, $envoi), $sav($num('C'), $t)];
    $valide($b);
    Essais::egal([true, false], [$avant(['tickets_id' => $t])['autorise'], $point($t)['constructeur']], 'deux PC : le PC validé se rend');
    $sortie(['tickets_id' => $t]);
    Essais::egal(['controle', 'parti'], [$etat($a), $etat($b)], '… l\'autre attend toujours son envoi');
    Essais::vrai(!$avant(['tickets_id' => $t])['autorise'], '… resté seul, il demande un contrôle');

    // Le bon qui nomme ce PC suit la même règle.
    $bon = ['numero' => 'BLC' . $a['id'], 'texte' => "Bon de livraison\nN° de série : " . $a['code']];
    Essais::vrai(!$avant(['tickets_id' => $t, 'bons' => [$bon], 'rapport' => false])['autorise'], 'bon du PC envoyé au constructeur : arrêté');

    // Niveau 3 : averti et compté. Niveau 2 : libre. Ticket résolu : rien n'est réclamé.
    $niveaux(3, 3);
    $t = $ticket($client);
    $a = $sav($num('D'), $t, $envoi);
    $d = $avant(['tickets_id' => $t]);
    Essais::egal([true, true, true], [$d['autorise'], $d['avertissement'], $point($t)['constructeur']], 'niveau 3 : averti');
    $sortie(['tickets_id' => $t]);
    Essais::egal(['parti', 1, 0], [$etat($a), (int) $lire($a)['aurait_bloque'], (int) $lire($a)['depart_non_controle']], '… et compté « aurait été bloqué »');
    $niveaux(2, 2);
    $t = $ticket($client);
    $sav($num('E'), $t, $envoi);
    $d = $avant(['tickets_id' => $t]);
    Essais::egal([true, false, true], [$d['autorise'], $d['avertissement'], $point($t)['constructeur']], 'niveau 2 : libre');
    $niveaux(4, 4);
    $t = $ticket($client);
    $a = $sav($num('F'), $t, $envoi);
    Moteur::enregistrerSortie([(int) $a['id']], ['mode' => 'transporteur']);
    $DB->update('glpi_tickets', ['status' => Ticket::SOLVED], ['id' => $t]);
    Essais::vrai($avant(['tickets_id' => $t])['autorise'], 'ticket résolu : rien de plus à contrôler');

    // Numéro corrigé sur la fiche : une fenêtre ouverte avant porte encore l'ancien.
    $t = $ticket($client);
    $a = $sav($num('G'), $t);
    $x = $num('GX');
    $login('responsable.a');
    Moteur::changerNumero((int) $a['id'], $x);
    Essais::egal([$a['code'] => $x], PluginControledepartPasserelle::numeros($t), 'numéro corrigé : ancien et nouveau');
    $login('technicien.a');
    $reponses = static fn(string $code): array => ['cd_pc' => ['p' => ['code' => $code, 'type_appareil' => 'portable', 'type_sortie' => 'normal', 'pc_ouvert' => '0', 'reponses' => $ok('sav')]]];
    PluginControledepartCarte::enregistrer($t, [['serial' => $a['code'], 'avant' => $a['code']]], $reponses($a['code']), true);
    Essais::egal([[$x], 'a_verifier'], [array_column(Decision::fichesDuTicket($t), 'code'), $etat($a)], '… la réponse va au bon PC, sans fiche en double');
    PluginControledepartCarte::enregistrer($t, [['serial' => $x, 'avant' => $x], ['serial' => $a['code'], 'avant' => '']], $reponses($a['code']), true);
    Essais::egal([2, []], [count(Decision::fichesDuTicket($t)), PluginControledepartPasserelle::numeros($t)], '… tapé exprès, l\'ancien numéro est celui d\'un autre PC');

    // Faux numéro dans le rapport d'atelier : le message dit où aller.
    $data = PluginControledepartCarte::donnees($t, 'atelier', ['codes' => ['0000000']]);
    $faux = array_values(array_filter($data['pcs'], static fn(array $pc): bool => $pc['code'] === '0000000'))[0] ?? [];
    Essais::vrai(($faux['mode'] ?? '') === 'resume' && str_contains($faux['detail'] ?? '', 'Nouveau contrôle'), 'faux numéro : dit tout de suite, avec la marche à suivre', $faux);

    // Solution refusée : le texte revient dans le formulaire, une seule fois.
    $admin();
    $t = $ticket($client);
    $sav($num('H'), $t);
    Essais::vrai(!(new ITILSolution())->add(['itemtype' => Ticket::class, 'items_id' => $t, 'content' => '<p>Carte mère changée</p>']), 'solution refusée');
    $_SESSION['MESSAGE_AFTER_REDIRECT'] = [];
    $form = static function (int $tickets_id): array {
        $item = new Ticket();
        $item->getFromDB($tickets_id);
        $solution = new ITILSolution();
        $solution->getEmpty();
        ob_start();
        Lien::formulaireSolution(['item' => $solution, 'options' => ['item' => $item]]);
        return [str_contains((string) ob_get_clean(), 'ne peut pas encore être résolu'), (string) $solution->fields['content']];
    };
    Essais::egal([false, ''], $form($ticket($client)), 'autre ticket : rien à dire, aucun texte repris');
    Essais::egal([true, '<p>Carte mère changée</p>'], $form($t), 'le formulaire dit ce qui bloque et garde le texte');
    Essais::egal([true, ''], $form($t), '… une seule fois');
};

// ---- Ticket d'atelier jamais contrôlé, période de transition ------------------------------------------------------------

$parties['transition'] = static function () use ($num, $ticket, $client, $niveaux, $login, $admin, $mails, $DB, $prefix): void {
    $admin();
    $niveaux(4, 4);
    $cat = (int) (new ITILCategory())->add(['name' => 'Atelier transition ' . $num('CAT'), 'entities_id' => 0, 'is_recursive' => 1]);
    Reglages::set(['tickets_categories' => json_encode([$cat])]);
    $avec = static function (array $serials) use ($ticket, $client, $cat): int {
        $t = $ticket($client, ['itilcategories_id' => $cat]);
        foreach ($serials as $serial) {
            $pc = (int) (new Computer())->add(['name' => "PC $serial", 'serial' => $serial, 'entities_id' => $client]);
            (new Item_Ticket())->add(['tickets_id' => $t, 'itemtype' => Computer::class, 'items_id' => $pc]);
        }
        return $t;
    };
    $etats = static fn(int $t): array => array_map(static fn(array $f): array => [$f['code'], $f['statut'], (int) $f['numero_interne'], (int) $f['depart_non_controle'], (int) $f['aurait_bloque']],
        array_values(Decision::fichesDuTicket($t)));
    $signe = static fn(int $t): array => PluginControledepartPasserelle::enregistrerSortie(['tickets_id' => $t], ['source' => 'rp', 'mode' => 'hors_ligne']);

    [$a, $b] = [$num('A'), $num('B')];
    $t = $avec([$a, $b, '0000000']);
    Essais::vrai(!PluginControledepartPasserelle::avantSignature(['tickets_id' => $t])['autorise'], 'niveau 4 : jamais contrôlé, la signature est fermée');
    $n = $mails('non_controle', static fn() => $signe($t));
    Essais::egal([[[$a, 'parti', 0, 1, 0], [$b, 'parti', 0, 1, 0]], 2], [$etats($t), $n], '… signé hors ligne : une fiche par PC, avec son vrai numéro, un seul mail par responsable');
    $signe($t);
    Essais::egal(2, count(Decision::fichesDuTicket($t)), '… deuxième page de la même signature : rien de plus');
    $t = $avec([]);
    $signe($t);
    Essais::vrai(preg_match('/^G-\d+$/', (string) ($etats($t)[0][0] ?? '')) === 1 && $etats($t)[0][2] === 1, 'aucun numéro connu : un numéro interne', $etats($t));

    Reglages::set(['transition_fin' => date('Y-m-d')]);
    $c = $num('C');
    $t = $avec([$c]);
    $d = PluginControledepartPasserelle::avantSignature(['tickets_id' => $t]);
    Essais::egal([true, true], [$d['autorise'], $d['avertissement']], 'transition : averti, pas bloqué');
    $n = $mails('non_controle', static fn() => $signe($t));
    Essais::egal([[[$c, 'parti', 0, 0, 1]], 0], [$etats($t), $n], '… parti, compté « aurait été bloqué », sans alerte');
    $d = $num('CA');
    $carte = PluginControledepartCarte::donnees($avec([$d]), 'rapport', ['atelier' => true, 'codes' => [$d]]);
    Essais::egal([false, true], [$carte['ferme'], $carte['avertissement']], '… dans le rapport d\'atelier aussi : signature ouverte, avec le message');
    $t = $avec([$num('D')]);
    (new Ticket())->update(['id' => $t, 'status' => Ticket::SOLVED]);
    Essais::egal(Ticket::SOLVED, (int) $DB->request(['FROM' => 'glpi_tickets', 'WHERE' => ['id' => $t]])->current()['status'], '… le ticket se résout aussi');
    Reglages::set(['transition_fin' => '']);
    $t = $avec([$num('E')]);
    (new Ticket())->update(['id' => $t, 'status' => Ticket::SOLVED]);
    Essais::vrai((int) $DB->request(['FROM' => 'glpi_tickets', 'WHERE' => ['id' => $t]])->current()['status'] !== Ticket::SOLVED, 'transition finie : de nouveau bloqué');
    Reglages::set(['tickets_categories' => '[]']);
    $_SESSION['MESSAGE_AFTER_REDIRECT'] = [];

    // Pages du plugin : un lien visible vers chacune, sauf celle où l'on est.
    $login('responsable.a');
    $menu  = PluginControledepartMenu::getMenuContent();
    $liens = static fn(array $links): array => array_values(array_intersect(['Contrôles', 'Lots', 'Suivi'], array_map(static fn(string $k): string => trim(strip_tags($k)), array_keys($links))));
    Essais::egal([['Contrôles', 'Lots', 'Suivi'], ['Lots', 'Suivi'], ['Contrôles', 'Suivi'], ['Contrôles', 'Lots']],
        [$liens($menu['links']), $liens($menu['options']['fiche']['links']), $liens($menu['options']['lot']['links']), $liens($menu['options']['suivi']['links'])], 'liens en haut des pages');
};

// ---- Suivi : chaque nombre est celui de la liste qu'il ouvre --------------------------------------------------------------

$parties['suivi'] = static function () use ($num, $sav, $ticket, $client, $autre, $niveaux, $login, $admin, $lire, $DB, $prefix): void {
    $login('responsable.a');
    // GLPI garde les colonnes de la première personne qui a cherché : une vraie page n'en a qu'une.
    \Glpi\Search\SearchOption::clearSearchOptionCache(PluginControledepartPassage::class);
    $cartes = static function (int $jours = 7): array {
        $found = [];
        foreach (PluginControledepartSuivi::donnees($jours)['cartes'] as $card) {
            if ($card['lien'] !== '') {
                parse_str((string) parse_url($card['lien'], PHP_URL_QUERY), $query);
                $class = str_contains($card['lien'], 'averifier') ? PluginControledepartAverifier::class : PluginControledepartPassage::class;
                $list  = Search::getDatas($class, ['criteria' => $query['criteria'] ?? [], 'reset' => 'reset', 'is_deleted' => 0]);
                $found[$card['nom']] = [$card['nombre'], $class === PluginControledepartAverifier::class ? $card['nombre'] : (int) $list['data']['totalcount']];
            }
        }
        return $found;
    };
    $nb = static fn(string $nom): int => $cartes()[$nom][0];
    $niveaux(3, 3);
    $avant = $nb('Auraient été bloqués');
    $login('technicien.a');
    $f     = array_map(static fn(string $n): array => $sav($num($n), $ticket($client)), ['A', 'B', 'C']);
    $login('responsable.a');
    $DB->update($prefix . 'passages', ['date_creation' => date('Y-m-d H:i:s', strtotime('-20 days'))], ['id' => array_column($f, 'id')]);
    Moteur::enregistrerSortie([(int) $f[0]['id']], ['mode' => 'signature']);
    Moteur::enregistrerSortie([(int) $f[1]['id']], ['mode' => 'signature', 'date' => date('Y-m-d H:i:s', strtotime('-10 days'))]);
    Essais::egal($avant + 1, $nb('Auraient été bloqués'), 'fiche de 20 jours : partie aujourd\'hui, elle compte sur 7 jours ; partie il y a 10 jours, non');
    $all = $cartes();
    Essais::vrai(count($all) >= 6 && array_filter($all, static fn(array $n): bool => $n[0] !== $n[1]) === [], 'chaque nombre est celui de sa liste', $all);
    Moteur::annulerDepart((int) $f[0]['id'], 'Client absent');
    Essais::egal([$avant, 0], [$nb('Auraient été bloqués'), (int) $lire($f[0])['aurait_bloque']], 'départ annulé : il ne compte plus');

    // Technicien d'un outil relié, sans compte GLPI associé : aucun mail possible, la page le dit et le suivi le compte.
    $ids  = array_map(static fn(array $x): int => (int) $x['id'], $f);
    $name = 'Technicien inconnu ' . $num('Z');
    Essais::egal([], Moteur::sansCompte($ids), 'techniciens connus : rien à dire');
    $DB->update($prefix . 'passages', ['users_id_tech' => 0, 'tech_nom' => $name, 'nb_refus' => 1], ['id' => [$ids[0], $ids[2]]]);
    $DB->update($prefix . 'passages', ['tech_nom' => $name], ['id' => $ids[1]]);
    Essais::egal([$name], Moteur::sansCompte($ids), 'technicien sans compte GLPI : nommé une fois');
    $DB->update($prefix . 'passages', ['date_creation' => date('Y-m-d H:i:s')], ['id' => $ids]);
    $row = array_values(array_filter(PluginControledepartSuivi::donnees(7)['techniciens'], static fn(array $t): bool => $t['nom'] === $name))[0] ?? null;
    parse_str((string) parse_url($row['lien'] ?? '', PHP_URL_QUERY), $query);
    Essais::egal([2, 2, 2], [$row['refuses'] ?? null, $row['total'] ?? null,
        (int) Search::getDatas(PluginControledepartPassage::class, ['criteria' => $query['criteria'] ?? [], 'reset' => 'reset', 'is_deleted' => 0])['data']['totalcount']],
        '… compté dans « Refus par technicien », avec sa liste');

    // Plugin copié mais pas encore mis à jour : GLPI le met à part, la page dit de le mettre à jour avant de l'activer.
    if (!Plugin::isPluginActive('rp') && !(new Plugin())->getFromDBbyDir('rp')) {
        $DB->insert('glpi_plugins', ['directory' => 'rp', 'name' => 'RP', 'version' => '3.3.10', 'state' => Plugin::NOTUPDATED]);
        $id = $DB->insertId();
        $rp = PluginControledepartLiaison::etats()[0];
        Essais::vrai($rp['etat'] === 'maj' && str_contains($rp['faire'], 'à jour, puis'), 'RP à mettre à jour : la page « Liaisons » le dit', $rp);
        $DB->delete('glpi_plugins', ['id' => $id]);
    }

    // Logo de la feuille : retiré, son document part avec lui, sauf s'il sert ailleurs.
    $admin();
    foreach ([[0, 'logo retiré : son document ne reste pas'], [1, 'logo utilisé ailleurs : son document reste']] as [$ailleurs, $texte]) {
        $DB->insert('glpi_documents', ['name' => 'Logo d\'essai', 'entities_id' => 0, 'filepath' => '']);
        $id = (int) $DB->insertId();
        if ($ailleurs === 1) {
            $DB->insert('glpi_documents_items', ['documents_id' => $id, 'items_id' => 1, 'itemtype' => 'Ticket']);
        }
        PluginControledepartConfig::set(['feuille_logo' => $id]);
        PluginControledepartFeuille::effacerLogo();
        Essais::egal([$ailleurs, 0], [countElementsInTable('glpi_documents', ['id' => $id]), (int) PluginControledepartConfig::get('feuille_logo')], $texte);
    }

    // Client hors du périmètre du compte : refusé, et son nom ne revient pas dans la page.
    Session::changeActiveEntities($autre);
    $page = PluginControledepartEcran::nouveau(['etape' => 2, 'code' => $num('H'), 'origine' => 'neuf', 'entities_id' => $client]);
    Essais::egal([1, null], [$page['etape'], $page['v']['entities_id']], 'client hors du périmètre : pas repris dans la page');
    Essais::vrai(str_contains($page['erreur'], 'pas accès à ce client'), '… et la page le dit', $page['erreur']);
    $login('responsable.a');
    $niveaux(4, 4);
};

// ---- Avec Gestion : bon écrit pour un autre PC --------------------------------------------------------------------------

$parties['gestion'] = static function () use ($num, $sav, $ticket, $client, $niveaux, $login, $etat, $lire, $DB, $prefix): void {
    if (!Plugin::isPluginActive('gestion')) {
        dire("       (Gestion n'est pas installé : partie passée)");
        return;
    }
    require_once PLUGIN_GESTION_DIR . '/vendor/autoload.php';
    $bon = static function (int $tickets_id, string $serie) use ($DB, $client): string {
        $number = 'BL' . random_int(100000000, 999999999);
        $folder = GLPI_DOC_DIR . '/PDF/bl';
        is_dir($folder) || mkdir($folder, 0777, true);
        $pdf = new FPDF();
        $pdf->AddPage();
        $pdf->SetFont('Helvetica', '', 12);
        $pdf->Cell(0, 10, "Bon de livraison $number", 0, 1);
        $pdf->Cell(0, 10, "Numero de serie : $serie", 0, 1);
        $pdf->Output('F', "$folder/$number.pdf");
        $DB->insert('glpi_documents', ['name' => $number, 'filename' => "$number.pdf", 'filepath' => "PDF/bl/$number.pdf", 'sha1sum' => sha1_file("$folder/$number.pdf"), 'mime' => 'application/pdf', 'entities_id' => $client]);
        $doc = (int) $DB->insertId();
        $DB->insert('glpi_plugin_gestion_surveys', ['tickets_id' => $tickets_id, 'entities_id' => $client, 'url_bl' => 'PDF/bl/', 'bl' => $number, 'bl_number' => $number, 'signed' => 0, 'doc_id' => $doc, 'save' => 'Local', 'date_creation' => date('Y-m-d H:i:s')]);
        return $number;
    };
    $avant = static fn(int $t, string $number): array
        => PluginControledepartPasserelle::avantSignature(['tickets_id' => $t, 'bons' => [$b = PluginGestionDepart::parNumero($number)], 'rapport' => false,
            'autres' => static fn(): array => PluginGestionDepart::autres([$t], [$b['surveys_id']])], 'Essai');
    $niveaux(4, 4);
    $login('technicien.a');
    $t = $ticket($client);
    $a = $sav($num('A'), $t);
    $n = $bon($t, $num('AUTRE'));
    Essais::egal([], PluginControledepartPasserelle::bonsDifferents($lire($a)), 'pas encore validé : les bons ne sont pas relus');
    $login('responsable.a');
    Moteur::valider((int) $a['id'], 0, []);
    Essais::egal([$n], PluginControledepartPasserelle::bonsDifferents($lire($a)), 'validé : le bon écrit pour un autre PC est montré');
    $d = $avant($t, $n);
    Essais::egal([false, ['bl_different']], [$d['autorise'], $d['motifs']], '… il ne se signe pas', $d['message']);
    $page = PluginControledepartEcran::fiche($lire($a));
    Essais::vrai($page['differents'] === [$n] && !empty($page['actions']['forcer']), '… la fiche le dit, et propose « Forcer » à un responsable', $page['actions']);
    Essais::vrai(empty($page['actions']['depart']), '… « Enregistrer le départ » est fermé');
    $niveaux(3, 3);
    Essais::vrai(!empty(PluginControledepartEcran::fiche($lire($a))['actions']['depart']), '… niveau 3 : le départ reste possible, avec l\'avertissement');
    $niveaux(4, 4);
    PluginControledepartPasserelle::garderBonsDuPc($lire($a));
    Moteur::forcer([(int) $a['id']], 'Autre', 'Le bon est juste');
    Essais::egal(['force', true, []], [$etat($a), $avant($t, $n)['autorise'], PluginControledepartPasserelle::bonsDifferents($lire($a))], 'forcé : le bon se signe');
    Essais::vrai(countElementsInTable($prefix . 'evenements', ['fiches_id' => $a['id'], 'action' => 'bon', 'message' => ['LIKE', "$n : %"]]) === 1, '… l\'historique garde ce qui a été forcé');
    PluginControledepartPasserelle::enregistrerSortie(['tickets_id' => $t, 'bons' => [PluginGestionDepart::parNumero($n)], 'rapport' => false], ['source' => 'gestion', 'mode' => 'signature']);
    Essais::egal('parti', $etat($a), '… et le PC part avec ce bon');

    // Deux bons sur le ticket : le PC part avec celui qui porte son numéro.
    $login('technicien.a');
    $t = $ticket($client);
    $a = $sav($num('B'), $t);
    [$n, $x] = [$bon($t, $num('AUTRE')), $bon($t, $a['code'])];
    $login('responsable.a');
    Moteur::valider((int) $a['id'], 0, []);
    Essais::egal([[], true], [PluginControledepartPasserelle::bonsDifferents($lire($a)), $avant($t, $x)['autorise']], 'deux bons : celui du PC se signe, rien à signaler');
    $d = $avant($t, $n);
    Essais::vrai($d['autorise'], '… et l\'autre ne parle pas de ce PC', $d['message']);
};

// ---- Relecture finale : cas trouvés en relisant le code ----------------------------------------------------------------

$parties['relecture'] = static function () use ($num, $sav, $neuf, $ticket, $client, $niveaux, $login, $admin, $etat, $lire, $ok, $mails, $DB, $prefix): void {
    $avant   = static fn(array $sujet): array => PluginControledepartPasserelle::avantSignature($sujet, 'Essai');
    $sortie  = static fn(array $sujet, array $c = []): array => PluginControledepartPasserelle::enregistrerSortie($sujet, $c + ['source' => 'essai', 'mode' => 'signature']);
    $envoi   = ['type_sortie' => 'envoi_constructeur', 'reponses' => [], 'pc_ouvert' => null];
    $actions = static fn(array $f): array => PluginControledepartEcran::fiche($lire($f))['actions'];
    $valide  = static function (array $f) use ($login): void {
        $login('responsable.a');
        Moteur::valider((int) $f['id'], 0, []);
        $login('technicien.a');
    };
    $niveaux(4, 4);
    $login('technicien.a');

    // Un bon signé seul, qui ne nomme aucun PC (un toner), quand le PC du ticket est chez le constructeur.
    $t = $ticket($client);
    $a = $sav($num('A'), $t, $envoi);
    $toner = [['numero' => 'BLT' . $a['id'], 'texte' => "Bon de livraison\nToner noir, quantité 2"]];
    Essais::vrai($avant(['tickets_id' => $t, 'bons' => $toner, 'rapport' => false])['autorise'], 'bon de toner, PC pas encore envoyé : signé');
    $sortie(['tickets_id' => $t, 'bons' => $toner, 'rapport' => false]);
    Essais::egal('controle', $etat($a), '… et le PC n\'est pas noté parti');
    Moteur::enregistrerSortie([(int) $a['id']], ['mode' => 'transporteur']);
    Essais::vrai($avant(['tickets_id' => $t, 'bons' => $toner, 'rapport' => false])['autorise'], 'bon de toner, PC chez le constructeur : signé');
    Essais::vrai(!$avant(['tickets_id' => $t, 'bons' => $toner])['autorise'], '… signé avec le rapport d\'intervention : arrêté');
    $nomme = [['numero' => 'BLN' . $a['id'], 'texte' => "Bon de livraison\nN° de série : " . $a['code']]];
    Essais::vrai(!$avant(['tickets_id' => $t, 'bons' => $nomme, 'rapport' => false])['autorise'], '… le bon qui nomme ce PC reste arrêté');

    // Remplacé par le constructeur : le PC ne revient pas, un responsable ferme sa fiche et le départ reste noté.
    Essais::refuse(static fn() => Moteur::clore((int) $a['id'], 'Remplacé'), 'PC remplacé : le technicien ne ferme pas la fiche');
    $login('responsable.a');
    Essais::egal([true, true], [$actions($a)['clore'], $actions($a)['annuler_depart']], '… un responsable a le bouton');
    Moteur::clore((int) $a['id'], 'Remplacé par un autre PC');
    $f = $lire($a);
    Essais::egal(['clos', 'transporteur', true], [$f['statut'], $f['sortie_mode'], $f['date_sortie'] !== null], '… fiche fermée, avec son départ');
    Essais::egal([true, false], [$avant(['tickets_id' => $t])['autorise'], PluginControledepartPasserelle::etat($t)['constructeur']], '… et le client peut signer');
    $login('technicien.a');
    $b = $sav($num('B'), $ticket($client));
    $valide($b);
    Moteur::enregistrerSortie([(int) $b['id']], ['mode' => 'mains_propres']);
    $login('responsable.a');
    Essais::refuse(static fn() => Moteur::clore((int) $b['id'], 'Essai'), 'PC rendu au client : sa fiche ne se ferme pas');
    Essais::vrai(!$actions($b)['clore'], '… et le bouton n\'y est pas');

    // Revenu avec une nouvelle fiche : l'ancien départ ne s'annule plus.
    $login('technicien.a');
    $c = $sav($num('C'), $t2 = $ticket($client), $envoi);
    Moteur::enregistrerSortie([(int) $c['id']], ['mode' => 'transporteur']);
    $n = $sav($c['code'], $t2);
    $login('responsable.a');
    Essais::egal([false, false], [$actions($c)['annuler_depart'], $actions($c)['clore']], 'PC revenu avec une nouvelle fiche : l\'ancienne ne change plus');
    Essais::vrai($actions($n)['refaire'], '… la nouvelle, si');

    // Niveau 1 : rien n'est annoncé, même pour un PC envoyé au constructeur avant le changement de réglage.
    $login('technicien.a');
    $t = $ticket($client);
    $a = $sav($num('D'), $t, $envoi);
    $niveaux(1, 1);
    Essais::egal([true, false], array_values(array_intersect_key(PluginControledepartPasserelle::etat($t), ['autorise' => 1, 'constructeur' => 1])), 'niveau 1 : la livraison n\'attend pas');
    $login('responsable.a');
    Essais::vrai(!$actions($a)['refaire'], '… et « Refaire le contrôle » n\'est pas proposé');
    $niveaux(4, 4);

    // Marque et modèle : une personne qui les vide les retire, un outil relié qui ne les donne pas n'y touche pas.
    $login('technicien.a');
    $f = $sav($num('E'), $ticket($client), ['marque' => 'Marque exemple', 'modele' => 'Modèle 1']);
    $login('responsable.a');
    Moteur::modifierDossier((int) $f['id'], ['marque' => 'Marque exemple', 'modele' => '']);
    Essais::egal(['Marque exemple', ''], [$lire($f)['marque'], $lire($f)['modele']], 'modèle vidé : retiré');
    $login('technicien.a');
    $sav($f['code'], (int) $f['tickets_id'], ['marque' => '']);
    Essais::egal('Marque exemple', $lire($f)['marque'], '… un nouveau contrôle sans marque la garde');

    // Fenêtre des rapports : chaque PC est enregistré à part. Celui sans réponse attend, celui à moitié rempli est refusé seul.
    $t = $ticket($client);
    [$x, $y, $z] = [$num('F'), $num('G'), $num('H')];
    $ligne = static fn(string $code, array $more = []): array => $more + ['code' => $code, 'type_appareil' => 'portable', 'type_sortie' => 'normal', 'pc_ouvert' => '1', 'reponses' => $ok('sav')];
    $pcs   = static fn(string ...$codes): array => array_map(static fn(string $code): array => ['serial' => $code, 'avant' => $code], $codes);
    $vide  = ['pc_ouvert' => '', 'reponses' => array_map(static fn(array $r): array => ['reponse' => ''], $ok('sav'))];
    PluginControledepartCarte::enregistrer($t, $pcs($x, $y), ['cd_pc' => ['a' => $ligne($x), 'b' => $ligne($y, $vide)]], false);
    Essais::egal([$x], array_column(Decision::fichesDuTicket($t), 'code'), 'un PC répondu, l\'autre vide : le premier est enregistré');
    $demi = $ok('sav');
    unset($demi[array_key_first($demi)]);
    Essais::refuse(static fn() => PluginControledepartCarte::enregistrer($t, $pcs($y, $z), ['cd_pc' => ['b' => $ligne($y, ['reponses' => $demi]), 'c' => $ligne($z)]], false), 'un PC à moitié rempli : refusé', $y);
    $codes = array_column(Decision::fichesDuTicket($t), 'code');
    sort($codes);
    Essais::egal([$x, $z], $codes, '… sans perdre l\'autre');
    Essais::refuse(static fn() => PluginControledepartCarte::enregistrer($t, $pcs($y), ['cd_pc' => ['b' => $ligne($y, $vide)]], false), 'aucune réponse du tout : refusé, rien n\'est cru enregistré');

    // Rapport d'atelier avec signature, niveau 3, PC jamais contrôlé : prévenu et compté.
    $niveaux(3, 3);
    $t = $ticket($client);
    $r = $sortie(['tickets_id' => $t, 'atelier' => true]);
    $f = array_values(Decision::fichesDuTicket($t))[0] ?? [];
    Essais::egal([1, 'parti', 1, 0], [count($r['partis']), $f['statut'] ?? '', (int) ($f['aurait_bloque'] ?? 0), (int) ($f['depart_non_controle'] ?? 1)], 'niveau 3, rapport d\'atelier signé sans contrôle : compté « aurait été bloqué »');
    $niveaux(4, 4);

    // Numéro corrigé sur la fiche : la liste proposée par RP suit, sans rien confirmer à la place du technicien.
    if (Plugin::isPluginActive('rp') && is_callable(['PluginRpDepart', 'numerosDetectes'])) {
        [$x, $y] = [$num('M'), $num('MX')];
        $t = $ticket($client, ['content' => "<p>SN : $x</p>"]);
        $f = $sav($x, $t);
        $login('responsable.a');
        $vus = static fn(): array => array_column(PluginRpMateriel::forForm($t)['rows'], 'serial');
        Essais::egal([$x], $vus(), 'RP : le numéro du ticket est proposé');
        Moteur::changerNumero((int) $f['id'], $y);
        Essais::egal([[$y], []], [$vus(), PluginRpMateriel::getForTicket($t)], '… corrigé sur la fiche, il est proposé corrigé, et rien n\'est confirmé');
        $login('technicien.a');
    }

    // Lot de PC neufs : refuser l'un refuse tous ceux qui attendent, et l'écran le dit.
    $lot = 'LOT' . $num('L');
    $one = [];
    foreach (['I', 'J', 'K'] as $name) {
        $one[] = $neuf($num($name), $client, ['commande' => $lot]);
    }
    $login('responsable.a');
    $page = PluginControledepartEcran::fiche($lire($one[0]));
    $nb   = countElementsInTable(Fiche::getTable(), ['plugin_controledepart_lots_id' => $page['f']['plugin_controledepart_lots_id'], 'statut' => 'a_verifier']);
    Essais::egal($nb > 1, $page['lot_entier'], 'lot : la fiche dit que le refus est pour tout le lot');
    Essais::vrai($nb === 3, '… trois PC attendent', $nb);
};

// ---- Verrou occupé ----------------------------------------------------------------------------------------------------

$parties['occupe'] = static function () use ($num, $sav, $ticket, $client, $niveaux, $login, $etat, $lire, $DB, $prefix): void {
    $niveaux(4, 4);
    $login('technicien.a');
    $t = $ticket($client);
    $a = $sav($num('A'), $t);
    // Une autre connexion garde le verrou plus longtemps que l'attente prévue.
    $class = get_class($DB);
    $other = new $class();
    $lock  = $DB->quote('controledepart_' . md5((string) $DB->dbdefault));
    Essais::egal('1', (string) $other->doQuery("SELECT GET_LOCK($lock, 0) AS ok")->fetch_assoc()['ok'], 'verrou pris par une autre page');
    $time = time() - 3600;
    $r    = PluginControledepartPasserelle::enregistrerSortie(['tickets_id' => $t], ['source' => 'essai', 'mode' => 'signature', 'instant' => $time]);
    Essais::egal([true, [], 'a_verifier', 1], [$r['plus_tard'], $r['partis'], $etat($a), countElementsInTable($prefix . 'reprises', ['action' => 'depart'])], 'occupé : le départ est noté pour plus tard');
    $other->doQuery("SELECT RELEASE_LOCK($lock)");
    Moteur::reprendreTickets();
    $f = $lire($a);
    Essais::egal(['parti', date('Y-m-d H:i:s', $time), 1, 0], [$f['statut'], $f['date_sortie'], (int) $f['depart_non_controle'], countElementsInTable($prefix . 'reprises', ['action' => 'depart'])], 'repris ensuite, à l\'heure de la signature');
};

// ---- Rapports contrôlés, onglet du ticket -----------------------------------------------------------------------

$parties['rapports'] = static function () use ($num, $sav, $client, $ticket, $niveaux, $login, $admin, $etat, $mails, $suite, $prefix, $DB): void {
    $serie  = static fn(string $code): string => "PC portable\nNuméro de série : $code";
    $i      = 0;
    $bon    = static function (string $texte) use (&$i, $suite): array {
        return ['numero' => 'BLR' . $suite . ++$i, 'texte' => $texte];
    };
    $avant  = static fn(array $sujet): bool => PluginControledepartPasserelle::avantSignature($sujet, 'Essai')['autorise'];
    $peut   = static fn(array $sujet): bool => PluginControledepartPasserelle::peutPartir($sujet)['autorise'];
    $carte  = static fn(int $t, string $contexte, array $o = []): bool => PluginControledepartPasserelle::carte($t, $contexte, $o) !== '';
    $refus  = static fn(int $t): int => countElementsInTable($prefix . 'evenements', ['tickets_id' => $t, 'action' => 'refus_depart']);
    $niveaux(4, 4);
    $login('technicien.a');
    $t = $ticket($client);
    $a = $sav($num('A'), $t);

    // Les deux cases, comme à l'installation.
    Essais::egal([1, 1], [Reglages::rapportAtelier() ? 1 : 0, Reglages::rapportIntervention() ? 1 : 0], 'au départ : les deux rapports');
    Essais::egal([false, false, true, true], [$avant(['tickets_id' => $t]), $peut(['tickets_id' => $t]), $carte($t, 'rapport'), $carte($t, 'atelier')], 'les deux rapports attendent');

    // Rapport d'atelier seul.
    Reglages::set(['rapport_intervention' => 0]);
    $n = $refus($t);
    Essais::egal([true, true, false], [$avant(['tickets_id' => $t]), $peut(['tickets_id' => $t]), $carte($t, 'rapport')], 'rapport d\'intervention décoché : signature libre, aucune fenêtre');
    Essais::egal($n, $refus($t), '… aucun refus noté');
    Essais::egal([false, true, true], [$avant(['tickets_id' => $t, 'atelier' => true]), $carte($t, 'rapport', ['atelier' => true]), $carte($t, 'atelier')], '… « Le client repart avec » et le rapport d\'atelier attendent toujours');
    $e = PluginControledepartPasserelle::etat($t);
    Essais::egal([false, ['atelier' => true, 'intervention' => false]], [$e['autorise'], $e['rapports']], '… l\'état dit que le PC n\'est pas validé, et ce qui est contrôlé');
    Essais::egal(['vide' => true, 'ferme' => false], PluginControledepartCarte::etat($t, 'rapport', []), '… une fenêtre déjà ouverte s\'efface');

    // Ses bons restent contrôlés, et eux seuls.
    $ba = $bon($serie($a['code']));
    Essais::egal([false, true], [$avant(['tickets_id' => $t, 'bons' => [$ba]]), $carte($t, 'rapport', ['bons' => [$ba]])], 'rapport et bon du PC pas validé : refusé');
    $b = $sav($num('B'), $t);
    $login('responsable.a');
    Moteur::valider((int) $b['id'], 0, []);
    $login('technicien.a');
    $bb = $bon($serie($b['code']));
    Essais::vrai($avant(['tickets_id' => $t, 'bons' => [$bb], 'autres' => [$ba]]), 'rapport et bon du PC validé : se signe, l\'autre PC a son bon');

    // Le départ s'enregistre quand même.
    $r = null;
    $m = $mails('non_controle', static function () use (&$r, $t): void {
        $r = PluginControledepartPasserelle::enregistrerSortie(['tickets_id' => $t], ['source' => 'essai', 'mode' => 'signature']);
    });
    Essais::egal([[(int) $a['id']], 'parti', 'parti'], [$r['non_autorises'], $etat($a), $etat($b)], 'signé : les deux PC sont partis, un sans validation');
    Essais::vrai($m >= 1, '… les responsables sont prévenus', $m);

    // Droit de l'atelier seul : le même rapport, ouvert par le scanner ou le bouton flottant, reste contrôlé.
    $t = $ticket($client);
    $a = $sav($num('C'), $t);
    if (Plugin::isPluginActive('rp') && is_callable(['PluginRpAccess', 'canUse'])) {
        $had    = $_SESSION['glpiactiveprofile'];
        $compte = static function (int $intervention, int $atelier): void {
            foreach (['rapport_tech' => $intervention, 'preparation' => $atelier] as $name => $on) {
                $_SESSION['glpiactiveprofile'][PluginRpAccess::getFeatures()[$name]['right']] = $on ? ALLSTANDARDRIGHT : 0;
            }
        };
        $compte(1, 1);
        Essais::egal([true, false], [$avant(['tickets_id' => $t]), $carte($t, 'rapport')], 'droit du rapport d\'intervention : libre');
        $compte(0, 1);
        Essais::egal([false, true, true], [$avant(['tickets_id' => $t]), $carte($t, 'rapport'), PluginControledepartPasserelle::etat($t)['rapports']['intervention']], 'droit de l\'atelier seul : contrôlé');
        // Une demande de signature se juge avec le compte qui l'a faite, pas avec celui de la tablette ou du secrétariat.
        Essais::egal([true, false], [$peut(['tickets_id' => $t, 'par_atelier' => false]), $peut(['tickets_id' => $t, 'par_atelier' => true])], 'demande de la hotline, lue par l\'atelier : libre ; de l\'atelier : attend');
        $compte(0, 0);
        Essais::vrai($peut(['tickets_id' => $t]), 'ni l\'un ni l\'autre (tablette, secrétariat) : libre');
        foreach (['rp' => 'PluginRpDepart', 'gestion' => 'PluginGestionDepart'] as $plugin => $class) {
            if (!Plugin::isPluginActive($plugin) || !is_callable([$class, 'marquer'])) {
                continue;
            }
            $lue = static function (array $demande) use ($class, $compte, $t): array {
                $compte(0, 0);
                $request = ['kind' => $class === 'PluginRpDepart' ? 'rp' : 'combined', 'tickets_id' => $t, 'payload' => json_encode($demande)];
                return [$class::demandeBloquee($request), $class !== 'PluginGestionDepart' ? null : $class::refusTablette($t, json_encode($demande + ['report_type' => 'rapport']), false) !== ''];
            };
            $non  = $class === 'PluginRpDepart' ? null : false;
            $oui  = $class === 'PluginRpDepart' ? null : true;
            $compte(1, 0);
            Essais::egal([false, $non], $lue($class::marquer(['Form' => 'FormRapport', 'cd_par_atelier' => 1])), "$plugin, demande de la hotline : la tablette et le client peuvent signer");
            $compte(0, 1);
            Essais::egal([true, $oui], $lue($class::marquer(['Form' => 'FormRapport'])), "$plugin, demande de l'atelier : elle attend");
            if ($class === 'PluginGestionDepart') {
                $DB->insert('glpi_plugin_gestion_surveys', ['tickets_id' => $t, 'entities_id' => $client, 'url_bl' => 'PDF/bl/', 'bl' => "BLF$suite", 'bl_number' => "BLF$suite", 'signed' => 0, 'doc_id' => 0, 'save' => 'Local', 'date_creation' => date('Y-m-d H:i:s')]);
                $bl = (int) $DB->insertId();
                $compte(1, 0);
                Essais::egal([true, false], [$class::refusTablette($t, null, false) !== '', $class::refusTablette($t, json_encode(['report_type' => 'rapport', 'bl_ids' => []]), false) !== ''], 'tablette, bons pas nommés : contrôlés quand même ; rapport seul : libre');
                $DB->delete('glpi_plugin_gestion_surveys', ['id' => $bl]);
            }
            Reglages::set(['rapport_intervention' => 1]);
            Essais::egal([true, $oui], $lue(['Form' => 'FormRapport']), "$plugin, les deux rapports contrôlés : toute demande attend");
            Reglages::set(['rapport_intervention' => 0]);
        }
        $_SESSION['glpiactiveprofile'] = $had;
    }
    if (Plugin::isPluginActive('rp') && Plugin::isPluginActive('gestion') && is_callable(['PluginRpTicketActions', 'build'])) {
        // Rapport libre, bon qui attend : l'étape proposée est le rapport.
        (new TicketTask())->add(['tickets_id' => $t, 'content' => 'Réparation', 'users_id_tech' => (int) Session::getLoginUserID()]);
        $next = static function () use ($t): array {
            $all = PluginRpTicketActions::build($t);
            return [$all['next'], array_values(array_column(array_filter($all['actions'], static fn(array $one): bool => !empty($one['primary'])), 'key'))];
        };
        Essais::egal(['rapport', ['rapport']], $next(), 'étape suivante, sans bon : le rapport');
        $DB->insert('glpi_plugin_gestion_surveys', ['tickets_id' => $t, 'entities_id' => $client, 'url_bl' => 'PDF/bl/', 'bl' => "BLE$suite", 'bl_number' => "BLE$suite", 'signed' => 0, 'doc_id' => 0, 'save' => 'Local', 'date_creation' => date('Y-m-d H:i:s')]);
        $bl = (int) $DB->insertId();
        Essais::egal(['rapport', ['rapport']], $next(), '… avec un bon qui attend : encore le rapport');
        Reglages::set(['rapport_intervention' => 1]);
        Essais::egal([null, []], $next(), '… les deux rapports contrôlés : rien à signer avant la validation');
        Reglages::set(['rapport_intervention' => 0]);
        $DB->delete('glpi_plugin_gestion_surveys', ['id' => $bl]);
    }

    // Rapport d'intervention seul.
    Reglages::set(['rapport_atelier' => 0, 'rapport_intervention' => 1]);
    Essais::egal([false, false, true, false], [$avant(['tickets_id' => $t]), $avant(['tickets_id' => $t, 'atelier' => true]), $carte($t, 'rapport'), $carte($t, 'atelier')], 'rapport d\'atelier décoché : sa fenêtre n\'a plus la liste, l\'intervention attend');
    $u = $ticket($client);
    PluginControledepartPasserelle::enregistrerDepuisRapport($u, [['serial' => $num('D'), 'marque' => '', 'modele' => '', 'avant' => '']], []);
    Essais::egal([0, []], [countElementsInTable(Fiche::getTable(), ['tickets_id' => $u]), PluginControledepartPasserelle::pourRapport($t)], '… il s\'envoie sans contrôle, et n\'imprime rien');
    Reglages::set(['rapport_atelier' => 1]);
    Essais::vrai(PluginControledepartPasserelle::pourRapport($t) !== [], '… case remise : le résultat s\'imprime');

    // Enregistrement : au moins un des deux ; absents de la page, ils ne changent pas.
    $admin();
    $page = ['types_concernes' => ['portable', 'fixe', 'tout_en_un']];
    Essais::vrai(str_contains(implode(' ', Reglages::saveSection('materiel', $page + ['rapport_atelier' => '0', 'rapport_intervention' => '0'])), 'au moins un'), 'aucun rapport : refusé');
    Essais::egal([1, 1], [(int) Reglages::get('rapport_atelier'), (int) Reglages::get('rapport_intervention')], '… rien n\'a changé');
    Essais::egal([], Reglages::saveSection('materiel', $page + ['rapport_atelier' => '1', 'rapport_intervention' => '0']), 'atelier seul : enregistré');
    Essais::egal([], Reglages::saveSection('materiel', $page), 'page sans ces cases (RP absent) : enregistrée');
    Essais::egal([1, 0], [(int) Reglages::get('rapport_atelier'), (int) Reglages::get('rapport_intervention')], '… elles restent comme elles étaient');
    Reglages::set(['rapport_intervention' => 1, 'types_concernes' => json_encode(Reglages::TYPES)]);

    // Page refusée : un menu que la personne vient de vider reste vide, sinon la sauvegarde suivante le remet.
    $types = static function (array $post) use ($page): int {
        $keep  = $_POST;
        $_POST = $post + ['section' => 'materiel', 'rapport_atelier' => '0', 'rapport_intervention' => '0'];
        ob_start();
        Reglages::afficher(['Essai'], '', 'materiel');
        $html  = (string) ob_get_clean();
        $_POST = $keep;
        return preg_match('/<select[^>]*types_concernes\[\][^>]*>.*?<\/select>/s', $html, $found) === 1 ? preg_match_all('/<option[^>]*\sselected/', $found[0]) : -1;
    };
    Essais::egal([0, 1], [$types(['types_concernes' => '']), $types(['types_concernes' => ['fixe']])], 'refus : la saisie reste à l\'écran, menu vidé compris');
    Essais::egal(1, $types(['types_concernes' => ['fixe', ['x'], 'inconnu'], 'utilisateurs' => [['2'], '', '-5'], 'groupes' => [['2']]]), '… un envoi abîmé n\'arrête pas la page');
    $avant5 = (string) Reglages::get('utilisateurs');
    Reglages::saveSection('responsables', ['groupes' => Reglages::getList('groupes'), 'utilisateurs' => ['-5', ['2'], '0']]);
    Essais::egal('[]', (string) Reglages::get('utilisateurs'), 'identifiants impossibles : jamais enregistrés');
    Reglages::set(['utilisateurs' => $avant5]);

    // Onglet du ticket : partout, puis sur les seuls tickets d'atelier quand ils sont choisis.
    $onglet = static function (int $t): bool {
        $item = new Ticket();
        $item->getFromDB($t);
        return (new Lien())->getTabNameForItem($item) !== '';
    };
    $atelier = (int) (new Group())->add(['name' => "Atelier $suite", 'entities_id' => 0, 'is_recursive' => 1, 'is_assign' => 1, 'is_watcher' => 1, 'is_requester' => 1]);
    $vide    = $ticket($client);
    Essais::vrai($onglet($vide), 'tickets d\'atelier pas choisis : l\'onglet est sur tous');
    Reglages::set(['tickets_groupes' => json_encode([$atelier])]);
    $sien = $ticket($client, ['_groups_id_assign' => $atelier]);
    $vu   = $ticket($client, ['_groups_id_observer' => $atelier]);
    $dem  = $ticket($client, ['_groups_id_requester' => $atelier]);
    Essais::egal([1, 1, 1], array_map(static fn(int $t): int => countElementsInTable('glpi_groups_tickets', ['tickets_id' => $t, 'groups_id' => $atelier]), [$sien, $vu, $dem]), 'groupe attribué, observateur, demandeur');
    Essais::egal([true, false, false], [Lien::estAtelier($sien), Lien::estAtelier($vu), Lien::estAtelier($dem)], '… seul le groupe attribué fait un ticket d\'atelier');
    Essais::egal([true, false, false, false, true], [$onglet($sien), $onglet($vu), $onglet($dem), $onglet($vide), $onglet($t)], 'onglet : ticket d\'atelier, ou PC suivi');
    Essais::egal([4, 0, 0], [Lien::reponseAttendue($sien), Lien::reponseAttendue($vu), Lien::reponseAttendue($vide)], 'contrôle attendu sur le seul ticket d\'atelier');
    Essais::vrai(!str_contains(PluginControledepartCarte::fauxNumero('0000', $vide), 'onglet') && str_contains(PluginControledepartCarte::fauxNumero('0000', $sien), 'onglet'), 'le message n\'envoie pas vers un onglet absent');
    Lien::declarerSansMateriel($vide);
    Essais::vrai($onglet($vide), '« Aucun matériel concerné » : l\'onglet est là, c\'est où la réponse s\'annule');
    Lien::annulerSansMateriel($vide);
    Essais::vrai(!$onglet($vide), '… annulée : plus d\'onglet');
    Reglages::set(['tickets_groupes' => '[]']);
};

lancer($parties, array_slice($argv ?? [], 1));
