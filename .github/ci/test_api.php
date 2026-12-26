<?php

/**
 * Essais du contrat d'échange (docs/developpeur/api.md), une partie par règle, par de vrais appels HTTP.
 *
 * Base d'essai seulement : elle est remplie de données fictives.
 * Usage : php test_api.php <dossier GLPI> <adresse de ce GLPI> [partie…]. Sort avec 1 s'il y a un échec.
 */

use PluginControledepartConfig as Reglages;
use PluginControledepartLiaison as Liaison;
use PluginControledepartMoteur as Moteur;
use PluginControledepartPassage as Fiche;

if (!preg_match('#^https?://#', $argv[2] ?? '')) {
    fwrite(STDERR, "Usage : php test_api.php <dossier GLPI> <adresse de ce GLPI> [partie…]\n");
    exit(2);
}
require __DIR__ . '/commun.php';

// Les appels passent par le serveur, qui lit ses réglages en base : les mails se mettent en file, aucun ne part d'ici.
Config::setConfigurationValues('core', ['use_notifications' => 1, 'notifications_mailing' => 1]);
$base     = rtrim($argv[2], '/') . '/plugins/controledepart/api/';
$socle    = Liaison::creer("Socle atelier $suite", 'socle');
$kiosque  = Liaison::creer("Kiosque $suite", 'kiosque');
$passages = Fiche::getTable();

/** @return array{0:int,1:mixed,2:array<string,string>,3:string} [code HTTP, réponse JSON, en-têtes, texte reçu] */
$appel = static function (string $method, string $path, $body = null, ?string $key = null, array $headers = []) use ($base, $prefix, $DB): array {
    // La limite d'appels par minute a sa propre partie : ailleurs, une machine rapide ne doit pas l'atteindre.
    if (Essais::$partie !== 'limites') {
        $DB->delete($prefix . 'appels', ['id' => ['>', 0]]);
    }
    $ch   = curl_init($base . $path);
    $seen = [];
    if ($key !== null) {
        $headers[] = 'Authorization: Bearer ' . $key;
    }
    curl_setopt_array($ch, [
        CURLOPT_CUSTOMREQUEST => $method, CURLOPT_RETURNTRANSFER => true, CURLOPT_TIMEOUT => 120, CURLOPT_HTTPHEADER => array_merge($headers, ['Content-Type: application/json', 'Expect:']),
        CURLOPT_HEADERFUNCTION => static function ($ch, string $line) use (&$seen): int {
            if (str_contains($line, ':')) {
                [$name, $value] = explode(':', $line, 2);
                $seen[strtolower(trim($name))] = trim($value);
            }
            return strlen($line);
        },
    ]);
    if ($body !== null) {
        curl_setopt($ch, CURLOPT_POSTFIELDS, is_string($body) ? $body : json_encode($body, JSON_UNESCAPED_UNICODE));
    }
    $text = (string) curl_exec($ch);
    return [(int) curl_getinfo($ch, CURLINFO_RESPONSE_CODE), json_decode($text, true), $seen, $text];
};
$uuid  = static fn(): string => vsprintf('%s%s-%s-%s-%s-%s%s%s', str_split(bin2hex(random_bytes(16)), 4));
$date  = static fn(int $decalage = 0): string => date('c', time() + $decalage);
$point = static fn(string $code, string $reponse = 'ok', bool $obligatoire = true, array $plus = []): array
    => $plus + ['code' => $code, 'libelle' => ucfirst($code), 'obligatoire' => $obligatoire, 'reponse' => $reponse, 'valeur' => 'Oui', 'commentaire' => '', 'auto' => true];

/** Message « controles » complet ; $plus remplace des champs (« client.nom » => …). */
$message = static function (string $code, array $plus = []) use ($uuid, $date, $point): array {
    static $n = 0;
    $m = [
        'api' => 1, 'evenement_id' => $uuid(), 'emis_le' => $date(), 'source' => 'socle', 'source_version' => '1.2.3',
        'equipement'  => ['numero_serie' => $code, 'numero_interne' => false, 'marque' => 'HP', 'modele' => 'Modele exemple', 'type' => 'portable'],
        'client'      => ['glpi_entite_id' => null, 'code' => null, 'nom' => null],
        'commande'    => ['reference' => null, 'quantite_prevue' => null, 'lot_termine' => false],
        'type_sortie' => 'normal',
        'technicien'  => ['identifiant' => 'tech.a', 'nom' => 'Technicien A', 'authentifie' => true],
        'controle'    => ['id' => 'C' . getmypid() . '-' . ++$n, 'nature' => 'nouveau', 'termine_le' => $date(), 'resultat' => 'conforme', 'pc_ouvert' => false, 'points' => [$point('windows_active')]],
        'deploiement' => ['id' => '1234', 'termine_le' => $date(-900)],
    ];
    foreach ($plus as $path => $value) {
        $at = &$m;
        foreach (explode('.', $path) as $part) {
            $at = &$at[$part];
        }
        $at = $value;
        unset($at);
    }
    return $m;
};
$envoi   = static fn(array $m): array => $appel('POST', 'controles.php', $m, $socle);
$controle = static function (string $code, array $plus = []) use ($message, $envoi): array {
    $r = $envoi($message($code, $plus));
    Essais::vrai(in_array($r[0], [200, 201], true) && ($r[1]['ok'] ?? null) === true, 'contrôle accepté', $r[3]);
    return $r[1] + ['http' => $r[0]];
};
$debut   = static fn(string $code, int $decalage = 0): array => $appel('POST', 'evenements.php', ['api' => 1, 'evenement_id' => $uuid(), 'type' => 'deploiement_demarre', 'numero_serie' => $code, 'date' => $date($decalage)], $socle);
$etatApi = static function (string $code, string $bl = '') use ($appel, $kiosque): array {
    $r = $appel('GET', 'etat.php?' . http_build_query(array_filter(['code' => $code, 'bl' => $bl])), null, $kiosque);
    Essais::vrai($r[0] === 200 && trim((string) ($r[1]['message'] ?? '')) !== '', "état de « $code » : une phrase à lire", $r[3]);
    return $r[1] ?? [];
};
$sortie  = static fn(array $codes, array $plus = []): array => $appel('POST', 'sorties.php', $plus + [
    'api' => 1, 'evenement_id' => $uuid(), 'mode' => 'transporteur', 'codes' => $codes, 'sans_pc' => false, 'colis' => 'COLIS-EXEMPLE-1', 'transporteur' => 'Transporteur exemple',
    'operateur' => 'Technicien A', 'poste' => 'POSTE-STOCK', 'date' => $date(), 'forcage' => null], $kiosque);
$fiche   = static fn(?int $id): array => Moteur::fiche((int) $id);
$valider = static function (int $id) use ($login, $admin, $DB, $passages): void {
    $login('responsable.a');
    $f    = Moteur::fiche($id);
    $seen = (int) $f['tirages_id'] === 0 ? [$id] : array_column(iterator_to_array($DB->request(['SELECT' => 'id', 'FROM' => $passages, 'WHERE' => ['tirages_id' => $f['tirages_id'], 'statut' => 'a_verifier', 'a_regarder' => 1]]), false), 'id');
    Moteur::valider((int) $f['tirages_id'] === 0 ? $id : 0, (int) $f['tirages_id'], array_map('intval', $seen));
    $admin();
};
$actions = static fn(int $id): array => array_column(iterator_to_array($DB->request(['SELECT' => 'action', 'FROM' => $prefix . 'evenements', 'WHERE' => ['fiches_id' => $id], 'ORDER' => 'id']), false), 'action');
$erreur  = static function (array $r, int $http, string $error, string $what, ?string $champ = null): void {
    Essais::egal([$http, false, $error], [$r[0], $r[1]['ok'] ?? null, $r[1]['error'] ?? null], $what);
    Essais::vrai(trim((string) ($r[1]['message'] ?? '')) !== '', "$what : une phrase lisible", $r[3]);
    if ($champ !== null) {
        Essais::egal($champ, $r[1]['champ'] ?? null, "$what : champ nommé");
    }
};

/** Nombres rendus par « sorties ». */
$compte  = static fn(array $r): array => [$r[0], $r[1]['ok'] ?? null, $r[1]['enregistres'] ?? null, $r[1]['deja_partis'] ?? null, $r[1]['alertes'] ?? null];
/** Bon du plugin Gestion, avec son PDF. $serie : numéro écrit dessus ; null : aucun texte. @return string son numéro */
$bonGestion = static function (int $entities_id, ?string $serie, int $tickets_id = 0) use ($DB): string {
    require_once Plugin::getPhpDir('gestion') . '/vendor/autoload.php';
    $n   = 'BL' . random_int(1000000, 9999999);
    $dir = GLPI_DOC_DIR . '/PDF/essais';
    @mkdir($dir, 0777, true);
    $pdf = new FPDF();
    $pdf->AddPage();
    if ($serie !== null) {
        $pdf->SetFont('Helvetica', '', 11);
        $pdf->Cell(0, 8, "Bon de livraison $n", 0, 1);
        $pdf->Cell(0, 8, mb_convert_encoding('N° de série : ', 'ISO-8859-1', 'UTF-8') . $serie, 0, 1);
    }
    $pdf->Output('F', "$dir/$n.pdf");
    $DB->insert('glpi_documents', ['name' => $n, 'filename' => "$n.pdf", 'filepath' => "PDF/essais/$n.pdf", 'sha1sum' => sha1_file("$dir/$n.pdf"), 'mime' => 'application/pdf', 'entities_id' => $entities_id, 'date_creation' => date('Y-m-d H:i:s')]);
    $doc = $DB->insertId();
    $DB->insert('glpi_plugin_gestion_surveys', ['tickets_id' => $tickets_id, 'entities_id' => $entities_id, 'url_bl' => 'PDF/essais/', 'bl' => $n, 'bl_number' => $n, 'signed' => 0, 'doc_id' => $doc, 'save' => 'Local', 'date_creation' => date('Y-m-d H:i:s')]);
    return $n;
};

$parties = [];

// ---- Clés, méthodes, forme des réponses -----------------------------------------------------------------------------

$parties['acces'] = static function () use ($appel, $erreur, $socle, $kiosque, $suite, $message, $num, $DB, $prefix): void {
    $erreur($appel('GET', 'ping.php'), 401, 'cle_absente', 'sans clé');
    $erreur($appel('GET', 'ping.php', null, 'cd_fausse'), 401, 'cle_invalide', 'clé inconnue');
    $erreur($appel('GET', 'ping.php?cle=' . $socle . '&key=' . $socle), 401, 'cle_absente', 'une clé dans l\'adresse ne compte pas');
    $r = $appel('GET', 'ping.php', null, $socle);
    Essais::egal([200, true, 1], [$r[0], $r[1]['ok'], $r[1]['api']], 'clé bonne');
    Essais::egal(['application/json; charset=UTF-8', 'no-store', false], [$r[2]['content-type'] ?? '', $r[2]['cache-control'] ?? '', isset($r[2]['set-cookie'])], 'JSON, sans cache ni cookie');
    Essais::egal(200, $appel('GET', 'ping.php', null, null, ['X-Controledepart-Key: ' . $socle])[0], 'en-tête de secours');
    Essais::egal(200, $appel('GET', 'ping.php', null, 'cd_fausse', ['X-Controledepart-Key: ' . $socle])[0], 'en-tête de secours, quand l\'autre est abîmé');
    $r = $appel('POST', 'ping.php', [], $socle);
    $erreur($r, 405, 'methode_invalide', 'POST sur ping');
    Essais::egal('GET', $r[2]['allow'] ?? '', 'la bonne méthode est donnée');
    $erreur($appel('GET', 'controles.php', null, $socle), 405, 'methode_invalide', 'GET sur controles');
    foreach ([['POST', 'controles.php', $kiosque], ['POST', 'evenements.php', $kiosque], ['POST', 'sorties.php', $socle], ['GET', 'liste.php?statut=a_verifier', $socle]] as [$method, $path, $key]) {
        $erreur($appel($method, $path, $method === 'POST' ? ['api' => 1] : null, $key), 403, 'droit_manquant', "$path avec la clé de l'autre outil");
    }
    $old = PluginControledepartLiaison::creer("Ancienne $suite", 'socle');
    $id  = (int) $DB->request(['SELECT' => 'id', 'FROM' => $prefix . 'liaisons', 'WHERE' => ['name' => "Ancienne $suite"]])->current()['id'];
    PluginControledepartLiaison::revoquer($id);
    $erreur($appel('POST', 'controles.php', $message($num('Z')), $old), 403, 'liaison_desactivee', 'clé révoquée');
    $row = $DB->request(['FROM' => $prefix . 'liaisons', 'WHERE' => ['name' => "Socle atelier $suite"]])->current();
    Essais::vrai($row['date_dernier'] !== null && !str_contains(json_encode($row), $socle), 'dernière utilisation notée, clé gardée hachée');
};

$parties['ping'] = static function () use ($appel, $socle, $kiosque, $suite, $niveaux, $client, $sous, $autre): void {
    $niveaux(4, 3, [$client => ['neuf' => 2, 'sav' => 0], $autre => ['neuf' => 4, 'sav' => 3]]);
    $r = $appel('GET', 'ping.php', null, $socle)[1];
    Essais::egal(['ok', 'api', 'plugin', 'liaison', 'droits', 'niveaux', 'exceptions'], array_keys($r), 'champs du contrat');
    Essais::egal([['type' => 'socle', 'nom' => "Socle atelier $suite"], ['controles', 'evenements', 'etat'], ['neuf' => 4, 'sav' => 3], PLUGIN_CONTROLEDEPART_VERSION], [$r['liaison'], $r['droits'], $r['niveaux'], $r['plugin']], 'liaison, droits, niveaux');
    $list = array_column($r['exceptions'], null, 'glpi_entite_id');
    Essais::egal([['glpi_entite_id' => $client, 'neuf' => 2, 'sav' => 3], ['glpi_entite_id' => $sous, 'neuf' => 2, 'sav' => 3], false],
        [$list[$client] ?? null, $list[$sous] ?? null, isset($list[$autre])], 'exceptions : sous-entités comprises, sans celles qui ne changent rien');
    Essais::egal(['etat', 'sorties', 'liste'], $appel('GET', 'ping.php', null, $kiosque)[1]['droits'], 'droits du kiosque');
    $niveaux(4, 4);
    Essais::egal([], $appel('GET', 'ping.php', null, $socle)[1]['exceptions'], 'aucune exception : liste vide');
};

$parties['corps'] = static function () use ($appel, $erreur, $socle, $kiosque, $message, $envoi, $num, $niveaux, $DB, $prefix): void {
    $niveaux(4, 4);
    foreach (['' => 'vide', 'bonjour' => 'du texte', '[1,2]' => 'une liste', '"x"' => 'une chaîne', "{\"api\":1,\"x\":\"\xE9\"}" => 'pas de l\'UTF-8'] as $body => $what) {
        $erreur($appel('POST', 'controles.php', (string) $body, $socle), 400, 'corps_invalide', "corps : $what");
    }
    foreach ([2, '1', null, 1.5] as $api) {
        $erreur($envoi($message($num('A'), ['api' => $api])), 400, 'api_inconnue', 'api = ' . json_encode($api));
    }
    $big = $message($num('A'));
    $big['remplissage'] = str_repeat('x', 256 * 1024);
    $erreur($envoi($big), 413, 'corps_trop_grand', 'plus de 256 Ko');
    $r = $envoi($message($num('B'), ['inconnu' => ['a' => 1], 'equipement.couleur' => 'noir']));
    Essais::egal(201, $r[0], 'champ inconnu ignoré');
    $code = $num('C');
    $m    = $message($code);
    unset($m['client'], $m['commande'], $m['deploiement'], $m['equipement']['type'], $m['equipement']['marque'], $m['equipement']['modele'], $m['source_version'], $m['technicien']['identifiant']);
    $r = $envoi($m);
    Essais::egal([201, 'a_verifier'], [$r[0], $r[1]['statut'] ?? $r[3]], 'champs facultatifs absents');

    // Panne : la réponse reste du JSON, sans détail, et l'envoi peut resservir.
    $m = $message($num('D'));
    $DB->doQuery("RENAME TABLE `{$prefix}envois` TO `{$prefix}envois_essai`");
    try {
        $r = $envoi($m);
    } finally {
        $DB->doQuery("RENAME TABLE `{$prefix}envois_essai` TO `{$prefix}envois`");
    }
    $erreur($r, 500, 'erreur_interne', 'panne');
    Essais::vrai(!str_contains($r[3], 'glpi_') && !str_contains($r[3], 'SQL'), 'panne : aucun détail', $r[3]);
    Essais::egal(201, $envoi($m)[0], 'panne passée : le même envoi est accepté');
    $kept = countElementsInTable($prefix . 'envois', ['evenement_id' => $m['evenement_id']]);
    Essais::egal(1, $kept, 'gardé une fois');
};

$parties['une_fois'] = static function () use ($appel, $erreur, $socle, $kiosque, $message, $envoi, $num, $niveaux, $uuid, $date, $DB, $prefix, $passages): void {
    $niveaux(4, 4);
    $code  = $num('A');
    $m     = $message($code);
    $first = $envoi($m);
    Essais::egal(201, $first[0], 'premier envoi');
    $again = $envoi($m);
    Essais::egal([200, $first[1]], [$again[0], $again[1]], 'même envoi : même réponse');
    // Mêmes valeurs, autre écriture.
    $r = $appel('POST', 'controles.php', json_encode(array_reverse($m, true), JSON_PRETTY_PRINT), $socle);
    Essais::egal([200, $first[1]], [$r[0], $r[1]], 'ordre des champs et espaces : pas un autre envoi');
    $r = $envoi(['evenement_id' => strtoupper($m['evenement_id'])] + $m);
    Essais::egal(200, $r[0], 'identifiant en majuscules : le même');
    Essais::egal(1, countElementsInTable($prefix . 'controles', ['fiches_id' => $first[1]['fiche_id']]), 'un seul contrôle gardé');
    $other = $m;
    $other['equipement']['modele'] = 'Autre modele';
    $erreur($envoi($other), 409, 'evenement_deja_utilise', 'même identifiant, autre contenu');
    $erreur($appel('POST', 'evenements.php', ['api' => 1, 'evenement_id' => $m['evenement_id'], 'type' => 'deploiement_demarre', 'numero_serie' => $code, 'date' => $date()], $socle), 409, 'evenement_deja_utilise', 'même identifiant, autre appel');
    // Refusé : l'identifiant peut resservir.
    $m2   = $message($num('B'), ['technicien.nom' => '']);
    $erreur($envoi($m2), 422, 'champ_invalide', 'technicien sans nom', 'technicien.nom');
    $m2['technicien']['nom'] = 'Technicien A';
    Essais::egal(201, $envoi($m2)[0], 'refusé puis corrigé : le même identifiant ressert');
    foreach (['abc', '', null, 12, '7b0f6c2e6f0e4c399a530d2f6f1c8a11', $uuid() . "\n"] as $id) {
        $erreur($envoi($message($num('C'), ['evenement_id' => $id])), 422, 'champ_invalide', 'identifiant ' . json_encode($id), 'evenement_id');
    }
    // Le même contrôle, renvoyé sous un autre identifiant : rien n'est refait.
    $twice = $m;
    $twice['evenement_id'] = $uuid();
    $r = $envoi($twice);
    Essais::egal([1, $first[1]['fiche_id']], [countElementsInTable($prefix . 'controles', ['fiches_id' => $first[1]['fiche_id']]), $r[1]['fiche_id']], 'même contrôle, autre envoi : pas de doublon');
};

// ---- Champs --------------------------------------------------------------------------------------------------------

$parties['numeros'] = static function () use ($erreur, $message, $envoi, $controle, $fiche, $num, $niveaux, $debut): void {
    $niveaux(4, 4);
    foreach (['', '   ', 'abc', '0000000', 'To be filled by O.E.M.', 'default string', 'System Serial Number', 'Chassis Serial Number', 'Not Specified', 'Not Applicable', 'N/A', 'none', 'UNKNOWN', 'Invalid', 'oem', '123456789', '0123456789', '1234567890', null] as $code) {
        $erreur($envoi($message((string) $code, ['equipement.numero_serie' => $code])), 422, 'numero_invalide', 'faux numéro ' . json_encode($code), 'equipement.numero_serie');
    }
    $code = $num('A');
    $r    = $controle(' ' . strtolower($code) . "\r\n");
    Essais::egal([$code, ' ' . strtolower($code) . "\r\n"], [$fiche($r['fiche_id'])['code'], $fiche($r['fiche_id'])['numero_brut']], 'code brut nettoyé, et gardé');
    $erreur($envoi($message(str_repeat('A1', 65))), 422, 'champ_invalide', 'numéro de plus de 128 caractères', 'equipement.numero_serie');
    $code = 'S-7K2F-' . random_int(100000, 999999);
    $r    = $controle($code, ['equipement.numero_interne' => true]);
    Essais::egal([$code, 1], [$fiche($r['fiche_id'])['code'], (int) $fiche($r['fiche_id'])['numero_interne']], 'numéro interne accepté tel quel');
    foreach (['S-7', 'S_7K2F_1', str_repeat('A1', 21)] as $code) {
        $erreur($envoi($message($code, ['equipement.numero_interne' => true])), 422, 'numero_invalide', "numéro interne « $code »", 'equipement.numero_serie');
    }
    $erreur($debut('default string'), 422, 'numero_invalide', 'faux numéro, evenements', 'numero_serie');
};

$parties['champs'] = static function () use ($erreur, $message, $envoi, $controle, $fiche, $num, $niveaux, $point, $date, $DB, $prefix): void {
    $niveaux(4, 4);
    $long = static fn(int $n): string => str_repeat('é', $n);
    foreach (['equipement.marque' => 64, 'equipement.modele' => 128, 'client.code' => 64, 'client.nom' => 255, 'commande.reference' => 64, 'controle.id' => 64, 'deploiement.id' => 64,
              'technicien.identifiant' => 128, 'technicien.nom' => 255] as $champ => $max) {
        $erreur($envoi($message($num('L'), [$champ => $long($max + 1)])), 422, 'champ_invalide', "$champ : " . ($max + 1) . ' caractères', $champ);
    }
    $r = $controle($num('M'), ['equipement.marque' => $long(64), 'equipement.modele' => $long(128), 'client.code' => $long(64), 'client.nom' => $long(255), 'commande.reference' => mb_strtoupper($long(64)), 'controle.id' => $long(64), 'technicien.nom' => $long(255)]);
    $f = $fiche($r['fiche_id']);
    Essais::egal([64, 128, 64, 255, 64, 64, 255], array_map(static fn(string $k): int => mb_strlen((string) $f[$k]), ['marque', 'modele', 'client_code', 'client_nom', 'commande', 'socle_controle', 'tech_nom']), 'à la limite : rien n\'est coupé');
    foreach (['code' => 65, 'libelle' => 256, 'valeur' => 256, 'commentaire' => 1001] as $champ => $n) {
        $erreur($envoi($message($num('P'), ['controle.points' => [$point('a'), $point('b', 'ok', true, [$champ => str_repeat('a', $n)])]])), 422, 'champ_invalide', "point, $champ : $n caractères", "controle.points[1].$champ");
    }
    $erreur($envoi($message($num('P'), ['controle.points' => [$point('é a')]])), 422, 'champ_invalide', 'code de point avec un accent', 'controle.points[0].code');
    $erreur($envoi($message($num('P'), ['controle.points' => [$point('a', 'peut-être')]])), 422, 'champ_invalide', 'réponse inconnue', 'controle.points[0].reponse');
    $erreur($envoi($message($num('P'), ['controle.points' => array_map(static fn(int $i): array => $point("p$i"), range(1, 101))])), 422, 'champ_invalide', '101 points', 'controle.points');
    $r = $controle($num('Q'), ['controle.points' => array_map(static fn(int $i): array => $point("p$i"), range(1, 100))]);
    $c = $DB->request(['FROM' => $prefix . 'controles', 'WHERE' => ['fiches_id' => $r['fiche_id']]])->current();
    Essais::egal(100, countElementsInTable($prefix . 'reponses', ['controles_id' => $c['id']]), '100 points gardés');
    foreach (['equipement.type' => 'tablette', 'type_sortie' => 'cadeau', 'controle.nature' => 'autre', 'controle.resultat' => 'bof', 'technicien.authentifie' => 'oui', 'client.glpi_entite_id' => '12',
              'commande.quantite_prevue' => 0, 'commande.lot_termine' => 1, 'equipement.numero_interne' => 'non', 'client' => 'Client', 'controle' => [1], 'controle.points' => 'x', 'technicien.nom' => ['x'], 'controle.id' => null] as $champ => $value) {
        $r = $envoi($message($num('T'), [$champ => $value]));
        $erreur($r, 422, 'champ_invalide', "$champ = " . json_encode($value));
        Essais::vrai(str_starts_with((string) ($r[1]['champ'] ?? ''), $champ), "$champ : champ nommé", $r[1]['champ'] ?? null);
    }
    foreach (['portable', 'fixe', 'tout_en_un', 'autre', null] as $type) {
        $r = $controle($num('U'), ['equipement.type' => $type]);
        Essais::egal($type ?? 'autre', $fiche($r['fiche_id'])['type_appareil'], 'type ' . json_encode($type));
    }
    foreach (['controle.termine_le', 'emis_le', 'deploiement.termine_le'] as $champ) {
        $erreur($envoi($message($num('D'), [$champ => $date(700)])), 422, 'date_future', "$champ trop en avance", $champ);
    }
    Essais::egal(201, $envoi($message($num('D'), ['controle.termine_le' => $date(500), 'emis_le' => $date(500)]))[0], 'moins de 10 minutes d\'avance : accepté');
    foreach (['2026-12-22 17:20:00', '2026-12-22T17:20:00', '22/12/2026', '2026-02-30T10:00:00+01:00', 'hier', ''] as $value) {
        $erreur($envoi($message($num('D'), ['controle.termine_le' => $value])), 422, 'champ_invalide', "date « $value »", 'controle.termine_le');
    }
    $code = $num('F');
    $at   = time() - 3600;
    $r    = $controle($code, ['controle.termine_le' => gmdate('Y-m-d\TH:i:s\Z', $at)]);
    Essais::egal(date('Y-m-d H:i:s', $at), $fiche($r['fiche_id'])['date_controle'], 'fuseau du message respecté');
};

// ---- Effets d'un contrôle ---------------------------------------------------------------------------------------------

$parties['niveaux'] = static function () use ($message, $envoi, $controle, $num, $niveaux, $client, $autre, $sous, $DB, $passages, $prefix, $etatApi): void {
    foreach ([2 => 'controle', 3 => 'a_verifier', 4 => 'a_verifier'] as $level => $statut) {
        $niveaux($level, 1);
        $r = $controle($num('N'), ['client.glpi_entite_id' => $client]);
        Essais::egal([201, true, $statut, 'neuf', $level, null], [$r['http'], $r['applique'], $r['statut'], $r['origine'], $r['niveau'], $r['lot_id']], "niveau $level");
        Essais::vrai(str_ends_with($r['url'], '/front/passage.form.php?id=' . $r['fiche_id']), 'adresse de la fiche', $r['url']);
    }
    $niveaux(1, 1);
    $code   = $num('U');
    $nombre = static fn(): array => array_map(static fn(string $table): int => countElementsInTable($prefix . $table), ['passages', 'controles', 'reponses', 'correspondances', 'evenements', 'lots', 'bons', 'sorties']);
    $avant  = $nombre();
    $m      = $message($code, ['client.glpi_entite_id' => $client, 'commande.reference' => 'BC' . $code, 'commande.quantite_prevue' => 1, 'technicien.identifiant' => "nouveau.$code"]);
    [$http, $r] = $envoi($m);
    $again  = $envoi($m);
    Essais::egal([201, 200, $r, $avant], [$http, $again[0], $again[1], $nombre()], 'niveau 1 : rien n\'est gardé, sauf l\'envoi et sa réponse');
    Essais::egal([1, null, null, null, null], [$r['niveau'], $r['statut'], $r['fiche_id'], $r['lot_id'], $r['url']], 'niveau 1 : rien à suivre');
    $niveaux(4, 4, [$client => ['neuf' => 1, 'sav' => 1]]);
    Essais::egal([1, 1, 4], [$controle($num('V'), ['client.glpi_entite_id' => $client])['niveau'], $controle($num('V'), ['client.glpi_entite_id' => $sous])['niveau'], $controle($num('V'), ['client.glpi_entite_id' => $autre])['niveau']], 'niveau du client et de ses sous-entités');
    // PC suivi, puis attribué à un client au niveau 1.
    $code = $num('W');
    $controle($code, ['client.glpi_entite_id' => $autre]);
    $r = $controle($code, ['client.glpi_entite_id' => $client]);
    Essais::egal([1, null, null], [$r['niveau'], $r['fiche_id'], $r['statut']], 'client changé pour un client au niveau 1');
    Essais::egal([true, 'niveau_libre'], [$etatApi($code)['autorise'], $etatApi($code)['motif']], '… son PC est libre');
};

$parties['resultat'] = static function () use ($controle, $num, $niveaux, $point, $fiche, $envoi, $message, $erreur, $valider, $etatApi): void {
    $niveaux(4, 4);
    Essais::egal('en_preparation', $controle($num('A'), ['controle.resultat' => 'non_conforme', 'controle.points' => [$point('a', 'defaut')]])['statut'], 'non conforme : en préparation');
    Essais::egal('en_preparation', $controle($num('A'), ['controle.points' => [$point('a'), $point('b', 'defaut')]])['statut'], 'annoncé conforme, un défaut obligatoire : les points gagnent');
    Essais::egal('a_verifier', $controle($num('A'), ['controle.resultat' => 'non_conforme'])['statut'], 'annoncé non conforme, points bons : les points gagnent');
    Essais::egal('a_verifier', $controle($num('A'), ['controle.points' => [$point('a'), $point('b', 'defaut', false)]])['statut'], 'défaut sur un point facultatif');
    Essais::egal('en_preparation', $controle($num('A'), ['controle.resultat' => 'non_conforme', 'controle.points' => []])['statut'], 'sans point : le résultat annoncé');
    $code = $num('B');
    $a    = $controle($code);
    $valider($a['fiche_id']);
    $b    = $controle($code, ['controle.points' => [$point('a', 'defaut')]]);
    Essais::egal([$a['fiche_id'], 'en_preparation', ''], [$b['fiche_id'], $b['statut'], $fiche($a['fiche_id'])['valide_par']], 'non conforme : la validation tombe');
    $r = $controle($num('C'), ['type_sortie' => 'envoi_constructeur']);
    Essais::egal(['controle', true, 'non_concerne'], [$r['statut'], $etatApi($fiche($r['fiche_id'])['code'])['autorise'], $etatApi($fiche($r['fiche_id'])['code'])['motif']], 'envoi constructeur : pas de validation');
};

$parties['nature'] = static function () use ($controle, $num, $niveaux, $fiche, $valider, $client, $autre, $date, $envoi, $message, $erreur, $actions, $DB, $prefix): void {
    $niveaux(4, 4);
    $code = $num('A');
    $bc   = 'BC' . $num('C');
    $a    = $controle($code, ['client.glpi_entite_id' => $client, 'controle.id' => 'dos1-' . $code]);
    $valider($a['fiche_id']);
    // « dossier » : client et commande changent, la validation reste, les points sont ignorés.
    $r = $controle($code, ['controle.nature' => 'dossier', 'controle.id' => 'dos1-' . $code, 'client.glpi_entite_id' => $autre, 'commande.reference' => $bc, 'commande.quantite_prevue' => 1, 'controle.points' => [], 'controle.resultat' => null]);
    $f = $fiche($a['fiche_id']);
    Essais::egal(['valide', $a['fiche_id'], $autre, $bc, true], [$r['statut'], $r['fiche_id'], (int) $f['entities_id'], $f['commande'], $r['lot_id'] !== null], 'dossier : la validation reste, le lot est recalculé');
    Essais::egal(1, countElementsInTable($prefix . 'controles', ['fiches_id' => $a['fiche_id']]), 'dossier : pas de nouveau contrôle');
    // « correction » : à revalider.
    $r = $controle($code, ['controle.nature' => 'correction', 'client.glpi_entite_id' => $autre, 'commande.reference' => $bc, 'commande.quantite_prevue' => 1]);
    Essais::egal([$a['fiche_id'], 'a_verifier'], [$r['fiche_id'], $r['statut']], 'correction : validation annulée, à revalider');
    // « nouveau » sur un PC validé : nouvelle demande.
    $valider($a['fiche_id']);
    Essais::egal('valide', $fiche($a['fiche_id'])['statut'], 'validé de nouveau');
    $r = $controle($code, ['client.glpi_entite_id' => $autre, 'commande.reference' => $bc, 'commande.quantite_prevue' => 1]);
    Essais::egal([$a['fiche_id'], 'a_verifier'], [$r['fiche_id'], $r['statut']], 'nouveau : nouvelle demande');
    // « dossier » d'un contrôle inconnu : traité comme un nouveau.
    $code = $num('B');
    $r = $controle($code, ['controle.nature' => 'dossier']);
    Essais::egal([201, 'a_verifier'], [$r['http'], $r['statut']], 'dossier d\'un contrôle inconnu : comme un nouveau');
    $erreur($envoi($message($num('B'), ['controle.nature' => 'dossier', 'controle.points' => [], 'controle.resultat' => null])), 422, 'champ_invalide', 'dossier inconnu et sans résultat', 'controle.resultat');
};

$parties['ordre'] = static function () use ($controle, $num, $niveaux, $fiche, $valider, $client, $autre, $date, $point, $actions, $debut): void {
    $niveaux(4, 4);
    $code = $num('A');
    $a    = $controle($code, ['controle.termine_le' => $date(-60), 'emis_le' => $date(-60), 'client.glpi_entite_id' => $client]);
    $valider($a['fiche_id']);
    $r = $controle($code, ['controle.termine_le' => $date(-3600), 'emis_le' => $date(-3600), 'client.glpi_entite_id' => $autre, 'controle.points' => [$point('a', 'defaut')]]);
    $f = $fiche($a['fiche_id']);
    Essais::egal([200, false, 'valide', $client], [$r['http'], $r['applique'], $r['statut'], (int) $f['entities_id']], 'contrôle plus ancien : gardé, sans effet');
    Essais::vrai(in_array('controle_ancien', $actions($a['fiche_id']), true), 'contrôle plus ancien : dans l\'historique');
    // Dossier : seul « emis_le » compte.
    $id = 'ordre-' . $code;
    $code = $num('B');
    $a = $controle($code, ['controle.id' => $id, 'controle.termine_le' => $date(-600), 'emis_le' => $date(-60), 'client.glpi_entite_id' => $client]);
    $controle($code, ['controle.id' => $id, 'controle.nature' => 'dossier', 'controle.termine_le' => $date(-600), 'emis_le' => $date(-300), 'client.glpi_entite_id' => $autre]);
    Essais::egal($client, (int) $fiche($a['fiche_id'])['entities_id'], 'dossier préparé avant : sans effet');
    $controle($code, ['controle.id' => $id, 'controle.nature' => 'dossier', 'controle.termine_le' => $date(-600), 'emis_le' => $date(-10), 'client.glpi_entite_id' => $autre]);
    Essais::egal($autre, (int) $fiche($a['fiche_id'])['entities_id'], 'dossier préparé après : appliqué');
    // Contrôle plus récent, mais dossier préparé avant : le contrôle compte, pas son client.
    $r = $controle($code, ['controle.termine_le' => $date(-5), 'emis_le' => $date(-400), 'client.glpi_entite_id' => $client]);
    Essais::egal([true, $autre], [$r['applique'], (int) $fiche($a['fiche_id'])['entities_id']], 'client : l\'envoi le plus récent gagne');
    // Début de déploiement plus ancien que le contrôle.
    $r = $debut($code, -7200);
    Essais::egal([200, false, 'a_verifier'], [$r[0], $r[1]['applique'], $r[1]['statut']], 'déploiement plus ancien : sans effet');
};

$parties['client'] = static function () use ($controle, $num, $niveaux, $fiche, $client, $autre, $date, $suite, $admin): void {
    $niveaux(4, 4);
    $r = $controle($num('A'));
    $f = $fiche($r['fiche_id']);
    Essais::egal([0, 'a_verifier'], [(int) $f['client_connu'], $f['statut']], 'client inconnu : à compléter, sans erreur');
    $r = $controle($num('A'), ['client.glpi_entite_id' => 99999999, 'client.code' => '000000', 'client.nom' => 'Client exemple']);
    $f = $fiche($r['fiche_id']);
    Essais::egal([201, 0, '000000', 'Client exemple'], [$r['http'], (int) $f['client_connu'], $f['client_code'], $f['client_nom']], 'entité supprimée : à compléter, code et nom gardés');
    $r = $controle($num('A'), ['client.glpi_entite_id' => 0]);
    Essais::egal([1, 0], [(int) $fiche($r['fiche_id'])['client_connu'], (int) $fiche($r['fiche_id'])['entities_id']], 'entité 0 : un vrai client');
    Reglages::set(['entite_defaut' => $autre]);
    $r = $controle($num('A'));
    Essais::egal([0, $autre], [(int) $fiche($r['fiche_id'])['client_connu'], (int) $fiche($r['fiche_id'])['entities_id']], 'à compléter : rangé dans l\'entité par défaut');
    Reglages::set(['entite_defaut' => 0]);

    // Le code et le nom reçus servent à proposer un client, jamais à le choisir.
    $exact = (int) (new Entity())->add(['name' => "Société d'essai n° 1 $suite", 'entities_id' => 0, 'registration_number' => "C$suite"]);
    $r     = $controle($num('A'), ['client.code' => "c$suite", 'client.nom' => 'Autre nom']);
    $admin();
    Essais::egal([0, [$exact]], [(int) $fiche($r['fiche_id'])['client_connu'], array_keys(Fiche::proposerClients("c$suite", 'Autre nom'))], 'proposé d\'après son code, pas choisi');
    Essais::egal([$exact], array_keys(Fiche::proposerClients('', "SOCIETE D'ESSAI N° 1 $suite")), 'proposé d\'après son nom, sans tenir compte des accents');
    Essais::egal([], Fiche::proposerClients('', ''), 'rien reçu : rien de proposé');

    // Complété à la main, puis un envoi qui n'en dit rien de neuf.
    $code = $num('B');
    $a    = $controle($code, ['client.nom' => 'Client exemple', 'emis_le' => $date(-120), 'controle.termine_le' => $date(-120)]);
    Moteur::modifierDossier($a['fiche_id'], ['entities_id' => $client, 'commande' => 'BC-MAIN']);
    $controle($code, ['client.nom' => 'Client exemple', 'emis_le' => $date(-60), 'controle.termine_le' => $date(-60)]);
    $f = $fiche($a['fiche_id']);
    Essais::egal([$client, 1, 'BC-MAIN'], [(int) $f['entities_id'], (int) $f['client_connu'], $f['commande']], 'complété à la main : une valeur identique ne l\'efface pas');
    $controle($code, ['client.glpi_entite_id' => $autre, 'commande.reference' => 'bc-socle ', 'emis_le' => $date(-40), 'controle.termine_le' => $date(-40)]);
    $f = $fiche($a['fiche_id']);
    Essais::egal([$autre, 'BC-SOCLE'], [(int) $f['entities_id'], $f['commande']], 'valeur changée dans l\'outil : appliquée');
    $controle($code, ['emis_le' => $date(-20), 'controle.termine_le' => $date(-20)]);
    $f = $fiche($a['fiche_id']);
    Essais::egal([0, ''], [(int) $f['client_connu'], $f['commande']], 'valeur devenue vide : retirée');
};

$parties['lots'] = static function () use ($controle, $num, $niveaux, $fiche, $client, $autre, $date, $valider, $DB, $prefix, $passages, $mails, $etatApi, $login, $admin): void {
    $niveaux(4, 4);
    $bc = 'BC' . $num('L');
    $pc = static fn(string $ref, int $entity, array $plus = []): array => $controle($num('L'), $plus + ['client.glpi_entite_id' => $entity, 'commande.reference' => $ref, 'commande.quantite_prevue' => 3]);
    $a  = $pc($bc, $client);
    $b  = $pc(' ' . strtolower($bc) . ' ', $client);
    $x  = $pc($bc, $autre);
    Essais::egal([true, false], [$a['lot_id'] === $b['lot_id'], $a['lot_id'] === $x['lot_id']], 'même client et même bon de commande : un lot');
    Essais::egal(null, $fiche($a['fiche_id'])['date_demande'], '2 PC sur 3 : la demande attend');
    $c = null;
    $n = $mails('demande', static function () use ($pc, $bc, $client, &$c): void { $c = $pc($bc, $client); });
    Essais::vrai($n > 0 && $fiche($a['fiche_id'])['date_demande'] !== null, '3 sur 3 : la demande part');
    $valider($a['fiche_id']);
    Essais::egal(['valide', 'valide', 'valide'], array_map(static fn(array $r): string => $fiche($r['fiche_id'])['statut'], [$a, $b, $c]), 'lot validé en une fois');
    $d = $pc($bc, $client);
    Essais::egal(['valide', 'a_verifier'], [$fiche($a['fiche_id'])['statut'], $d['statut']], 'PC en plus : complément, les autres restent validés');

    // Lot terminé à 2 sur 10.
    $bc = 'BC' . $num('T');
    $a  = $pc($bc, $client, ['commande.quantite_prevue' => 10]);
    $b  = $pc($bc, $client, ['commande.quantite_prevue' => 10]);
    Essais::egal(null, $fiche($a['fiche_id'])['date_demande'], '2 sur 10 : la demande attend');
    $f  = $fiche($b['fiche_id']);
    $controle($f['code'], ['controle.nature' => 'dossier', 'controle.id' => $f['socle_controle'], 'client.glpi_entite_id' => $client, 'commande.reference' => $bc, 'commande.quantite_prevue' => 10, 'commande.lot_termine' => true]);
    $lot = Moteur::lot($a['lot_id']);
    Essais::egal([2, 1, true], [(int) $lot['quantite'], (int) $lot['termine'], $fiche($a['fiche_id'])['date_demande'] !== null], 'lot terminé : 2 sur 2, la demande part');

    // Quantité : l'envoi le plus récent, pour tout le lot.
    $bc = 'BC' . $num('Q');
    $a  = $pc($bc, $client, ['commande.quantite_prevue' => 5, 'emis_le' => $date(-60)]);
    $pc($bc, $client, ['commande.quantite_prevue' => 9, 'emis_le' => $date(-600)]);
    Essais::egal(5, (int) Moteur::lot($a['lot_id'])['quantite'], 'quantité : l\'envoi préparé avant ne compte pas');
    $pc($bc, $client, ['commande.quantite_prevue' => 4]);
    Essais::egal(4, (int) Moteur::lot($a['lot_id'])['quantite'], 'quantité : l\'envoi le plus récent');
    // Un PC sorti du lot par un responsable : le nombre attendu baisse, et un envoi identique ne le remonte pas.
    $f = $fiche($a['fiche_id']);
    $login('responsable.a');
    Moteur::sortirDuLot($a['fiche_id']);
    $admin();
    Essais::egal(3, (int) Moteur::lot($a['lot_id'])['quantite'], 'PC sorti du lot : un de moins');
    $pc($bc, $client, ['commande.quantite_prevue' => 4]);
    Essais::egal(3, (int) Moteur::lot($a['lot_id'])['quantite'], '… la même quantité renvoyée ne la remonte pas');

    // Bon de commande connu, client pas encore : lot à compléter, réuni dès que le client est connu.
    $bc = 'BC' . $num('I');
    $a  = $controle($num('I'), ['commande.reference' => $bc, 'commande.quantite_prevue' => 2, 'client.nom' => 'Client exemple']);
    $b  = $controle($num('I'), ['commande.reference' => $bc, 'commande.quantite_prevue' => 2, 'client.nom' => 'Client exemple']);
    Essais::egal([true, 0], [$a['lot_id'] !== null && $a['lot_id'] === $b['lot_id'], (int) Moteur::lot($a['lot_id'])['client_connu']], 'client inconnu : un lot à compléter');
    Moteur::completerClient($a['lot_id'], $client);
    $f = $fiche($a['fiche_id']);
    Essais::egal([$client, 2], [(int) $f['entities_id'], (int) Moteur::lot((int) $f['plugin_controledepart_lots_id'])['quantite']], 'client complété : le lot suit');
    $r = $controle($num('I'), ['commande.reference' => $bc, 'commande.quantite_prevue' => 2, 'client.glpi_entite_id' => $client]);
    Essais::egal((int) $f['plugin_controledepart_lots_id'], $r['lot_id'], 'le bon lot reçoit la suite');
};

$parties['sav'] = static function () use ($controle, $num, $niveaux, $fiche, $client, $autre, $ticket, $sav, $login, $admin, $date, $DB, $debut, $techA): void {
    $niveaux(4, 3);
    // Fiche de SAV en cours : le contrôle s'y ajoute.
    $t    = $ticket($client);
    $code = $num('A');
    $login('technicien.a');
    $f    = $sav($code, $t);
    $admin();
    $r = $controle($code, ['client.glpi_entite_id' => $autre]);
    Essais::egal([(int) $f['id'], 'sav', 3, 'a_verifier'], [$r['fiche_id'], $r['origine'], $r['niveau'], $r['statut']], 'fiche de SAV active : contrôle ajouté, niveau SAV');
    Essais::egal([$client, $techA], [(int) $fiche($r['fiche_id'])['entities_id'], (int) $fiche($r['fiche_id'])['users_id_tech']], 'client du ticket et technicien du SAV gardés');

    // Un ticket d'installation n'est pas un SAV.
    $serial = $num('B');
    $pc = (int) (new Computer())->add(['name' => "PC $serial", 'serial' => $serial, 'entities_id' => $client]);
    $t  = $ticket($client);
    (new Item_Ticket())->add(['tickets_id' => $t, 'itemtype' => 'Computer', 'items_id' => $pc]);
    $r = $controle($serial, ['client.glpi_entite_id' => $client]);
    Essais::egal(['neuf', 4], [$r['origine'], $r['niveau']], 'ticket ouvert, « Tickets d\'atelier » vide : un neuf');

    // Reconnu par « Tickets d'atelier » : SAV avant même le rapport d'atelier.
    $groupe = (int) (new Group())->add(['name' => 'Atelier ' . $serial, 'entities_id' => 0, 'is_recursive' => 1, 'is_assign' => 1]);
    Reglages::set(['tickets_groupes' => json_encode([$groupe])]);
    $serial = $num('C');
    $pc = (int) (new Computer())->add(['name' => "PC $serial", 'serial' => $serial, 'entities_id' => $client]);
    $t  = $ticket($client, ['_groups_id_assign' => $groupe]);
    (new Item_Ticket())->add(['tickets_id' => $t, 'itemtype' => 'Computer', 'items_id' => $pc]);
    $r = $controle($serial, ['client.glpi_entite_id' => $autre, 'commande.reference' => 'BC-IGNORE']);
    $f = $fiche($r['fiche_id']);
    Essais::egal(['sav', 3, 'en_preparation', $t, $client, ''], [$r['origine'], $r['niveau'], $r['statut'], (int) $f['tickets_id'], (int) $f['entities_id'], $f['commande']], 'ticket d\'atelier : SAV, la liste reste à faire');
    $login('technicien.a');
    $sav($serial, $t);
    $admin();
    Essais::egal('a_verifier', $fiche($r['fiche_id'])['statut'], 'liste et contrôle faits : à vérifier');
    // Réinstallé : la liste reste, il manque le contrôle de l'outil.
    $debut($serial);
    $f = $fiche($r['fiche_id']);
    Essais::egal(['en_preparation', 1, null], [$f['statut'], (int) $f['liste_ok'], $f['socle_ok']], 'SAV réinstallé : la liste reste, le contrôle est à refaire');
    $controle($serial);
    Essais::egal('a_verifier', $fiche($r['fiche_id'])['statut'], '… puis à vérifier');
    Reglages::set(['tickets_groupes' => '[]']);

    // Neuf d'abord, SAV ensuite : même fiche, son contrôle est gardé.
    $code = $num('D');
    $r    = $controle($code, ['client.glpi_entite_id' => $client]);
    $login('technicien.a');
    $f    = $sav($code, $ticket($client));
    $admin();
    Essais::egal([$r['fiche_id'], 'sav', 1, 'a_verifier'], [(int) $f['id'], $fiche((int) $f['id'])['origine'], (int) $fiche((int) $f['id'])['socle_ok'], $fiche((int) $f['id'])['statut']], 'neuf devenu SAV : le contrôle de l\'outil est gardé');
};

$parties['parti'] = static function () use ($controle, $num, $niveaux, $fiche, $valider, $sortie, $date, $actions, $point, $passages): void {
    $niveaux(4, 4);
    $code = $num('A');
    $a    = $controle($code, ['controle.id' => "p-$code", 'controle.termine_le' => $date(-7200), 'emis_le' => $date(-7200)]);
    $valider($a['fiche_id']);
    $sortie([$code], ['date' => $date(-3600)]);
    Essais::egal('parti', $fiche($a['fiche_id'])['statut'], 'parti');
    foreach (['dossier' => ['controle.id' => "p-$code"], 'correction' => []] as $nature => $plus) {
        $r = $controle($code, $plus + ['controle.nature' => $nature, 'controle.points' => [$point('a', 'defaut')]]);
        Essais::egal([200, false, $a['fiche_id'], 'parti'], [$r['http'], $r['applique'], $r['fiche_id'], $r['statut']], "$nature après le départ : dans l'historique");
    }
    $r = $controle($code, ['controle.termine_le' => $date(-5000)]);
    Essais::egal([false, $a['fiche_id'], 'parti'], [$r['applique'], $r['fiche_id'], $r['statut']], 'nouveau, fait avant le départ : rangé dans l\'ancienne fiche');
    Essais::egal(1, countElementsInTable($passages, ['code' => $code]), 'aucune autre fiche');
    $r = $controle($code);
    Essais::egal([true, true, 'a_verifier'], [$r['applique'], $r['fiche_id'] > $a['fiche_id'], $r['statut']], 'nouveau, fait après le départ : nouvelle fiche');
};

$parties['auto'] = static function () use ($controle, $num, $niveaux, $fiche, $user, $respA, $techA, $suite, $DB, $prefix): void {
    $niveaux(4, 4);
    $who = 'Resp.' . $suite;
    $own = ['technicien.identifiant' => $who, 'technicien.nom' => 'Responsable A'];
    Essais::egal('a_verifier', $controle($num('A'), $own)['statut'], 'technicien jamais vu : à vérifier');
    $row = $DB->request(['FROM' => $prefix . 'correspondances', 'WHERE' => ['identifiant' => mb_strtolower($who)]])->current();
    Essais::egal([0], [(int) $row['confirme']], 'proposé, pas confirmé');
    PluginControledepartCorrespondance::enregistrer(['correspondances' => [$row['id'] => ['users_id' => $respA]]]);
    Essais::egal('a_verifier', $controle($num('A'), $own)['statut'], 'relié sans confirmation : à vérifier');
    PluginControledepartCorrespondance::enregistrer(['correspondances' => [$row['id'] => ['users_id' => $respA, 'confirme' => 1]]]);
    Essais::egal('a_verifier', $controle($num('A'), $own + ['technicien.authentifie' => false])['statut'], 'nom choisi dans une liste : à vérifier');
    $r = $controle($num('A'), $own);
    $f = $fiche($r['fiche_id']);
    Essais::egal(['valide', 1, $respA, getUserName($respA)], [$r['statut'], (int) $f['auto_valide'], (int) $f['users_id_valide'], $f['valide_par']], 'authentifié, confirmé et responsable : validé d\'office, à son nom');
    PluginControledepartCorrespondance::enregistrer(['correspondances' => [$row['id'] => ['users_id' => $techA, 'confirme' => 1]]]);
    $r = $controle($num('A'), $own);
    Essais::egal(['a_verifier', $techA], [$r['statut'], (int) $fiche($r['fiche_id'])['users_id_tech']], 'relié à un technicien : à vérifier, à son nom');
    // « rene » et « rené » sont deux personnes ; « Rene » et « rene », une seule.
    $controle($num('A'), ['technicien.identifiant' => "$suite.rene"]);
    $id = (int) $DB->request(['FROM' => $prefix . 'correspondances', 'WHERE' => ['identifiant' => mb_strtolower("$suite.rene")]])->current()['id'];
    PluginControledepartCorrespondance::enregistrer(['correspondances' => [$id => ['users_id' => $respA, 'confirme' => 1]]]);
    Essais::egal(['valide', 'a_verifier'], [$controle($num('A'), ['technicien.identifiant' => "$suite.RENE"])['statut'], $controle($num('A'), ['technicien.identifiant' => "$suite.René"])['statut']], 'un accent de différence : une autre personne');
};

// ---- Début d'un déploiement ----------------------------------------------------------------------------------------

$parties['evenements'] = static function () use ($appel, $erreur, $socle, $controle, $num, $niveaux, $fiche, $valider, $debut, $motif, $login, $admin, $uuid, $date, $sortie): void {
    $niveaux(4, 4);
    $r = $debut($num('Z'));
    Essais::egal([200, true, false, null, null], [$r[0], $r[1]['ok'], $r[1]['applique'], $r[1]['fiche_id'], $r[1]['statut']], 'PC inconnu : ok, sans effet');
    foreach (['a_verifier', 'valide', 'refuse', 'force', 'controle'] as $statut) {
        $niveaux($statut === 'controle' ? 2 : 4, 4);
        $code = $num('E');
        $a    = $controle($code, ['controle.termine_le' => $date(-60), 'emis_le' => $date(-60)]);
        $login('responsable.a');
        match ($statut) {
            'valide' => Moteur::valider($a['fiche_id'], 0, [$a['fiche_id']]),
            'refuse' => Moteur::refuser($a['fiche_id'], $motif('Autre'), 'Vis manquante'),
            'force'  => Moteur::forcer([$a['fiche_id']], 'Autre', 'Urgence du client'),
            default  => null,
        };
        $admin();
        Essais::egal($statut, $fiche($a['fiche_id'])['statut'], "avant : $statut");
        $r = $debut($code);
        Essais::egal([200, true, $a['fiche_id'], 'en_preparation'], [$r[0], $r[1]['applique'], $r[1]['fiche_id'], $r[1]['statut']], "$statut : retour en préparation");
    }
    $niveaux(4, 4);
    $r = $controle($code);
    Essais::egal([$a['fiche_id'], 'controle'], [$r['fiche_id'], $r['statut']], 'niveau 2 : contrôle refait après la réinstallation');
    $sortie([$code]);
    $r = $debut($code);
    Essais::egal([false, 'parti'], [$r[1]['applique'], $r[1]['statut']], 'parti : ne change pas');
    $code = $num('F');
    $a    = $controle($code);
    $login('responsable.a');
    Moteur::clore($a['fiche_id'], 'Mis au rebut');
    $admin();
    $r = $debut($code);
    Essais::egal([false, 'clos'], [$r[1]['applique'], $r[1]['statut']], 'fiche fermée : ne change pas');
    $erreur($appel('POST', 'evenements.php', ['api' => 1, 'evenement_id' => $uuid(), 'type' => 'autre', 'numero_serie' => $code, 'date' => $date()], $socle), 422, 'champ_invalide', 'type inconnu', 'type');
    $erreur($appel('POST', 'evenements.php', ['api' => 1, 'evenement_id' => $uuid(), 'type' => 'deploiement_demarre', 'numero_serie' => $code, 'date' => $date(900)], $socle), 422, 'date_future', 'date en avance', 'date');
};

// ---- « Ce PC peut-il partir ? » ------------------------------------------------------------------------------------

$parties['etat'] = static function () use ($appel, $socle, $kiosque, $controle, $num, $niveaux, $fiche, $valider, $etatApi, $client, $autre, $login, $admin, $motif, $sortie, $DB, $passages): void {
    $champs = ['ok', 'api', 'code', 'reconnu_comme', 'trouve', 'autorise', 'avertissement', 'motif', 'message', 'niveau', 'total', 'valides', 'client', 'comparaison_bl', 'tronque', 'fiches'];
    $vu     = static fn(array $r): array => [$r['autorise'], $r['avertissement'], $r['motif']];
    $niveaux(4, 3);
    $r = $etatApi($num('Z'));
    Essais::egal($champs, array_keys($r), 'champs du contrat');
    Essais::egal([false, false, 'inconnu', false, 'inconnu', 4, 'Aucun contrôle connu pour ce PC. Faire le contrôle, puis rescanner.', null, []],
        [...$vu($r), $r['trouve'], $r['reconnu_comme'], $r['niveau'], $r['message'], $r['client'], $r['fiches']], 'code inconnu : niveau le plus élevé des deux');
    Essais::egal(200, $appel('GET', 'etat.php?code=JAMAISVU123', null, $socle)[0], 'code inconnu : 200, et Socle peut demander aussi');
    Reglages::set(['transition_fin' => date('Y-m-d')]);
    Essais::egal([true, true, 'inconnu'], $vu($etatApi($num('Z'))), 'période de transition : autorisé, avec un avertissement');
    Reglages::set(['transition_fin' => '']);
    $niveaux(2, 3);
    Essais::egal([true, true, 'inconnu'], $vu($etatApi($num('Z'))), 'inconnu au niveau 3 : averti');
    $niveaux(2, 1);
    Essais::egal([true, false, 'inconnu'], $vu($etatApi($num('Z'))), 'inconnu au niveau 2 : libre');
    Essais::egal([false, 'inconnu'], [$etatApi('')['autorise'], $etatApi('')['motif']], 'aucun code : non');

    $niveaux(4, 4);
    $code = $num('A');
    $a    = $controle($code, ['client.glpi_entite_id' => $client, 'controle.id' => "e-$code"]);
    $r    = $etatApi(' ' . strtolower($code));
    Essais::egal([false, false, 'a_verifier', 'numero_serie', $code, 1, 0], [...$vu($r), $r['reconnu_comme'], $r['code'], $r['total'], $r['valides']], 'à vérifier');
    Essais::egal([$a['fiche_id'], "e-$code", $code, 'Modele exemple', 'a_verifier', false, null, null, null], array_values($r['fiches'][0]), 'la fiche');
    Essais::egal(['id', 'controle_id', 'numero_serie', 'modele', 'statut', 'auto_valide', 'valide_par', 'valide_le', 'motif_refus'], array_keys($r['fiches'][0]), 'champs de la fiche');
    $valider($a['fiche_id']);
    $r = $etatApi($code);
    Essais::egal([true, false, 'valide', 1], [...$vu($r), $r['valides']], 'validé');
    Essais::vrai($r['fiches'][0]['valide_par'] !== '' && preg_match('/^\d{4}-\d\d-\d\dT\d\d:\d\d:\d\d[+-]\d\d:\d\d$/', (string) $r['fiches'][0]['valide_le']) === 1, 'par qui et quand, avec le fuseau', $r['fiches'][0]);
    Essais::egal('non_verifiable', $r['comparaison_bl'], 'sans bon : non vérifiable');
    $login('responsable.a');
    $b = $controle($num('B'));
    Moteur::refuser($b['fiche_id'], $motif('Autre'), 'Vis manquante');
    $r = $etatApi($fiche($b['fiche_id'])['code']);
    Essais::egal([false, false, 'refuse', 'Autre'], [...$vu($r), $r['fiches'][0]['motif_refus']], 'refusé, avec son motif');
    Moteur::forcer([$b['fiche_id']], 'Autre', 'Urgence du client');
    $r = $etatApi($fiche($b['fiche_id'])['code']);
    Essais::egal([true, false, 'force', true, true], [...$vu($r), $r['fiches'][0]['valide_par'] !== null, $r['fiches'][0]['valide_le'] !== null], 'départ forcé, par qui et quand');
    $c = $controle($num('C'));
    Moteur::clore($c['fiche_id'], 'Mis au rebut');
    Essais::egal([false, false, 'clos'], $vu($etatApi($fiche($c['fiche_id'])['code'])), 'fiche fermée');
    $admin();
    $sortie([$code]);
    $r = $etatApi($code);
    Essais::egal([false, false, 'deja_parti', 0, 0], [...$vu($r), $r['total'], $r['valides']], 'déjà parti : non autorisé au kiosque');
    $niveaux(3, 3);
    Essais::egal([true, true, 'a_verifier'], $vu($etatApi($fiche($controle($num('D'))['fiche_id'])['code'])), 'niveau 3 : autorisé, avec un avertissement');
    $i = 'S-7K2F-' . random_int(100000, 999999);
    $controle($i, ['equipement.numero_interne' => true]);
    Essais::egal('numero_interne', $etatApi(strtolower($i))['reconnu_comme'], 'numéro interne');
};

$parties['etat_lot'] = static function () use ($controle, $num, $niveaux, $fiche, $valider, $etatApi, $client, $autre, $sortie, $DB, $passages): void {
    $niveaux(4, 4);
    $bc = 'BC' . $num('E');
    $pc = static fn(int $entity, int $n = 3): array => $controle($num('E'), ['client.glpi_entite_id' => $entity, 'commande.reference' => $bc, 'commande.quantite_prevue' => $n]);
    $a  = $pc($client);
    $b  = $pc($client);
    $r  = $etatApi(strtolower($bc));
    Essais::egal(['commande', $bc, false, 'incomplet', 3, 0, 2], [$r['reconnu_comme'], $r['code'], $r['autorise'], $r['motif'], $r['total'], $r['valides'], count($r['fiches'])], 'lot incomplet : 2 PC sur 3');
    $c  = $pc($client);
    $valider($a['fiche_id']);
    $r  = $etatApi($bc);
    Essais::egal([true, 'valide', 3, 3], [$r['autorise'], $r['motif'], $r['total'], $r['valides']], 'lot validé');
    // Un PC part seul : la décision porte sur ceux qui restent, la liste garde tout le lot.
    $sortie([$fiche($a['fiche_id'])['code']]);
    $r = $etatApi($bc);
    Essais::egal([true, 2, 2, 3], [$r['autorise'], $r['total'], $r['valides'], count($r['fiches'])], 'lot en partie parti');
    $login = $controle($fiche($b['fiche_id'])['code'], ['controle.nature' => 'correction', 'client.glpi_entite_id' => $client, 'commande.reference' => $bc, 'commande.quantite_prevue' => 3]);
    Essais::egal([false, 'incomplet'], [$etatApi($bc)['autorise'], $etatApi($bc)['motif']], 'un PC à revalider : le lot attend');
    Essais::egal([true, 'valide'], [$etatApi($fiche($c['fiche_id'])['code'])['autorise'], $etatApi($fiche($c['fiche_id'])['code'])['motif']], '… un autre PC du lot répond pour lui-même');
    // Même bon de commande chez deux clients.
    $d = $pc($autre, 1);
    $r = $etatApi($bc);
    Essais::egal([false, 'ambigu', true], [$r['autorise'], $r['motif'], count($r['fiches']) >= 3], 'même bon de commande chez deux clients : ambigu');
    Essais::vrai(str_contains($r['client'], ' / '), 'les deux clients sont nommés', $r['client']);

    // 500 fiches au plus.
    $bc2 = 'BC' . $num('M');
    $f   = $fiche($controle($num('M'), ['client.glpi_entite_id' => $client, 'commande.reference' => $bc2])['fiche_id']);
    $row = $f;
    unset($row['id']);
    for ($i = 1; $i <= 500; $i++) {
        $DB->insert($passages, ['code' => $f['code'] . "-$i", 'code_actif' => $f['code'] . "-$i", 'name' => $f['code'] . "-$i"] + $row);
    }
    $t = microtime(true);
    $r = $etatApi($bc2);
    $t = microtime(true) - $t;
    Essais::egal([500, true, 501], [count($r['fiches']), $r['tronque'], $r['total']], '501 PC : 500 donnés, et c\'est dit');
    Essais::vrai($t < 5, '501 PC : moins de 5 secondes', round($t, 1));
    $DB->delete($passages, ['commande' => $bc2]);
};

$parties['etat_bon'] = static function () use ($controle, $num, $niveaux, $fiche, $valider, $etatApi, $client, $DB, $prefix): void {
    $niveaux(4, 4);
    $a  = $controle($num('A'), ['client.glpi_entite_id' => $client]);
    $f  = $fiche($a['fiche_id']);
    $bl = 'BL' . random_int(1000000, 9999999);
    $valider($a['fiche_id']);
    PluginControledepartBon::rattacher([$a['fiche_id']], $bl);
    $r = $etatApi($bl);
    Essais::egal(['bl', true, 'valide', 'non_verifiable'], [$r['reconnu_comme'], $r['autorise'], $r['motif'], $r['comparaison_bl']], 'bon rattaché à la main, pas lu : ne bloque pas');
    PluginControledepartBon::verifier($a['fiche_id'], $bl, 'Bon ' . $bl . "\nN° de série : " . $f['code']);
    Essais::egal('conforme', $etatApi($f['code'], $bl)['comparaison_bl'], 'le bon porte le numéro : conforme');
    PluginControledepartBon::verifier($a['fiche_id'], $bl, 'Bon ' . $bl . "\nN° de série : 5CG9999XYZ");
    $r = $etatApi($f['code'], strtolower($bl));
    Essais::egal([false, 'bl_different', 'different'], [$r['autorise'], $r['motif'], $r['comparaison_bl']], 'le bon porte un autre numéro : arrêté');
    Essais::egal([false, 'bl_different'], [$etatApi($f['code'])['autorise'], $etatApi($f['code'])['motif']], '… même sans présenter le bon');
    $r = $etatApi($f['code'], 'BL-INCONNU-1');
    Essais::egal([true, 'non_verifiable'], [$r['autorise'], $r['comparaison_bl']], 'bon inconnu : non vérifiable, ne bloque pas');
    // Une lecture automatique qui écartait ce bon ne compte que si on le présente.
    $DB->update($prefix . 'bons', ['auto' => 1], ['fiches_id' => $a['fiche_id'], 'numero' => $bl]);
    Essais::egal([true, false], [$etatApi($f['code'])['autorise'], $etatApi($f['code'], $bl)['autorise']], 'bon d\'un autre PC : arrête seulement s\'il est présenté');
};

// ---- Départs ----------------------------------------------------------------------------------------------------------

$parties['sorties'] = static function () use ($appel, $erreur, $kiosque, $controle, $num, $niveaux, $fiche, $valider, $sortie, $client, $autre, $date, $uuid, $mails, $DB, $prefix, $passages, $actions, $compte): void {
    $niveaux(4, 4);
    $a = $controle($num('A'));
    $valider($a['fiche_id']);
    $code = $fiche($a['fiche_id'])['code'];
    $id   = $uuid();
    $at   = $date(-120);
    $n    = $mails('non_controle', static function () use ($sortie, $code, $compte, $id, $at): void {
        Essais::egal([201, true, 1, 0, 0], $compte($sortie([strtolower($code)], ['evenement_id' => $id, 'date' => $at])), 'PC validé : parti');
    });
    $f = $fiche($a['fiche_id']);
    $s = $DB->request(['FROM' => $prefix . 'sorties', 'WHERE' => ['fiches_id' => $a['fiche_id']]])->current();
    Essais::egal([0, 'parti', 'transporteur', date('Y-m-d H:i:s', strtotime($at)), 0], [$n, $f['statut'], $f['sortie_mode'], $f['date_sortie'], (int) $f['depart_non_controle']], 'état, mode et heure du départ');
    Essais::egal([1, 'kiosque', 'COLIS-EXEMPLE-1', 'Transporteur exemple', 'Technicien A', 'POSTE-STOCK', $id], [(int) $s['autorisee'], $s['source'], $s['colis'], $s['transporteur'], $s['operateur'], $s['poste'], $s['evenement_id']], 'trace du départ');
    Essais::egal([201, true, 0, 1, 0], $compte($sortie([$code])), 'déjà parti : pas compté deux fois');
    Essais::egal(1, countElementsInTable($prefix . 'sorties', ['fiches_id' => $a['fiche_id']]), 'un seul départ');

    // Pas validé : enregistré quand même, avec une alerte.
    $b = $controle($num('B'));
    $n = $mails('non_controle', static function () use ($sortie, $b, $fiche, $compte): void {
        Essais::egal([201, true, 1, 0, 1], $compte($sortie([$fiche($b['fiche_id'])['code']], ['mode' => 'technicien'])), 'PC pas validé : enregistré, avec une alerte');
    });
    Essais::egal([true, 'parti', 1], [$n > 0, $fiche($b['fiche_id'])['statut'], (int) $fiche($b['fiche_id'])['depart_non_controle']], '… et les responsables sont prévenus');

    // Un bon de commande fait sortir tous les PC restants. Deux codes du même PC comptent une fois.
    $bc = 'BC' . $num('S');
    $l  = array_map(static fn(int $i): array => $controle($num('S'), ['client.glpi_entite_id' => $client, 'commande.reference' => $bc, 'commande.quantite_prevue' => 3]), [1, 2, 3]);
    $valider($l[0]['fiche_id']);
    $sortie([$fiche($l[0]['fiche_id'])['code']]);
    Essais::egal([201, true, 2, 1, 0], $compte($sortie([$bc, $fiche($l[1]['fiche_id'])['code']])), 'bon de commande : les PC restants partent, une seule fois');

    // Bon de livraison.
    $c  = $controle($num('L'), ['client.glpi_entite_id' => $client]);
    $bl = 'BL' . random_int(1000000, 9999999);
    PluginControledepartBon::rattacher([$c['fiche_id']], $bl);
    $valider($c['fiche_id']);
    Essais::egal([201, true, 1, 0, 0], $compte($sortie([$bl])), 'bon de livraison : son PC part');

    // Sans PC.
    $id = $uuid();
    Essais::egal([201, true, 0, 0, 0], $compte($sortie([], ['sans_pc' => true, 'evenement_id' => $id])), 'colis sans PC');
    Essais::egal(1, countElementsInTable($prefix . 'sorties', ['evenement_id' => $id, 'fiches_id' => 0, 'sans_pc' => 1]), 'colis sans PC : tracé');
    $erreur($sortie([]), 422, 'champ_invalide', 'ni code ni « sans_pc »', 'codes');
    $erreur($sortie(['A1B2C3'], ['mode' => 'pigeon']), 422, 'champ_invalide', 'mode inconnu', 'mode');
    $erreur($sortie(['A1B2C3'], ['date' => $date(900)]), 422, 'date_future', 'date en avance', 'date');
    $erreur($sortie([12]), 422, 'champ_invalide', 'code qui n\'est pas un texte', 'codes[0]');

    // Code inconnu : une fiche montre ce départ.
    $x = $num('X');
    $n = $mails('non_controle', static function () use ($sortie, $x, $compte): void { Essais::egal([201, true, 1, 0, 1], $compte($sortie([$x])), 'code inconnu, niveau 4 : enregistré, avec une alerte'); });
    $f = $DB->request(['FROM' => $passages, 'WHERE' => ['code' => $x]])->current();
    Essais::egal([true, 'parti', 1, 0], [$n > 0, $f['statut'], (int) $f['depart_non_controle'], (int) $f['client_connu']], '… sa fiche le dit');
    Essais::egal([201, true, 1, 0, 1], $compte($sortie(['Default string'])), 'faux numéro : enregistré sous un numéro interne');
    $niveaux(3, 3);
    $x = $num('X');
    Essais::egal([201, true, 1, 0, 0], $compte($sortie([$x])), 'code inconnu, niveau 3 : sans mail');
    Essais::egal([0, 1], array_map('intval', array_values($DB->request(['SELECT' => ['depart_non_controle', 'aurait_bloque'], 'FROM' => $passages, 'WHERE' => ['code' => $x]])->current())), '… compté « aurait été bloqué »');
    $niveaux(2, 2);
    $x = $num('X');
    Essais::egal([201, true, 0, 0, 0], $compte($sortie([$x])), 'code inconnu, niveau 2 : simple trace');
    Essais::egal([0, 1], [countElementsInTable($passages, ['code' => $x]), countElementsInTable($prefix . 'sorties', ['code' => $x])], '… pas de fiche');
    $niveaux(4, 4);

    // Code ambigu : aucun PC n'est noté parti au hasard.
    $bc = 'BC' . $num('D');
    $p  = $controle($num('D'), ['client.glpi_entite_id' => $client, 'commande.reference' => $bc]);
    $q  = $controle($num('D'), ['client.glpi_entite_id' => $autre, 'commande.reference' => $bc]);
    Essais::egal([201, true, 0, 0, 2], $compte($sortie([$bc])), 'code ambigu : enregistré, avec une alerte');
    Essais::egal(['a_verifier', 'a_verifier'], [$fiche($p['fiche_id'])['statut'], $fiche($q['fiche_id'])['statut']], '… aucun PC choisi au hasard');

    // Passage forcé au poste.
    $e = $controle($num('F'));
    $r = $sortie([$fiche($e['fiche_id'])['code']], ['forcage' => ['par' => 'Technicien A', 'motif' => 'Autre', 'precision' => 'GLPI ne répond pas', 'date' => $date(), 'cause' => 'glpi_indisponible']]);
    $s = $DB->request(['FROM' => $prefix . 'sorties', 'WHERE' => ['fiches_id' => $e['fiche_id']]])->current();
    Essais::egal([[201, true, 1, 0, 1], 'glpi_indisponible', 'Technicien A'], [$compte($r), json_decode($s['forcage'], true)['cause'] ?? null, json_decode($s['forcage'], true)['par'] ?? null], 'passage forcé au poste : tracé, alerte car pas validé');
    $e = $controle($num('F'));
    $valider($e['fiche_id']);
    $r = $sortie([$fiche($e['fiche_id'])['code']], ['forcage' => ['par' => 'Technicien A', 'motif' => 'Autre', 'precision' => '', 'date' => $date(), 'cause' => 'glpi_indisponible']]);
    Essais::egal([201, true, 1, 0, 0], $compte($r), 'forcé parce que GLPI ne répondait pas, mais validé : pas d\'alerte');

    // Départ reçu en retard : le PC est revenu et a été recontrôlé depuis.
    $code = $num('R');
    $g = $controle($code);
    $r = $sortie([$code], ['date' => $date(-7200)]);
    Essais::egal([[201, true, 0, 0, 0], 'a_verifier'], [$compte($r), $fiche($g['fiche_id'])['statut']], 'départ plus ancien que le contrôle : tracé, sans effet');
};

$parties['liste'] = static function () use ($fiche, $appel, $erreur, $kiosque, $controle, $num, $niveaux, $client, $DB, $passages): void {
    $niveaux(4, 4);
    $DB->update($passages, ['statut' => 'clos', 'code_actif' => null], ['statut' => 'a_verifier']);
    $get = static fn(): array => $appel('GET', 'liste.php?statut=a_verifier', null, $kiosque)[1];
    Essais::egal(['ok' => true, 'total' => 0, 'elements' => []], $get(), 'rien en attente');
    $code = $num('A');
    $a    = $controle($code, ['client.glpi_entite_id' => $client]);
    $bc   = 'BC' . $num('L');
    foreach ([1, 2] as $i) {
        $b = $controle($num('L'), ['client.glpi_entite_id' => $client, 'commande.reference' => $bc, 'commande.quantite_prevue' => 2]);
    }
    $DB->update($passages, ['date_demande' => date('Y-m-d H:i:s', time() - 3600)], ['commande' => $bc]);
    $r = $get();
    Essais::egal([2, 'lot', "$bc, 2 PC", 'pc'], [$r['total'], $r['elements'][0]['type'], $r['elements'][0]['libelle'], $r['elements'][1]['type']], 'le plus ancien en premier');
    Essais::egal(['type', 'libelle', 'origine', 'client', 'prepare_par', 'depuis', 'url'], array_keys($r['elements'][0]), 'champs du contrat');
    Essais::vrai(str_contains($r['elements'][1]['libelle'], $code) && str_contains($r['elements'][0]['url'], '/front/lot.form.php?id=' . $b['lot_id']) && $r['elements'][1]['prepare_par'] === 'Technicien A', 'libellé, adresse, technicien', $r);
    $one = $r['elements'][1];
    Essais::egal(['neuf', PluginControledepartConfig::client($client), PluginControledepartApi::date($fiche($a['fiche_id'])['date_demande'])], [$one['origine'], $one['client'], $one['depuis']], 'origine, client, depuis quand');
    $row = Moteur::fiche($a['fiche_id']);
    unset($row['id']);
    for ($i = 1; $i <= 60; $i++) {
        $DB->insert($passages, ['code' => "$code-$i", 'code_actif' => "$code-$i", 'name' => "$code-$i"] + $row);
    }
    $r = $get();
    Essais::egal([62, 50], [$r['total'], count($r['elements'])], '50 éléments au plus, le vrai total');
    $erreur($appel('GET', 'liste.php', null, $kiosque), 422, 'champ_invalide', 'sans « statut »', 'statut');
};

// ---- Bons de livraison du plugin Gestion ------------------------------------------------------------------------------

$parties['bons'] = static function () use ($controle, $num, $niveaux, $fiche, $valider, $etatApi, $sortie, $compte, $mails, $bonGestion, $client, $autre, $DB, $prefix, $passages): void {
    if (!is_callable(['PluginGestionDepart', 'parNumero'])) {
        dire('bons : plugin Gestion absent, partie passée.');
        return;
    }
    $niveaux(4, 4);
    $pret = static function () use ($controle, $num, $valider, $client, $fiche): array {
        $a = $controle($num('G'), ['client.glpi_entite_id' => $client]);
        $valider($a['fiche_id']);
        return $fiche($a['fiche_id']);
    };
    // Bon lisible, jamais rattaché : son texte donne le PC. Deux colis, donc deux envois.
    $f  = $pret();
    $bl = $bonGestion($client, $f['code']);
    $r  = $etatApi(strtolower($bl));
    Essais::egal(['bl', true, 'valide', 'conforme', [(int) $f['id']]], [$r['reconnu_comme'], $r['autorise'], $r['motif'], $r['comparaison_bl'], array_column($r['fiches'], 'id')], 'bon lisible : son PC est retrouvé');
    Essais::egal([201, true, 1, 0, 0], $compte($sortie([$bl])), 'premier colis : le PC part');
    $n = $mails('non_controle', static function () use ($sortie, $bl, $compte): void { Essais::egal([201, true, 0, 1, 0], $compte($sortie([$bl])), 'second colis du même bon : déjà parti, sans alerte'); });
    Essais::egal([0, 0], [$n, countElementsInTable($passages, ['numero_brut' => $bl])], '… ni mail, ni fausse fiche');
    // Numéro de série puis bon, dans un envoi ou dans deux ; bon lisible, ou scanné sans texte.
    foreach (['lisible' => true, 'sans texte' => false] as $what => $lisible) {
        foreach (['un envoi' => true, 'deux envois' => false] as $how => $ensemble) {
            if (!$lisible && !$ensemble) {
                continue; // Rien ne relie alors ce bon au PC : il reste un code inconnu.
            }
            $f  = $pret();
            $bl = $bonGestion($client, $lisible ? $f['code'] : null);
            $n  = $mails('non_controle', static function () use ($sortie, $compte, $f, $bl, $ensemble, $what, $how): void {
                if ($ensemble) {
                    Essais::egal([201, true, 1, 0, 0], $compte($sortie([$bl, $f['code']])), "PC et bon $what, $how : un PC");
                } else {
                    $sortie([$f['code']]);
                    Essais::egal([201, true, 0, 1, 0], $compte($sortie([$bl])), "PC puis bon $what, $how : déjà parti");
                }
            });
            Essais::egal([0, 0, 'parti'], [$n, countElementsInTable($passages, ['numero_brut' => $bl]), $fiche((int) $f['id'])['statut']], "$what, $how : ni mail, ni fausse fiche");
            Essais::egal(1, countElementsInTable($prefix . 'bons', ['fiches_id' => $f['id'], 'numero' => $bl]), "$what, $how : bon rattaché au PC");
        }
    }
    // Un bon qui porte un autre numéro que le PC scanné avec lui.
    $f = $pret();
    Essais::egal([201, true, 1, 0, 1], $compte($sortie([$f['code'], $bonGestion($client, '5CG9999XYZ')])), 'PC scanné avec le bon d\'un autre : parti, avec une alerte');

    // Bon sans PC connu : le niveau est celui de son client, dans les deux sens.
    $niveaux(4, 4, [$client => ['neuf' => 1, 'sav' => 1]]);
    $bl = $bonGestion($client, null);
    $r  = $etatApi($bl);
    Essais::egal(['bl', true, false, 'inconnu', 1], [$r['reconnu_comme'], $r['autorise'], $r['avertissement'], $r['motif'], $r['niveau']], 'bon d\'un client au niveau 1 : libre');
    $n = $mails('non_controle', static function () use ($sortie, $bl, $compte): void { Essais::egal([201, true, 0, 0, 0], $compte($sortie([$bl])), '… son départ : simple trace'); });
    Essais::egal([0, 0, 1], [$n, countElementsInTable($passages, ['numero_brut' => $bl]), countElementsInTable($prefix . 'sorties', ['code' => $bl])], '… sans fiche ni mail');
    $niveaux(1, 1, [$client => ['neuf' => 4, 'sav' => 4]]);
    $bl = $bonGestion($client, null);
    Essais::egal([false, 4], [$etatApi($bl)['autorise'], $etatApi($bl)['niveau']], 'bon d\'un client au niveau 4, les autres au niveau 1 : arrêté');
    Essais::egal([201, true, 1, 0, 1], $compte($sortie([$bl])), '… son départ : enregistré, avec une alerte');
    $f = $DB->request(['FROM' => $passages, 'WHERE' => ['numero_brut' => $bl]])->current();
    Essais::egal([$client, 1, 1], [(int) $f['entities_id'], (int) $f['client_connu'], (int) $f['numero_interne']], '… sa fiche porte le client du bon');
    $niveaux(4, 4);
};

// ---- Messages en retard, ou qui parlent d'un ancien passage ---------------------------------------------------------------

$parties['ancien'] = static function () use ($controle, $num, $niveaux, $fiche, $valider, $sortie, $debut, $date, $client, $autre, $ticket, $sav, $login, $admin, $actions, $point, $DB, $prefix, $passages): void {
    $jour    = 86400;
    $enSav   = static function (string $code) use ($ticket, $client, $sav, $login, $admin, $valider): int {
        $t = $ticket($client);
        $login('technicien.a');
        $id = (int) $sav($code, $t)['id'];
        $admin();
        $valider($id);
        return $id;
    };
    $niveaux(4, 4);
    // Passage 1 connu de l'outil et parti ; passage 2 en SAV, validé.
    $code = $num('A');
    $a    = $controle($code, ['controle.termine_le' => $date(-16 * $jour), 'emis_le' => $date(-16 * $jour), 'client.glpi_entite_id' => $client]);
    $sortie([$code], ['date' => $date(-15 * $jour)]);
    $b    = $enSav($code);
    $r    = $controle($code, ['controle.termine_le' => $date(-15 * $jour - 3600), 'controle.points' => [$point('a', 'defaut')]]);
    Essais::egal([200, false, $a['fiche_id'], 'parti', 'valide'], [$r['http'], $r['applique'], $r['fiche_id'], $r['statut'], $fiche($b)['statut']], 'contrôle d\'avant le départ : rangé dans l\'ancien passage, le SAV reste validé');
    $r = $debut($code, -17 * $jour)[1];
    Essais::egal([false, 'valide', true], [$r['applique'], $fiche($b)['statut'], in_array('deploiement', $actions($a['fiche_id']), true)], 'déploiement d\'avant le départ : noté dans l\'ancien passage, le SAV reste validé');
    // Contrôle resté sur une clé USB : le PC est parti sans lui, puis revenu en SAV.
    $code = $num('B');
    $sortie([$code], ['date' => $date(-2 * $jour)]);
    $old  = (int) $DB->request(['FROM' => $passages, 'WHERE' => ['code' => $code]])->current()['id'];
    $b    = $enSav($code);
    $r    = $controle($code, ['controle.termine_le' => $date(-3 * $jour)]);
    Essais::egal([false, $old, 'valide'], [$r['applique'], $r['fiche_id'], $fiche($b)['statut']], 'contrôle reçu après le retour en SAV : pour le passage d\'avant');
    // Début de déploiement manqué quand le niveau était 1.
    $code = $num('C');
    $b    = $enSav($code);
    $r    = $debut($code, -60 * $jour)[1];
    Essais::egal([false, 'valide', 'valide'], [$r['applique'], $r['statut'], $fiche($b)['statut']], 'déploiement d\'avant le SAV : sans effet');
    // Un vieux contrôle ne change pas l'origine non plus.
    $groupe = (int) (new Group())->add(['name' => 'Atelier ' . $code, 'entities_id' => 0, 'is_recursive' => 1, 'is_assign' => 1]);
    Reglages::set(['tickets_groupes' => json_encode([$groupe])]);
    $code = $num('D');
    $a    = $controle($code, ['client.glpi_entite_id' => $client]);
    $valider($a['fiche_id']);
    $pc   = (int) (new Computer())->add(['name' => "PC $code", 'serial' => $code, 'entities_id' => $client]);
    (new Item_Ticket())->add(['tickets_id' => $ticket($client, ['_groups_id_assign' => $groupe]), 'itemtype' => 'Computer', 'items_id' => $pc]);
    $r = $controle($code, ['controle.termine_le' => $date(-3600), 'client.glpi_entite_id' => $client]);
    Essais::egal([false, 'neuf', 'valide', 'neuf'], [$r['applique'], $r['origine'], $r['statut'], $fiche($a['fiche_id'])['origine']], 'SAV ouvert et vieux contrôle : la validation du neuf reste');

    // Revenu sur un autre ticket d'atelier, l'ancien étant clos.
    $code = $num('E');
    $pc   = (int) (new Computer())->add(['name' => "PC $code", 'serial' => $code, 'entities_id' => $client]);
    $t1   = $ticket($client, ['_groups_id_assign' => $groupe]);
    (new Item_Ticket())->add(['tickets_id' => $t1, 'itemtype' => 'Computer', 'items_id' => $pc]);
    $login('technicien.a');
    $a = (int) $sav($code, $t1)['id'];
    $admin();
    $valider($a);
    $DB->update('glpi_tickets', ['status' => CommonITILObject::CLOSED], ['id' => $t1]);
    $t2 = $ticket($autre, ['_groups_id_assign' => $groupe]);
    (new Item_Ticket())->add(['tickets_id' => $t2, 'itemtype' => 'Computer', 'items_id' => $pc]);
    $r = $controle($code);
    Essais::egal([true, $t2, 'en_preparation', 'clos'], [$r['fiche_id'] > $a, (int) $fiche($r['fiche_id'])['tickets_id'], $r['statut'], $fiche($a)['statut']], 'nouveau ticket d\'atelier : nouvelle fiche, l\'ancienne est fermée');
    $login('technicien.a');
    $b = (int) $sav($code, $t2)['id'];
    $admin();
    Essais::egal([$r['fiche_id'], 1, 'a_verifier'], [$b, (int) $fiche($b)['socle_ok'], $fiche($b)['statut']], '… la liste du technicien retrouve ce contrôle');
    Reglages::set(['tickets_groupes' => '[]']);
};

$parties['dossier'] = static function () use ($controle, $num, $niveaux, $fiche, $valider, $date, $client, $autre, $actions, $point, $sortie, $DB, $prefix, $passages): void {
    $niveaux(4, 4);
    // Plus ancien que le dernier : sans effet, dit et noté.
    $code = $num('A');
    $id   = "dossier-$code";
    $a    = $controle($code, ['controle.id' => $id, 'client.glpi_entite_id' => $client, 'commande.reference' => 'BC-NEUF-' . $code, 'emis_le' => $date(-60), 'controle.termine_le' => $date(-600)]);
    $r    = $controle($code, ['controle.id' => $id, 'controle.nature' => 'dossier', 'client.glpi_entite_id' => $autre, 'commande.reference' => 'BC-VIEUX', 'emis_le' => $date(-300), 'controle.termine_le' => $date(-600)]);
    $f    = $fiche($a['fiche_id']);
    Essais::egal([200, false, $a['fiche_id'], 'BC-NEUF-' . $code, $client, true], [$r['http'], $r['applique'], $r['fiche_id'], $f['commande'], (int) $f['entities_id'], in_array('dossier', $actions($a['fiche_id']), true)], 'dossier plus ancien : 200, sans effet, noté');
    // Ses points ne comptent pas.
    $code = $num('B');
    $a    = $controle($code, ['controle.id' => "d-$code"]);
    $valider($a['fiche_id']);
    $r    = $controle($code, ['controle.id' => "d-$code", 'controle.nature' => 'dossier', 'controle.points' => [$point('a', 'defaut')], 'controle.resultat' => 'non_conforme', 'client.glpi_entite_id' => $client]);
    Essais::egal(['valide', 1], [$r['statut'], countElementsInTable($prefix . 'controles', ['fiches_id' => $a['fiche_id']])], 'dossier avec des points en défaut : ignorés, la validation reste');
    // Numéro corrigé ici : l'outil garde l'ancien.
    $code = $num('C');
    $a    = $controle($code, ['controle.id' => "n-$code"]);
    Moteur::changerNumero($a['fiche_id'], $code . 'X');
    $r    = $controle($code, ['controle.id' => "n-$code", 'controle.nature' => 'dossier', 'client.glpi_entite_id' => $client, 'controle.points' => [], 'controle.resultat' => null]);
    Essais::egal([$a['fiche_id'], $client, 0], [$r['fiche_id'], (int) $fiche($a['fiche_id'])['entities_id'], countElementsInTable($passages, ['code' => $code])], 'numéro corrigé dans GLPI : le dossier retrouve sa fiche');
    // Après le départ : dans l'historique de ce passage.
    $code = $num('D');
    $a    = $controle($code, ['controle.id' => "h-$code", 'controle.termine_le' => $date(-7200), 'emis_le' => $date(-7200), 'client.glpi_entite_id' => $client]);
    $sortie([$code], ['date' => $date(-3600)]);
    $avant = count($actions($a['fiche_id']));
    $controle($code, ['controle.id' => "h-$code", 'controle.nature' => 'dossier', 'client.glpi_entite_id' => $autre]);
    $controle($code, ['controle.nature' => 'correction']);
    $debut = (new ReflectionClass(Moteur::class))->getMethod('recevoirDeploiement')->invoke(null, $code, time() - 7000);
    Essais::egal([['dossier', 'controle_ancien', 'deploiement'], false, 'parti', $client], [array_slice($actions($a['fiche_id']), $avant), $debut['applique'], $fiche($a['fiche_id'])['statut'], (int) $fiche($a['fiche_id'])['entities_id']], 'PC parti : chaque message reste dans l\'historique, sans rien changer');
};

$parties['ordre2'] = static function () use ($controle, $num, $niveaux, $fiche, $valider, $date, $debut, $point, $client): void {
    $niveaux(4, 4);
    $code = $num('A');
    $a    = $controle($code, ['controle.termine_le' => $date(-7200), 'emis_le' => $date(-7200)]);
    $debut($code, -1800);
    $r = $controle($code, ['controle.termine_le' => $date(-3600), 'emis_le' => $date(-3600)]);
    Essais::egal([false, 'en_preparation'], [$r['applique'], $r['statut']], 'contrôle d\'avant la dernière réinstallation : sans effet');
    $r = $controle($code, ['controle.termine_le' => $date(-900), 'emis_le' => $date(-900)]);
    Essais::egal([true, 'a_verifier'], [$r['applique'], $r['statut']], 'contrôle d\'après : appliqué');
    // Même heure : le dernier arrivé compte.
    $at = $date(-600);
    $controle($code, ['controle.termine_le' => $at, 'emis_le' => $at, 'controle.points' => [$point('a', 'defaut')]]);
    $r  = $controle($code, ['controle.termine_le' => $at, 'emis_le' => $at]);
    Essais::egal([true, 'a_verifier'], [$r['applique'], $r['statut']], 'deux contrôles à la même heure : le second compte');
    $valider($a['fiche_id']);
    $debut($code, -300);
    Essais::egal('a_verifier', $controle($code)['statut'], 'validé, réinstallé, contrôlé : à vérifier de nouveau');
    // Type devenu vide.
    $r = $controle($code, ['equipement.type' => null]);
    Essais::egal('autre', $fiche($r['fiche_id'])['type_appareil'], 'type retiré : « autre »');
};

$parties['constructeur'] = static function () use ($controle, $num, $niveaux, $fiche, $etatApi, $point, $ticket, $sav, $login, $admin, $client, $debut, $DB, $prefix): void {
    $niveaux(4, 4);
    $r = $controle($num('A'), ['type_sortie' => 'envoi_constructeur', 'controle.resultat' => 'non_conforme', 'controle.points' => [$point('a', 'defaut')]]);
    $e = $etatApi($fiche($r['fiche_id'])['code']);
    Essais::egal(['en_preparation', true, 'non_concerne'], [$r['statut'], $e['autorise'], $e['motif']], 'envoi constructeur non conforme : en préparation, mais libre de partir');
    foreach (['rendu_en_etat', 'normal'] as $type) {
        $r = $controle($num('A'), ['type_sortie' => $type, 'controle.points' => [$point('a'), $point('b', 'non_applicable')]]);
        Essais::egal(['a_verifier', $type], [$r['statut'], $fiche($r['fiche_id'])['type_sortie']], "$type, un point non applicable : à vérifier");
    }
    // SAV revenu du constructeur sans départ noté : le contrôle « normal » de l'outil le remet dans le circuit.
    $code = $num('B');
    $login('technicien.a');
    $id = (int) $sav($code, $ticket($client), ['type_sortie' => 'envoi_constructeur', 'reponses' => []])['id'];
    $admin();
    Essais::egal('controle', $fiche($id)['statut'], 'SAV envoyé au constructeur : contrôlé, pas de validation');
    $DB->update($prefix . 'controles', ['controle_ts' => time() - 3600], ['fiches_id' => $id]);
    $debut($code);
    $r = $controle($code, ['controle.points' => [$point('a', 'defaut')]]);
    $e = $etatApi($code);
    Essais::egal([$id, 'normal', 'en_preparation', false], [$r['fiche_id'], $fiche($id)['type_sortie'], $r['statut'], $e['autorise']], 'revenu du constructeur, défaut : arrêté');
    $controle($code);
    Essais::egal('en_preparation', $fiche($id)['statut'], 'revenu, conforme : la liste du technicien reste à faire');
    $login('technicien.a');
    $sav($code, (int) $fiche($id)['tickets_id']);
    $admin();
    Essais::egal('a_verifier', $fiche($id)['statut'], '… puis à vérifier');
};

// ---- Lots : PC partis avant, revenus, ou qui changent de lot ----------------------------------------------------------------

$parties['lots2'] = static function () use ($controle, $num, $niveaux, $fiche, $client, $autre, $date, $valider, $DB, $prefix, $passages, $mails, $etatApi, $sortie, $compte): void {
    $niveaux(4, 4);
    $dossier = static fn(int $id, array $plus): array => $controle($fiche($id)['code'], $plus + ['controle.nature' => 'dossier', 'controle.id' => $fiche($id)['socle_controle'], 'controle.points' => [], 'controle.resultat' => null]);
    $lotDe   = static fn(int $id): array => Moteur::lot((int) $fiche($id)['plugin_controledepart_lots_id']);
    $tirages = static fn(int $lots_id): int => countElementsInTable($prefix . 'tirages', ['lots_id' => $lots_id]);
    $seul    = $mails('demande', static function () use ($controle, $num, $client): void { $controle($num('Z'), ['client.glpi_entite_id' => $client]); });
    Essais::vrai($seul > 0, 'une demande : un mail par responsable', $seul);

    // Client inconnu, un PC parti, puis le client arrive : un seul lot, et un code qui répond.
    $bc = 'BC' . $num('A');
    $in = ['commande.reference' => $bc, 'commande.quantite_prevue' => 3];
    $l  = array_map(static fn(int $i): int => $controle($num('A'), $in + ['emis_le' => $date(-60), 'controle.termine_le' => $date(-60)])['fiche_id'], [1, 2, 3]);
    $sortie([$fiche($l[0])['code']]);
    foreach ($l as $id) {
        $dossier($id, $in + ['client.glpi_entite_id' => $client]);
    }
    $valider($l[1]);
    $r = $etatApi($bc);
    Essais::egal([true, 'valide', 2, 2, 3], [$r['autorise'], $r['motif'], $r['total'], $r['valides'], count($r['fiches'])], 'client connu après un départ : le bon de commande répond');

    // Bon de commande scanné au départ avant l'arrivée de ses contrôles.
    $bc = 'BC' . $num('B');
    $sortie([$bc], ['date' => $date(-3600)]);
    $l  = array_map(static fn(int $i): int => $controle($num('B'), ['commande.reference' => $bc, 'commande.quantite_prevue' => 2, 'client.glpi_entite_id' => $client])['fiche_id'], [1, 2]);
    $valider($l[0]);
    Essais::egal([true, 'commande', 'valide'], [$etatApi($bc)['autorise'], $etatApi($bc)['reconnu_comme'], $etatApi($bc)['motif']], 'commande scannée avant ses contrôles : plus ambiguë ensuite');

    // Lot terminé, puis bon de commande ou client corrigé dans l'outil : une seule nouvelle demande.
    foreach (['bon de commande' => ['commande.reference' => 'BC' . $num('C')], 'client' => ['client.glpi_entite_id' => $autre]] as $what => $change) {
        $in = ['client.glpi_entite_id' => $client, 'commande.reference' => 'BC' . $num('C'), 'commande.quantite_prevue' => 10];
        $l  = array_map(static fn(int $i): int => $controle($num('C'), $in + ['emis_le' => $date(-60), 'controle.termine_le' => $date(-60)])['fiche_id'], [1, 2, 3]);
        $dossier($l[0], $in + ['commande.lot_termine' => true, 'emis_le' => $date(-30)]);
        Essais::egal([3, 1], [(int) $lotDe($l[0])['quantite'], $tirages((int) $lotDe($l[0])['id'])], "$what : lot terminé à 3, une demande");
        $n = $mails('demande', static function () use ($l, $dossier, $change, $in): void {
            foreach ($l as $id) {
                $dossier($id, $change + $in + ['commande.lot_termine' => true]);
            }
        });
        $lot = $lotDe($l[0]);
        Essais::egal([$seul, 1, 3, 1, 3], [$n, $tirages((int) $lot['id']), (int) $lot['quantite'], (int) $lot['termine'], countElementsInTable($passages, ['plugin_controledepart_lots_id' => $lot['id']])], "$what corrigé sur un lot terminé : une seule demande, pour les 3 PC");
    }

    // PC parti seul, revenu, refait dans le même lot : il compte une fois.
    $bc = 'BC' . $num('D');
    $in = ['commande.reference' => $bc, 'commande.quantite_prevue' => 3, 'client.glpi_entite_id' => $client];
    $a  = $controle($num('D'), $in + ['controle.termine_le' => $date(-7200), 'emis_le' => $date(-7200)])['fiche_id'];
    $b  = $controle($num('D'), $in)['fiche_id'];
    $sortie([$fiche($a)['code']], ['date' => $date(-3600)]);
    $a2 = $controle($fiche($a)['code'], $in)['fiche_id'];
    Essais::egal([true, null], [$a2 !== $a, $fiche($a2)['date_demande']], 'PC revenu dans son lot : 2 sur 3, la demande attend');
    $r = $etatApi($bc);
    Essais::egal([false, 'incomplet', 3], [$r['autorise'], $r['motif'], $r['total']], '… le lot n\'est pas complet');
    $c = $controle($num('D'), $in)['fiche_id'];
    Essais::vrai($fiche($c)['date_demande'] !== null && $fiche($a2)['date_demande'] !== null, '… le 3e PC arrive : la demande part');

    // PC parti avant l'arrivée de son contrôle.
    foreach ([4, 2] as $level) {
        $niveaux($level, $level);
        $bc   = 'BC' . $num('E');
        $in   = ['commande.reference' => $bc, 'commande.quantite_prevue' => 3, 'client.glpi_entite_id' => $client];
        $l    = array_map(static fn(int $i): int => $controle($num('E'), $in)['fiche_id'], [1, 2]);
        $code = $num('E');
        $sortie([$code], ['date' => $date(-3600)]);
        $r = $controle($code, $in + ['controle.termine_le' => $date(-7200)]);
        $f = $fiche($r['fiche_id']);
        Essais::egal(['parti', $bc, $client, $level === 2], [$f['statut'], $f['commande'], (int) $f['entities_id'], $r['applique']], "niveau $level, parti avant son contrôle : sa fiche est complétée");
        Essais::egal(1, countElementsInTable($prefix . 'sorties', ['code' => $code, 'fiches_id' => $f['id']]), "niveau $level : son départ reste unique");
        if ($level === 4) {
            Essais::vrai($fiche($l[0])['date_demande'] !== null, '… le lot est complet : la demande part');
        } else {
            Essais::egal([200, false, 'parti'], [$controle($code, $in + ['controle.id' => $f['socle_controle'], 'controle.nature' => 'dossier'])['http'], $etatApi($code)['autorise'], $fiche((int) $f['id'])['statut']], '… il n\'est plus montré comme présent');
        }
    }
    $niveaux(4, 4);

    // Lot sans client, fermé, réuni ensuite avec le vrai lot.
    $bc = 'BC' . $num('F');
    $in = ['commande.reference' => $bc, 'commande.quantite_prevue' => 10];
    $l  = array_map(static fn(int $i): int => $controle($num('F'), $in + ['client.glpi_entite_id' => $client, 'emis_le' => $date(-600), 'controle.termine_le' => $date(-600)])['fiche_id'], [1, 2, 3]);
    $d  = $controle($num('F'), $in + ['commande.lot_termine' => true])['fiche_id'];
    Moteur::completerClient((int) $fiche($d)['plugin_controledepart_lots_id'], $client);
    $lot = $lotDe($l[0]);
    Essais::egal([(int) $lot['id'], 4, 1, true], [(int) $fiche($d)['plugin_controledepart_lots_id'], (int) $lot['quantite'], (int) $lot['termine'], $fiche($l[0])['date_demande'] !== null], 'lots réunis : « Lot terminé » compte pour les 4 PC, la demande part');

    // Bon de commande ajouté à un PC déjà demandé seul.
    $a = $controle($num('G'), ['client.glpi_entite_id' => $client])['fiche_id'];
    Essais::vrai($fiche($a)['date_demande'] !== null, 'PC seul : demandé');
    $dossier($a, ['client.glpi_entite_id' => $client, 'commande.reference' => 'BC' . $num('G'), 'commande.quantite_prevue' => 10]);
    $f = $fiche($a);
    Essais::egal(['a_verifier', null, null], [$f['statut'], $f['date_demande'], $f['date_relance']], '… entré dans un lot incomplet : plus rien à rappeler');

    // Bon de commande dont tous les PC sont partis, ou fermés.
    foreach (['deja_parti', 'clos'] as $motif) {
        $bc = 'BC' . $num('H');
        $l  = array_map(static fn(int $i): int => $controle($num('H'), ['commande.reference' => $bc, 'commande.quantite_prevue' => 10, 'client.glpi_entite_id' => $client])['fiche_id'], [1, 2]);
        if ($motif === 'clos') {
            $DB->update($passages, ['statut' => 'clos', 'code_actif' => null, 'cloture_motif' => 'Essai'], ['id' => $l]);
        } else {
            $sortie(array_map(static fn(int $id): string => $fiche($id)['code'], $l));
        }
        $r = $etatApi($bc);
        Essais::egal([false, $motif, 4], [$r['autorise'], $r['motif'], $r['niveau']], "tous les PC « $motif » : le vrai niveau");
        if ($motif === 'deja_parti') {
            Essais::vrai(str_contains($r['message'], '8'), '… et le nombre encore attendu', $r['message']);
        }
        // Forcé quand même.
        $plus = ['forcage' => ['par' => 'Technicien A', 'motif' => 'Autre', 'precision' => '', 'date' => $date(), 'cause' => 'refus']];
        $n = $mails('non_controle', static function () use ($sortie, $compte, $bc, $plus, $motif): void {
            Essais::egal([201, true, 0, $motif === 'clos' ? 0 : 2, 2], $compte($sortie([$bc], $plus)), "« $motif », forcé : une alerte");
        });
        Essais::egal([true, 1], [$n > 0, countElementsInTable($prefix . 'sorties', ['code' => $bc, 'fiches_id' => 0])], '… un mail et une trace');
    }

    // Un PC en plus sur un lot terminé et validé.
    $in = ['client.glpi_entite_id' => $client, 'commande.reference' => 'BC' . $num('J'), 'commande.quantite_prevue' => 5];
    $l  = array_map(static fn(int $i): int => $controle($num('J'), $in + ['commande.lot_termine' => $i === 2])['fiche_id'], [1, 2]);
    $valider($l[0]);
    $l[] = $controle($num('J'), $in + ['commande.lot_termine' => true])['fiche_id'];
    Essais::egal(['valide', 'valide', 'a_verifier', true], [...array_map(static fn(int $id): string => $fiche($id)['statut'], $l), $fiche($l[2])['date_demande'] !== null], 'PC en plus sur un lot terminé : lui seul est à vérifier');

    // Lot terminé auquel il manque un PC : refermé un peu plus tard, la demande part.
    $in = ['client.glpi_entite_id' => $client, 'commande.reference' => 'BC' . $num('K'), 'commande.quantite_prevue' => 2];
    $l  = array_map(static fn(int $i): int => $controle($num('K'), $in)['fiche_id'], [1]);
    $DB->update($prefix . 'lots', ['termine' => 1], ['id' => $fiche($l[0])['plugin_controledepart_lots_id']]);
    Moteur::refermerLots(date('Y-m-d H:i:s', time() - 60));
    Essais::egal(null, $fiche($l[0])['date_demande'], 'lot terminé, changé à l\'instant : on attend');
    Moteur::refermerLots(date('Y-m-d H:i:s', time() + 60));
    Essais::egal([true, 1], [$fiche($l[0])['date_demande'] !== null, (int) Moteur::lot((int) $fiche($l[0])['plugin_controledepart_lots_id'])['quantite']], '… refermé au nombre de PC présents : la demande part');
};

// ---- Départs : refus passé outre, retards ------------------------------------------------------------------------------------

$parties['sorties2'] = static function () use ($controle, $num, $niveaux, $fiche, $valider, $sortie, $compte, $etatApi, $date, $debut, $client, $mails, $DB, $prefix, $passages, $actions): void {
    $niveaux(4, 4);
    $force = static fn(string $cause): array => ['forcage' => ['par' => 'Technicien A', 'motif' => 'Autre', 'precision' => 'Urgence', 'date' => $date(), 'cause' => $cause]];
    // Encore noté parti, il repart : écrit, et signalé si la personne a forcé.
    $code = $num('A');
    $a    = $controle($code, ['controle.termine_le' => $date(-86400 * 11), 'emis_le' => $date(-86400 * 11)])['fiche_id'];
    $sortie([$code], ['date' => $date(-86400 * 10)]);
    $n = $mails('non_controle', static function () use ($sortie, $compte, $code): void { Essais::egal([201, true, 0, 1, 0], $compte($sortie([$code])), 'PC déjà parti, scanné de nouveau : pas d\'alerte'); });
    Essais::egal(0, $n, '… pas de mail');
    $n = $mails('non_controle', static function () use ($sortie, $compte, $code, $force): void { Essais::egal([201, true, 0, 1, 1], $compte($sortie([$code], $force('refus'))), 'PC déjà parti, forcé : une alerte'); });
    $s = $DB->request(['FROM' => $prefix . 'sorties', 'WHERE' => ['code' => $code, 'fiches_id' => 0], 'ORDER' => 'id DESC'])->current();
    Essais::egal([true, 'refus', true], [$n > 0, json_decode((string) $s['forcage'], true)['cause'] ?? null, in_array('non_controle', $actions($a), true)], '… un mail, et le forçage est gardé');

    // Arrêté par « bl_different » : le même refus au départ.
    foreach (['sans forçage' => null, 'GLPI ne répondait pas' => 'glpi_indisponible'] as $what => $cause) {
        $code = $num('B');
        $a    = $controle($code)['fiche_id'];
        $valider($a);
        $bl = 'BL' . random_int(1000000, 9999999);
        PluginControledepartBon::rattacher([$a], $bl);
        PluginControledepartBon::verifier($a, $bl, "Bon $bl\nN° de série : 5CG9999XYZ");
        Essais::egal('bl_different', $etatApi($code)['motif'], 'bon d\'un autre PC : arrêté');
        Essais::egal([[201, true, 1, 0, 1], 1], [$compte($sortie([$code], $cause === null ? [] : $force($cause))), (int) $fiche($a)['depart_non_controle']], "… parti quand même ($what) : une alerte");
    }
    // Forcé alors que chaque PC est validé : la cause décide.
    foreach (['glpi_indisponible' => 0, 'refus' => 1] as $cause => $alertes) {
        $code = $num('C');
        $valider($controle($code)['fiche_id']);
        Essais::egal([201, true, 1, 0, $alertes], $compte($sortie([$code], $force($cause))), "PC validé, forcé, cause « $cause »");
    }

    // Reçu en retard : l'heure du départ décide.
    $code = $num('D');
    $a    = $controle($code, ['controle.termine_le' => $date(-7200), 'emis_le' => $date(-7200)])['fiche_id'];
    $DB->update($passages, ['date_controle' => date('Y-m-d H:i:s', time() - 7200)], ['id' => $a]);
    $valider($a);
    Essais::egal([[201, true, 1, 0, 1], 1], [$compte($sortie([$code], ['date' => $date(-3600)])), (int) $fiche($a)['depart_non_controle']], 'validé après son départ : une alerte');
    $code = $num('E');
    $a    = $controle($code, ['controle.termine_le' => $date(-7200), 'emis_le' => $date(-7200)])['fiche_id'];
    $valider($a);
    $debut($code, -1800);
    $n = $mails('non_controle', static function () use ($sortie, $compte, $code, $date): void { Essais::egal([201, true, 0, 0, 0], $compte($sortie([$code], ['date' => $date(-3600)])), 'départ d\'avant la réinstallation : tracé, sans alerte'); });
    Essais::egal([0, 'en_preparation'], [$n, $fiche($a)['statut']], '… la préparation en cours continue');
    $code = $num('E');
    $controle($code);
    Essais::egal([201, true, 1, 0, 1], $compte($sortie([$code], ['date' => $date(-300)])), 'moins de 10 minutes d\'écart entre deux horloges : le PC part');

    // Un envoi de six PC : un seul mail par responsable.
    $un   = $mails('non_controle', static function () use ($sortie, $controle, $num, $fiche): void { $sortie([$fiche($controle($num('F'))['fiche_id'])['code']]); });
    $code = array_map(static fn(int $i): string => $fiche($controle($num('F'), ['client.glpi_entite_id' => $client])['fiche_id'])['code'], range(1, 6));
    $n    = $mails('non_controle', static function () use ($sortie, $compte, $code, $num): void { Essais::egal([201, true, 8, 0, 8], $compte($sortie([...$code, $num('X'), $num('X')])), 'six PC pas validés et deux inconnus'); });
    Essais::egal($un, $n, '… un seul mail par responsable');

    // Période de transition.
    Reglages::set(['transition_fin' => date('Y-m-d')]);
    $code = $num('T');
    Essais::egal([201, true, 1, 0, 0], $compte($sortie([$code])), 'inconnu pendant la transition : enregistré, sans alerte');
    Essais::egal(1, (int) $DB->request(['FROM' => $passages, 'WHERE' => ['code' => $code]])->current()['aurait_bloque'], '… compté « aurait été bloqué »');
    Reglages::set(['transition_fin' => '']);
};

// ---- Lots corrigés par l'outil, un PC à la fois -------------------------------------------------------------------------------

$parties['lots3'] = static function () use ($controle, $num, $niveaux, $fiche, $client, $autre, $date, $valider, $login, $admin, $DB, $prefix, $passages, $mails, $etatApi, $sortie, $point): void {
    $niveaux(4, 4);
    $dossier = static fn(int $id, array $plus): array => $controle($fiche($id)['code'], $plus + ['controle.nature' => 'dossier', 'controle.id' => $fiche($id)['socle_controle'], 'controle.points' => [], 'controle.resultat' => null]);
    $lotDe   = static fn(int $id): array => Moteur::lot((int) $fiche($id)['plugin_controledepart_lots_id']);
    $compte  = static function (int $id) use ($lotDe, $DB, $prefix): array {
        $lot = $lotDe($id);
        return [(int) $lot['quantite'], count(Moteur::fichesDuLot((int) $lot['id'])), countElementsInTable($prefix . 'tirages', ['lots_id' => $lot['id']])];
    };
    $seul  = $mails('demande', static function () use ($controle, $num, $client): void { $controle($num('Z'), ['client.glpi_entite_id' => $client]); });
    $tard  = date('Y-m-d H:i:s', time() + 60);
    $avant = ['emis_le' => $date(-60), 'controle.termine_le' => $date(-60)];

    // En défaut, puis envoyé chez le constructeur : le lot est complet.
    $in  = ['client.glpi_entite_id' => $client, 'commande.reference' => 'BC' . $num('A'), 'commande.quantite_prevue' => 2];
    $bad = ['controle.points' => [$point('a', 'defaut')]];
    $a   = $controle($num('A'), $in)['fiche_id'];
    $b   = $controle($num('A'), $bad + $in + $avant)['fiche_id'];
    Essais::egal(null, $fiche($a)['date_demande'], 'un PC en défaut : la demande attend');
    $controle($fiche($b)['code'], ['type_sortie' => 'envoi_constructeur'] + $bad + $in);
    Essais::egal(['en_preparation', true], [$fiche($b)['statut'], $fiche($a)['date_demande'] !== null], '… il part chez le constructeur : la demande part pour l\'autre');

    // Lot terminé dont un seul PC change de bon de commande.
    $in = ['client.glpi_entite_id' => $client, 'commande.reference' => 'BC' . $num('B'), 'commande.lot_termine' => false];
    $l  = array_map(static fn(int $i): int => $controle($num('B'), $in + $avant)['fiche_id'], [1, 2, 3]);
    $dossier($l[0], ['commande.lot_termine' => true, 'emis_le' => $date(-30)] + $in);
    $bc = 'BC' . $num('B');
    $dossier($l[2], ['commande.reference' => $bc, 'commande.lot_termine' => true] + $in);
    Essais::egal([2, 2, 1], $compte($l[0]), 'un PC change de bon : l\'ancien lot en attend un de moins');
    Moteur::refermerLots(date('Y-m-d H:i:s', time() - 60));
    Essais::egal(null, $fiche($l[2])['date_demande'], '… le nouveau lot attend d\'abord ceux qui pourraient suivre');
    Moteur::refermerLots($tard);
    Essais::egal([1, 1, 1], $compte($l[2]), '… personne ne suit : il se referme sur lui, et la demande part');
    $valider($l[2]);
    Essais::egal([true, 'valide'], [$etatApi($bc)['autorise'], $etatApi($bc)['motif']], '… son bon de commande répond');
    // Même chose, mais un responsable n'attend pas.
    $bc = 'BC' . $num('B');
    $dossier($l[1], ['commande.reference' => $bc, 'commande.lot_termine' => true] + $in);
    $login('responsable.a');
    Moteur::verifierMaintenant((int) $lotDe($l[1])['id']);
    $admin();
    $valider($l[1]);
    Essais::egal([[1, 1, 1], true], [$compte($l[1]), $etatApi($bc)['autorise']], '« Vérifier ceux qui sont là » : le lot terminé n\'attend plus les autres');

    // Lot fait à la main : un bon de commande ajouté à un seul PC ne reprend pas son compte.
    $l = array_map(static fn(int $i): int => $controle($num('C'), ['client.glpi_entite_id' => $client] + $avant)['fiche_id'], [1, 2, 3]);
    Moteur::regrouper($l, 'Lot à la main');
    $dossier($l[0], ['client.glpi_entite_id' => $client, 'commande.reference' => 'BC' . $num('C')]);
    $lot = $lotDe($l[0]);
    Essais::egal([null, 0], [$lot['quantite'], (int) $lot['termine']], 'PC d\'un lot fait à la main : son bon de commande n\'en reprend pas la quantité');

    // Lot terminé ici, puis bon corrigé dans l'outil : il reste terminé.
    $in = ['client.glpi_entite_id' => $client, 'commande.reference' => 'BC' . $num('D'), 'commande.quantite_prevue' => 10];
    $l  = array_map(static fn(int $i): int => $controle($num('D'), $in + $avant)['fiche_id'], [1, 2, 3]);
    Moteur::terminerLot((int) $lotDe($l[0])['id']);
    $bc = 'BC' . $num('D');
    $n  = $mails('demande', static function () use ($l, $dossier, $in, $bc): void {
        foreach ($l as $id) {
            $dossier($id, ['commande.reference' => $bc] + $in);
        }
    });
    Essais::egal([$seul, [3, 3, 1]], [$n, $compte($l[0])], 'lot terminé dans GLPI, bon corrigé dans l\'outil : toujours 3 PC, une demande');

    // Lot sans client : seuls les PC partis du même bon suivent.
    $in = ['commande.reference' => 'BC' . $num('E'), 'commande.quantite_prevue' => 3];
    $l  = array_map(static fn(int $i): int => $controle($num('E'), $in + ['emis_le' => $date(-3600), 'controle.termine_le' => $date(-3600)])['fiche_id'], [1, 2, 3]);
    $sortie([$fiche($l[0])['code']], ['date' => $date(-1800)]);
    $dossier($l[2], ['client.glpi_entite_id' => $autre, 'commande.reference' => 'BC' . $num('E'), 'commande.quantite_prevue' => 1]);
    Essais::egal([0, $in['commande.reference'], (int) $fiche($l[1])['plugin_controledepart_lots_id']],
        [(int) $fiche($l[0])['client_connu'], $fiche($l[0])['commande'], (int) $fiche($l[0])['plugin_controledepart_lots_id']], 'client et bon corrigés pour un PC : celui déjà parti garde les siens');
    $controle($num('E'), $in);
    Essais::vrai($fiche($l[1])['date_demande'] !== null, '… son lot se complète, la demande part');

    // PC revenu, ou sorti du lot, puis bon corrigé PC par PC : le compte de l'outil reste.
    foreach (['revenu', 'sorti du lot'] as $what) {
        foreach ([[0, 1, 2], [2, 1, 0]] as $i => $order) {
            $in = ['client.glpi_entite_id' => $client, 'commande.reference' => 'BC' . $num('F'), 'commande.quantite_prevue' => 4];
            $l  = array_map(static fn(int $i): int => $controle($num('F'), $in + ['emis_le' => $date(-7200), 'controle.termine_le' => $date(-7200)])['fiche_id'], [1, 2, 3]);
            if ($what === 'revenu') {
                $sortie([$fiche($l[0])['code']], ['date' => $date(-3600)]);
                $l[0] = $controle($fiche($l[0])['code'], $in + $avant)['fiche_id'];
            } else {
                $login('responsable.a');
                Moteur::sortirDuLot($l[0]);
                $admin();
                Essais::egal(3, (int) $lotDe($l[1])['quantite'], 'PC sorti du lot : un de moins');
            }
            foreach ($order as $n) {
                $dossier($l[$n], ['commande.reference' => $in['commande.reference'] . 'X'] + $in);
            }
            Essais::egal([[4, 3, 0], null], [$compte($l[1]), $fiche($l[1])['date_demande']], "PC $what, bon corrigé, ordre $i : 3 PC sur 4, la demande attend");
        }
    }
    // Un PC déjà parti reste dans l'ancien lot : le nouveau ne l'attend pas.
    $in = ['client.glpi_entite_id' => $client, 'commande.reference' => 'BC' . $num('G'), 'commande.quantite_prevue' => 3];
    $l  = array_map(static fn(int $i): int => $controle($num('G'), $in + $avant)['fiche_id'], [1, 2, 3]);
    $valider($l[0]);
    $sortie([$fiche($l[0])['code']]);
    $bc = 'BC' . $num('G');
    foreach ($l as $id) {
        $dossier($id, ['commande.reference' => $bc] + $in);
    }
    $r = $etatApi($bc);
    Essais::egal([[2, 2], true, 2], [array_slice($compte($l[1]), 0, 2), $r['autorise'], $r['total']], 'bon corrigé après un départ : les 2 PC restants peuvent partir');

    // PC revenu, puis sorti, fermé ou passé en SAV : son premier départ compte encore, le lot attend toujours l'autre.
    foreach (['sorti', 'fermé'] as $what) {
        $in = ['client.glpi_entite_id' => $client, 'commande.reference' => 'BC' . $num('H'), 'commande.quantite_prevue' => 3];
        $l  = array_map(static fn(int $i): int => $controle($num('H'), $in + ['emis_le' => $date(-7200), 'controle.termine_le' => $date(-7200)])['fiche_id'], [1, 2]);
        $sortie([$fiche($l[0])['code']], ['date' => $date(-3600)]);
        $a2 = $controle($fiche($l[0])['code'], $in)['fiche_id'];
        $login('responsable.a');
        $what === 'sorti' ? Moteur::sortirDuLot($a2) : Moteur::clore($a2, 'Essai');
        $admin();
        Essais::egal([[3, 2, 0], null], [$compte($l[1]), $fiche($l[1])['date_demande']], "PC revenu puis $what : le lot attend toujours le troisième");
        $controle($num('H'), $in);
        Essais::vrai($fiche($l[1])['date_demande'] !== null, '… il arrive : la demande part');
    }

    // Client corrigé et « Lot terminé » dans le même envoi ; ou vrai lot déjà ouvert : une seule demande.
    foreach (['client et fin de lot ensemble', 'vrai lot déjà ouvert'] as $what) {
        $bc = 'BC' . $num('I');
        $in = ['commande.reference' => $bc, 'commande.quantite_prevue' => 10];
        if ($what === 'vrai lot déjà ouvert') {
            $x = $controle($num('I'), $in + ['client.glpi_entite_id' => $client, 'emis_le' => $date(-7200), 'controle.termine_le' => $date(-7200)])['fiche_id'];
            $l = array_map(static fn(int $i): int => $controle($num('I'), $in + $avant)['fiche_id'], [1, 2, 3]);
            $dossier($l[0], ['commande.lot_termine' => true, 'emis_le' => $date(-30)] + $in);
        } else {
            $l = array_map(static fn(int $i): int => $controle($num('I'), $in + $avant + ['client.glpi_entite_id' => $autre])['fiche_id'], [1, 2, 3]);
        }
        $total = $what === 'vrai lot déjà ouvert' ? 4 : 3;
        $n = $mails('demande', static function () use ($l, $dossier, $in, $client): void {
            foreach ($l as $id) {
                $dossier($id, ['client.glpi_entite_id' => $client, 'commande.lot_termine' => true] + $in);
            }
        });
        Essais::egal([$seul, [$total, $total, 1]], [$n, $compte($l[0])], "$what : une seule demande, pour $total PC");
    }
};

// ---- Bons et tickets : quel PC part vraiment ? -----------------------------------------------------------------------------------

$parties['bons2'] = static function () use ($controle, $num, $niveaux, $fiche, $valider, $etatApi, $sortie, $compte, $mails, $bonGestion, $client, $autre, $ticket, $sav, $login, $admin, $date, $DB, $prefix, $passages, $actions, $suite): void {
    $niveaux(4, 4);
    $pret = static function (?int $entity = null) use ($controle, $num, $valider, $client, $fiche): array {
        $id = $controle($num('K'), ['client.glpi_entite_id' => $entity ?? $client])['fiche_id'];
        $valider($id);
        return $fiche($id);
    };
    $rate = ['forcage' => ['par' => 'Technicien A', 'motif' => 'Autre', 'precision' => '', 'date' => $date(), 'cause' => 'glpi_indisponible']];

    // Validé d'office : à l'heure de son contrôle, même reçu après le départ.
    $boss = (int) $DB->request(['FROM' => 'glpi_users', 'WHERE' => ['name' => 'responsable.a']])->current()['id'];
    $code = $num('O');
    $DB->updateOrInsert($prefix . 'correspondances', ['users_id' => $boss, 'confirme' => 1, 'nom' => 'Responsable A'], ['identifiant' => mb_strtolower("resp.$suite")]);
    $r = $controle($code, ['controle.termine_le' => $date(-4 * 3600), 'emis_le' => $date(-4 * 3600), 'technicien.identifiant' => "resp.$suite", 'technicien.nom' => 'Responsable A']);
    Essais::egal(['valide', 1], [$r['statut'], (int) $fiche($r['fiche_id'])['auto_valide']], 'responsable qui prépare son PC : validé d\'office');
    $n = $mails('non_controle', static function () use ($sortie, $compte, $code, $date, $rate): void { Essais::egal([201, true, 1, 0, 0], $compte($sortie([$code], ['date' => $date(-3 * 3600)] + $rate)), '… contrôle et départ reçus en retard : pas d\'alerte'); });
    Essais::egal([0, 0], [$n, (int) $fiche($r['fiche_id'])['depart_non_controle']], '… ni mail');

    // Même bon de commande chez deux clients, tous partis, forcé malgré le refus.
    $bc = 'BC' . $num('O');
    $l  = array_map(static fn(int $e): int => $controle($num('O'), ['client.glpi_entite_id' => $e, 'commande.reference' => $bc, 'commande.quantite_prevue' => 1])['fiche_id'], [$client, $autre]);
    array_map($valider, $l);
    $sortie(array_map(static fn(int $id): string => $fiche($id)['code'], $l));
    Essais::egal('ambigu', $etatApi($bc)['motif'], 'même bon chez deux clients : ambigu');
    Essais::egal([201, true, 0, 0, 0], $compte($sortie([$bc])), '… tous partis, scanné : une simple trace');
    $n = $mails('non_controle', static function () use ($sortie, $compte, $bc, $rate): void { Essais::egal([201, true, 0, 0, 2], $compte($sortie([$bc], array_replace_recursive($rate, ['forcage' => ['cause' => 'refus']]))), '… forcé : une alerte pour chacun'); });
    Essais::vrai($n > 0 && in_array('non_controle', $actions($l[0]), true), '… un mail, et une trace sur la fiche');

    if (!is_callable(['PluginGestionDepart', 'parNumero'])) {
        dire('bons2 : plugin Gestion absent, le reste est passé.');
        return;
    }
    // Le bon d'un PC jamais contrôlé, scanné avec un PC en règle et son bon.
    foreach (['même client' => $client, 'autre client' => $autre] as $what => $entity) {
        $f  = $pret();
        $bl = $bonGestion($entity, '5CG' . random_int(1000000, 9999999));
        $n  = $mails('non_controle', static function () use ($sortie, $compte, $f, $bl, $bonGestion, $client, $what): void {
            Essais::egal([201, true, 2, 0, 1], $compte($sortie([$f['code'], $bonGestion($client, $f['code']), $bl])), "bon d'un PC inconnu ($what) avec un PC en règle : une alerte");
        });
        $new = $DB->request(['FROM' => $passages, 'WHERE' => ['numero_brut' => $bl]])->current();
        Essais::egal([true, $entity, 0], [$n > 0, (int) ($new['entities_id'] ?? -1), (int) $fiche((int) $f['id'])['depart_non_controle']], '… sur une fiche au client de ce bon, pas sur le PC en règle');
    }
    // Deux bons sans PC connu, de deux clients.
    $l = [$bonGestion($client, null), $bonGestion($autre, null)];
    Essais::egal([201, true, 2, 0, 2], $compte($sortie($l)), 'deux bons sans PC connu : deux départs, deux alertes');
    Essais::egal(2, countElementsInTable($passages, ['numero_brut' => $l]), '… une fiche chacun');
    // Bon du parent, PC d'un site : le même client.
    $site = (int) (new Entity())->add(['name' => 'Site ' . $num('K'), 'entities_id' => $client]);
    $admin();
    $f = $pret($site);
    Essais::egal([201, true, 1, 0, 0], $compte($sortie([$f['code'], $bonGestion($client, null)])), 'PC d\'un site, bon illisible au nom du client : un seul départ');
    // Deux PC et leurs bons, dont un illisible.
    [$f, $g] = [$pret(), $pret($autre)];
    Essais::egal([201, true, 2, 0, 0], $compte($sortie([$f['code'], $g['code'], $bonGestion($client, $f['code']), $bonGestion($autre, null)])), 'deux PC, deux bons, dont un illisible : pas d\'alerte');
    [$f, $g] = [$pret(), $pret()];
    Essais::egal([201, true, 2, 0, 1], $compte($sortie([$f['code'], $g['code'], $bonGestion($client, $f['code'])])), 'deux PC, un seul bon : une alerte pour l\'autre');

    // Ticket de SAV à deux PC.
    $deux = static function () use ($ticket, $client, $sav, $num, $login, $admin, $valider, $fiche): array {
        $t = $ticket($client);
        $login('technicien.a');
        $ids = array_map(static fn(int $i): int => (int) $sav($num('K'), $t)['id'], [1, 2]);
        $admin();
        array_map($valider, $ids);
        return [$t, $fiche($ids[0]), $fiche($ids[1])];
    };
    [$t, $f, $g] = $deux();
    $bl = $bonGestion($client, null, $t);
    Essais::egal([201, true, 1, 0, 0], $compte($sortie([$f['code'], $bl])), 'ticket à deux PC, un PC et le bon illisible : lui seul part');
    Essais::egal(['valide', 1], [$fiche((int) $g['id'])['statut'], countElementsInTable($prefix . 'bons', ['fiches_id' => $f['id'], 'numero' => $bl])], '… l\'autre reste, et le bon est rattaché au premier');
    Essais::egal([[201, true, 0, 1, 0], 'valide'], [$compte($sortie([$bl])), $fiche((int) $g['id'])['statut']], '… le même bon scanné pour un second colis : déjà parti');
    [$t, $f, $g] = $deux();
    Essais::egal([201, true, 2, 0, 0], $compte($sortie([$bonGestion($client, null, $t)])), 'le bon illisible du ticket, scanné seul : les deux partent');
    // Bon lisible.
    [$t, $f, $g] = $deux();
    $bl = $bonGestion($client, $f['code'], $t);
    Essais::egal([201, true, 1, 0, 0], $compte($sortie([$bl])), 'bon lisible d\'un des deux : lui seul part');
    $n = $mails('non_controle', static function () use ($sortie, $compte, $bl): void { Essais::egal([201, true, 0, 1, 0], $compte($sortie([$bl])), '… second colis : déjà parti'); });
    Essais::egal([0, 'valide', 'deja_parti'], [$n, $fiche((int) $g['id'])['statut'], $etatApi($bl)['motif']], '… sans mail, et l\'autre reste');
    // Un PC du ticket est parti ; un autre bon du ticket porte un numéro jamais contrôlé.
    $t = $ticket($client);
    $login('technicien.a');
    $id = (int) $sav($num('K'), $t)['id'];
    $admin();
    $valider($id);
    $sortie([$fiche($id)['code']]);
    $bl = $bonGestion($client, '5CG' . random_int(1000000, 9999999), $t);
    Essais::egal([false, 'inconnu'], [$etatApi($bl)['autorise'], $etatApi($bl)['motif']], 'bon du ticket au numéro d\'un PC jamais contrôlé : inconnu');
    Essais::egal([201, true, 1, 0, 1], $compte($sortie([$bl], $rate)), '… parti quand même : enregistré, avec une alerte');
};

// ---- PC qui revient : quel passage ? ------------------------------------------------------------------------------------------------

$parties['passages2'] = static function () use ($controle, $num, $niveaux, $fiche, $valider, $sortie, $debut, $date, $client, $ticket, $sav, $login, $admin, $actions, $point, $etatApi, $DB, $prefix, $passages): void {
    $jour   = 86400;
    $niveaux(4, 4);
    $groupe = (int) (new Group())->add(['name' => 'Atelier ' . $num('P'), 'entities_id' => 0, 'is_recursive' => 1, 'is_assign' => 1]);
    $liste  = static function (string $code, int $t) use ($sav, $login, $admin): int {
        $login('technicien.a');
        $id = (int) $sav($code, $t)['id'];
        $admin();
        return $id;
    };
    $heure  = static fn(int $ts): string => date('Y-m-d H:i:s', time() + $ts);
    // Ticket daté, avec le PC associé si $code est donné. $fini : résolu à cette heure.
    $dater  = static function (int $t, int $ouvert, ?int $fini = null) use ($DB, $heure): void {
        $DB->update('glpi_tickets', ['date' => $heure($ouvert)] + ($fini === null ? [] : ['status' => CommonITILObject::CLOSED, 'solvedate' => $heure($fini), 'closedate' => $heure($fini)]), ['id' => $t]);
    };
    $reculer = static function (int $id, int $ts) use ($DB, $prefix, $passages, $heure): void {
        $DB->update($prefix . 'controles', ['controle_ts' => time() + $ts, 'date_controle' => $heure($ts)], ['fiches_id' => $id]);
        $DB->update($passages, ['date_controle' => $heure($ts), 'date_creation' => $heure($ts)], ['id' => $id]);
    };
    $lier = static function (string $code, int ...$tickets) use ($client): void {
        $pc = (int) (new Computer())->add(['name' => "PC $code", 'serial' => $code, 'entities_id' => $client]);
        foreach ($tickets as $t) {
            (new Item_Ticket())->add(['tickets_id' => $t, 'itemtype' => 'Computer', 'items_id' => $pc]);
        }
    };
    $atelier = static fn(): int => $ticket($client, ['_groups_id_assign' => $groupe]);

    // L'outil contrôle, ou réinstalle, un PC revenu ; le rapport de son nouveau ticket vient ensuite.
    foreach (['vide', 'rempli'] as $regle) {
        Reglages::set(['tickets_groupes' => $regle === 'vide' ? '[]' : json_encode([$groupe])]);
        foreach (['contrôle', 'réinstallation'] as $what) {
            $code = $num('P');
            $t1   = $atelier();
            $a    = $liste($code, $t1);
            $valider($a);
            $reculer($a, -10 * $jour);
            $dater($t1, -11 * $jour, -9 * $jour);
            $what === 'contrôle' ? $controle($code, ['controle.points' => [$point('a', 'defaut')]]) : $debut($code);
            $b = $liste($code, $atelier());
            $f = $fiche($b);
            Essais::egal(['clos', 'en_preparation', $what === 'contrôle' ? 0 : null, (int) ($what !== 'contrôle')], [$fiche($a)['statut'], $f['statut'], $f['socle_ok'] === null ? null : (int) $f['socle_ok'], (int) $f['socle_attendu']],
                "réglage $regle, $what puis rapport du nouveau ticket : la nouvelle fiche en tient compte");
            Essais::egal(false, $etatApi($code)['autorise'], '… le PC est arrêté');
            $r = $controle($code);
            Essais::egal([$b, 'a_verifier'], [$r['fiche_id'], $r['statut']], '… un contrôle conforme le remet dans le circuit');
        }
    }
    Reglages::set(['tickets_groupes' => json_encode([$groupe])]);

    // Contrôlé, puis parti, avant l'ouverture de son ticket ; tout arrive en retard.
    $niveaux(2, 2, [$client => ['neuf' => 4, 'sav' => 4]]);
    $code = $num('P');
    $sortie([$code], ['date' => $date(-9 * $jour)]);
    $t = $atelier();
    $lier($code, $t);
    $r = $controle($code, ['client.glpi_entite_id' => $client, 'controle.termine_le' => $date(-10 * $jour), 'emis_le' => $date(-10 * $jour)]);
    Essais::egal(['neuf', 'parti', 0, 4], [$r['origine'], $r['statut'], (int) $fiche($r['fiche_id'])['tickets_id'], PluginControledepartTicket::reponseAttendue($t)], 'contrôlé et parti avant son ticket : un neuf, et le ticket attend toujours son contrôle');
    $niveaux(4, 4);

    // Contrôle plus ancien que la liste du ticket d'avant.
    foreach (['ok', 'defaut'] as $answer) {
        $code = $num('P');
        [$t1, $t2] = [$atelier(), $atelier()];
        $lier($code, $t1, $t2);
        $dater($t2, -3600);
        $a = $liste($code, $t1);
        $valider($a);
        $reculer($a, -10 * $jour);
        $dater($t1, -11 * $jour, -9 * $jour);
        $b = $liste($code, $t2);
        $valider($b);
        $r = $controle($code, ['controle.termine_le' => $date(-10 * $jour - 1800), 'emis_le' => $date(-10 * $jour - 1800), 'controle.points' => [$point('a', $answer)]]);
        Essais::egal([false, $a, 'valide'], [$r['applique'], $r['fiche_id'], $fiche($b)['statut']], "contrôle ($answer) d'avant la liste de l'ancien ticket : le SAV en cours reste validé");
    }

    // T0, plus ancien que T1, est encore ouvert : un contrôle fait pendant T1 est à T1.
    $code = $num('P');
    [$t0, $t1] = [$atelier(), $atelier()];
    $lier($code, $t1);
    $a = $liste($code, $t1);
    $reculer($a, -$jour);
    $dater($t0, -30 * $jour);
    $dater($t1, -2 * $jour, -600);
    $lier($code, $t0);
    $r = $controle($code, ['controle.termine_le' => $date(-3600), 'emis_le' => $date(-3600)]);
    Essais::egal([$a, $t1], [$r['fiche_id'], (int) $fiche($r['fiche_id'])['tickets_id']], 'contrôle fait pendant T1, reçu après sa clôture : il reste à T1');
    $r = $controle($code);
    Essais::egal($a, $r['fiche_id'], '… un ticket plus ancien n\'est pas un nouveau passage');

    // T1 fini, T2 ouvert : un contrôle fait pendant T1 ne compte pas pour T2.
    $code = $num('P');
    [$t1, $t2] = [$atelier(), $atelier()];
    $lier($code, $t1, $t2);
    $dater($t2, -3600);
    $a = $liste($code, $t1);
    $valider($a);
    $reculer($a, -10 * $jour);
    $dater($t1, -11 * $jour, -9 * $jour);
    $r = $controle($code, ['controle.termine_le' => $date(-10 * $jour + 1800), 'emis_le' => $date(-10 * $jour + 1800), 'controle.points' => [$point('a', 'defaut')]]);
    $b = $liste($code, $t2);
    Essais::egal([$a, 'a_verifier'], [$r['fiche_id'], $fiche($b)['statut']], 'contrôle fait pendant T1, reçu pendant T2 : il ne compte pas pour T2');

    // Réinstallation commencée avant la liste de T2, reçue après elle.
    $code = $num('P');
    [$t1, $t2] = [$atelier(), $atelier()];
    $lier($code, $t1, $t2);
    $dater($t2, -3600);
    $a = $liste($code, $t1);
    $valider($a);
    $reculer($a, -10 * $jour);
    $dater($t1, -11 * $jour, -9 * $jour);
    $b = $liste($code, $t2);
    $r = $debut($code, -1800)[1];
    Essais::egal([true, 'en_preparation', 1], [$r['applique'], $fiche($b)['statut'], (int) $fiche($b)['socle_attendu']], 'réinstallation d\'avant la liste, reçue après : le contrôle de l\'outil est attendu');
    Reglages::set(['tickets_groupes' => '[]']);

    // « Lot terminé » porté par un message d'un PC déjà parti.
    foreach (['nouveau', 'correction'] as $nature) {
        $in = ['client.glpi_entite_id' => $client, 'commande.reference' => 'BC' . $num('Q')];
        $l  = array_map(static fn(int $i): int => $controle($num('Q'), $in + ['controle.termine_le' => $date(-7200), 'emis_le' => $date(-7200)])['fiche_id'], [1, 2]);
        $sortie([$fiche($l[0])['code']], ['date' => $date(-1800)]);
        $r = $controle($fiche($l[0])['code'], $in + ['controle.nature' => $nature, 'controle.termine_le' => $date(-3600), 'commande.lot_termine' => true]);
        $lot = Moteur::lot((int) $fiche($l[1])['plugin_controledepart_lots_id']);
        Essais::egal([false, 'parti', 2, 1, true], [$r['applique'], $r['statut'], (int) $lot['quantite'], (int) $lot['termine'], $fiche($l[1])['date_demande'] !== null], "« Lot terminé » avec un $nature d'avant le départ : le lot se ferme");
    }

    // Numéro corrigé ici, contrôle renvoyé à l'identique sous l'ancien.
    $code = $num('Q');
    $in   = ['controle.id' => "n-$code", 'controle.termine_le' => $date(-60), 'commande.reference' => 'BC' . $code, 'commande.quantite_prevue' => 2, 'client.glpi_entite_id' => $client];
    $a    = $controle($code, $in)['fiche_id'];
    Moteur::changerNumero($a, $code . 'X');
    $r    = $controle($code, $in);
    Essais::egal([$a, 0], [$r['fiche_id'], countElementsInTable($passages, ['code' => $code])], 'numéro corrigé, même contrôle renvoyé : pas de seconde fiche');
    $r    = $controle($code, ['controle.termine_le' => $date()] + $in);
    Essais::vrai($r['fiche_id'] !== $a, '… un vrai nouveau contrôle de l\'ancien numéro, lui, ouvre sa fiche');
};

// ---- Longueurs, écrans ---------------------------------------------------------------------------------------------------------

$parties['longueurs'] = static function () use ($controle, $envoi, $message, $erreur, $num, $niveaux, $point, $fiche, $DB, $prefix): void {
    $niveaux(4, 4);
    foreach ([[34, 'é'], [100, 'a']] as [$n, $letter]) {
        $points = array_map(static fn(int $i): array => $point("p$i", 'defaut', true, ['libelle' => str_repeat('L', 255), 'commentaire' => str_repeat($letter, 1000)]), range(1, $n));
        $r = $controle($num('A'), ['controle.resultat' => 'non_conforme', 'controle.points' => $points]);
        Essais::egal([201, 'en_preparation'], [$r['http'], $r['statut']], "$n défauts de 1 000 caractères");
        $c = $DB->request(['FROM' => $prefix . 'controles', 'WHERE' => ['fiches_id' => $r['fiche_id']]])->current();
        Essais::egal([$n, 1000], [countElementsInTable($prefix . 'reponses', ['controles_id' => $c['id']]), mb_strlen($DB->request(['FROM' => $prefix . 'reponses', 'WHERE' => ['controles_id' => $c['id']]])->current()['commentaire'])], '… gardés en entier');
    }
    // Une lettre qui en devient deux une fois en majuscules.
    $erreur($envoi($message(str_repeat('A1', 63) . 'Bß')), 422, 'champ_invalide', 'numéro trop long une fois en majuscules', 'equipement.numero_serie');
    $erreur($envoi($message($num('A'), ['commande.reference' => str_repeat('a', 63) . 'ß'])), 422, 'champ_invalide', 'bon de commande trop long une fois en majuscules', 'commande.reference');
    foreach ([6, 40] as $n) {
        $code = str_pad('S-' . random_int(1000, 9999), $n, 'K');
        Essais::egal($code, $fiche($controle($code, ['equipement.numero_interne' => true])['fiche_id'])['code'], "numéro interne de $n caractères");
    }
    $erreur($envoi($message('S-7K2', ['equipement.numero_interne' => true])), 422, 'numero_invalide', 'numéro interne de 5 caractères', 'equipement.numero_serie');
};

$parties['proposer'] = static function () use ($controle, $num, $niveaux, $fiche, $suite, $admin, $login, $date, $point, $ticket, $sav, $client): void {
    $niveaux(4, 4);
    $entite = static fn(string $name, int $parent = 0, array $more = []): int => (int) (new Entity())->add($more + ['name' => $name, 'entities_id' => $parent]);
    $ville  = $entite("Mairie de la Ville $suite");
    $entite("Ville $suite");
    $entite("$suite Services");
    $groupes = [$entite("Groupe Alpha $suite"), $entite("Groupe Beta $suite")];
    $agences = [$entite("Agence Nord $suite", $groupes[0]), $entite("Agence Nord $suite", $groupes[1])];
    $garage  = $entite("000777 $suite", 0, ['comment' => "<p>Garage du Lac $suite</p>"]);
    $admin();
    Essais::egal($ville, array_key_first(Fiche::proposerClients('', "Mairie de la Ville $suite Services")), 'client proposé : le plus proche en premier');
    $names = Fiche::proposerClients('', "Agence Nord $suite");
    Essais::egal([2, 2], [count(array_intersect($agences, array_keys($names))), count(array_unique(array_intersect_key($names, array_flip($agences))))], 'deux clients de même nom : leur chemin les distingue');
    Essais::vrai(str_contains($names[$agences[0]] ?? '', 'Alpha'), '… chemin complet', $names);
    $label = Reglages::get('libelle_client');
    Reglages::set(['libelle_client' => 'comment']);
    Essais::egal([$garage => "Garage du Lac $suite"], array_slice(Fiche::proposerClients('', "garage du lac $suite"), 0, 1, true), 'client affiché par sa description : proposé d\'après elle');
    Reglages::set(['libelle_client' => $label]);

    // Les écrans du responsable.
    $rendu = static function (string $class, int $id): string {
        $item = new $class();
        $item->getFromDB($id);
        ob_start();
        $item->showForm($id);
        return (string) ob_get_clean();
    };
    $bc = 'BC' . $num('A');
    $r  = $controle($num('A'), ['client.nom' => "Agence Nord $suite", 'client.code' => "K$suite", 'commande.reference' => $bc, 'commande.quantite_prevue' => 1, 'emis_le' => $date(-60), 'controle.termine_le' => $date(-60)]);
    $login('responsable.a');
    foreach ([Fiche::class => $r['fiche_id'], PluginControledepartLot::class => $r['lot_id']] as $class => $id) {
        $html = $rendu($class, $id);
        Essais::vrai(str_contains($html, "K$suite Agence Nord $suite"), "$class : le client reçu est affiché");
        Essais::egal(2, substr_count($html, 'data-cd-proposer='), "$class : les deux clients proposés");
    }
    $admin();
    // Contrôle plus ancien : jamais montré comme le dernier.
    $controle($fiche($r['fiche_id'])['code'], ['controle.termine_le' => $date(-3600), 'controle.points' => [$point('vieux', 'defaut', true, ['commentaire' => "Vieux $suite"])]]);
    $pc = PluginControledepartEcran::fiche($fiche($r['fiche_id']));
    Essais::egal([1, 0], [(int) $pc['controles'][0]['applique'], (int) $pc['controles'][1]['applique']], 'fiche : le contrôle en vigueur d\'abord');
    $login('responsable.a');
    Essais::vrai(str_contains($rendu(Fiche::class, $r['fiche_id']), 'reçu trop tard, sans effet'), 'fiche : l\'ancien est dit sans effet');
    // SAV : la liste du technicien et le contrôle de l'outil, chacun à sa place.
    $login('technicien.a');
    $code = $num('B');
    $id   = (int) $sav($code, $ticket($client))['id'];
    $admin();
    $controle($code, ['controle.points' => [$point('windows_active', 'ok', true, ['libelle' => "Point outil $suite"])]]);
    $login('responsable.a');
    $html = $rendu(PluginControledepartLot::class, (int) $fiche($id)['plugin_controledepart_lots_id']);
    $tech = strpos($html, 'Liste du technicien');
    $tool = strpos($html, 'Contrôle de Socle');
    $mark = strpos($html, "Point outil $suite");
    Essais::vrai($tech !== false && $tool !== false && $mark !== false && ($tool < $tech ? $mark > $tool && $mark < $tech : $mark > $tool), 'lot SAV : les points de l\'outil sous leur propre titre', [$tech, $tool, $mark]);
    $admin();
};

// ---- Limites ----------------------------------------------------------------------------------------------------------

$parties['limites'] = static function () use ($appel, $erreur, $socle, $kiosque, $suite, $message, $envoi, $num, $niveaux, $DB, $prefix): void {
    $niveaux(4, 4);
    $id    = static fn(string $name): int => (int) $DB->request(['SELECT' => 'id', 'FROM' => $prefix . 'liaisons', 'WHERE' => ['name' => $name]])->current()['id'];
    $table = $prefix . 'appels';
    $fill  = static function (string $key, int $n) use ($DB, $table): void {
        // Assez de temps dans la minute pour l'appel qui suit.
        if (time() % 60 > 50) {
            sleep(61 - time() % 60);
        }
        $DB->delete($table, ['cle' => $key]);
        $DB->insert($table, ['cle' => $key, 'minute' => intdiv(time(), 60), 'nombre' => $n]);
    };
    $key = 'liaison:' . $id("Socle atelier $suite");
    $fill($key, 119);
    Essais::egal(200, $appel('GET', 'ping.php', null, $socle)[0], '120e appel de la minute : accepté');
    $r = $appel('GET', 'ping.php', null, $socle);
    $erreur($r, 429, 'trop_appels', '121e appel');
    Essais::vrai((int) ($r[2]['retry-after'] ?? 0) >= 1 && (int) $r[2]['retry-after'] <= 60, 'Retry-After, en secondes', $r[2]['retry-after'] ?? null);
    Essais::egal(200, $appel('GET', 'ping.php', null, $kiosque)[0], 'l\'autre clé n\'est pas gênée');
    $DB->delete($table, ['id' => ['>', 0]]);
    // Refusé pour trop d'appels : le même envoi passe ensuite.
    $m = $message($num('A'));
    $fill($key, 120);
    Essais::egal(429, $envoi($m)[0], 'envoi en trop');
    $DB->delete($table, ['id' => ['>', 0]]);
    Essais::egal(201, $envoi($m)[0], '… accepté ensuite, avec le même identifiant');
    // Mauvaises clés en rafale, dans une même minute.
    if (time() % 60 > 25) {
        sleep(61 - time() % 60);
    }
    $codes = array_map(static fn(): int => $appel('GET', 'ping.php', null, 'cd_fausse')[0], range(1, 32));
    Essais::egal([401, 429], [$codes[0], $codes[31]], 'mauvaises clés en rafale : arrêtées');
    Essais::egal(200, $appel('GET', 'ping.php', null, $socle)[0], '… une bonne clé de la même adresse passe toujours');
    $DB->delete($table, ['id' => ['>', 0]]);
    if (time() % 60 > 25) {
        sleep(61 - time() % 60);
    }
    $codes = array_map(static fn(): int => $appel('PUT', 'ping.php')[0], range(1, 32));
    Essais::egal([405, 429], [$codes[0], $codes[31]], 'mauvaises méthodes en rafale : arrêtées aussi');
    $DB->delete($table, ['id' => ['>', 0]]);

    // Un autre enregistrement est en cours.
    $class = get_class($DB);
    $other = new $class();
    $lock  = $DB->quote('controledepart_' . md5((string) $DB->dbdefault));
    $other->doQuery("SELECT GET_LOCK($lock, 0)");
    $m = $message($num('B'));
    $r = $envoi($m);
    $other->doQuery("SELECT RELEASE_LOCK($lock)");
    $erreur($r, 503, 'indisponible', 'plugin occupé');
    Essais::vrai(isset($r[2]['retry-after']), 'plugin occupé : quand réessayer');
    Essais::egal(201, $envoi($m)[0], '… le même envoi passe ensuite');
};

$parties['journal'] = static function () use ($appel, $envoi, $message, $num, $niveaux, $socle, $kiosque, $suite, $DB, $prefix): void {
    $niveaux(4, 4);
    $code = $num('J');
    $envoi($message($code, ['technicien.nom' => '', 'client.nom' => "Secret $suite"]));
    $log  = (string) @file_get_contents(GLPI_LOG_DIR . '/controledepart.log');
    Essais::vrai(str_contains($log, "Socle atelier $suite | controles | 422 champ_invalide (technicien.nom)"), 'refus noté : liaison, appel, raison', substr($log, -300));
    Essais::vrai(!str_contains($log, $socle) && !str_contains($log, $kiosque) && !str_contains($log, $code) && !str_contains($log, "Secret $suite"), 'ni clé ni contenu dans le journal');
    $r  = $envoi($message($code));
    $by = array_unique(array_column(iterator_to_array($DB->request(['SELECT' => 'auteur', 'FROM' => $prefix . 'evenements', 'WHERE' => ['fiches_id' => $r[1]['fiche_id']]]), false), 'auteur'));
    Essais::egal(["Socle atelier $suite"], array_values($by), 'historique au nom de la liaison');
};

lancer($parties, array_slice($argv, 3));
