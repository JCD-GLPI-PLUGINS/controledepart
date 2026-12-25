<?php

if (!defined('GLPI_ROOT')) {
    die("Sorry. You can't access this file directly");
}

/**
 * « Ce code peut-il partir ? », pour un outil relié. Lecture seule : la décision vient de PluginControledepartDecision.
 */
class PluginControledepartEtat
{
    /** Fiches données au plus dans une réponse. */
    private const MAX = 500;

    /**
     * Que désigne ce code ? Comme PluginControledepartCode::reconnaitre(), avec les bons que seul le plugin Gestion connaît.
     *
     * @return array{code:string,type:string,fiches:int[],ambigu:bool,bon:?array<string,mixed>,par_ticket:bool} par_ticket : le bon
     *         ne dit pas quel PC, son ticket si
     */
    public static function chercher(string $brut): array
    {
        $seen = PluginControledepartCode::reconnaitre($brut) + ['bon' => null, 'par_ticket' => false];
        if ($seen['type'] === 'commande') {
            $seen['code'] = PluginControledepartCode::commande($brut);
        }
        // Bon rattaché à des PC déjà partis : il en accompagne peut-être d'autres, encore là.
        if ($seen['type'] !== 'inconnu' && ($seen['type'] !== 'bl' || $seen['ambigu'] || self::reste($seen['fiches']))) {
            return $seen;
        }
        $bon = self::bon($seen['code']);
        if ($bon === null) {
            return $seen;
        }
        $seen = ['type' => 'bl', 'bon' => $bon] + $seen;
        $text = $bon['texte']();
        // Les numéros écrits sur le bon d'abord : PC encore là, sinon partis avec lui (second colis, ou PC et bon scannés l'un après l'autre).
        foreach ([PluginControledepartPassage::ACTIFS, ['parti']] as $statuts) {
            $found = array_keys(PluginControledepartBon::fichesDansTexte($text, (int) $bon['entities_id'], $statuts));
            if ($found !== []) {
                return ['fiches' => array_map('intval', $found)] + $seen;
            }
        }
        if ($seen['fiches'] !== []) {
            return $seen;
        }
        // Sinon ceux de son ticket. Déjà partis, ils ne comptent pas si le bon annonce un autre numéro que le leur.
        $ticket = PluginControledepartDecision::fichesDuTicket((int) $bon['tickets_id']);
        $found  = array_filter($ticket, static fn(array $f): bool => in_array($f['statut'], PluginControledepartPassage::ACTIFS, true))
            ?: array_filter($ticket, static fn(array $f): bool => $f['statut'] === 'parti'
                && PluginControledepartBon::comparer($text, (string) $f['code'], (bool) $f['numero_interne'], (string) $seen['code']) !== 'different');
        if ($found !== []) {
            return ['fiches' => array_map('intval', array_column($found, 'id')), 'par_ticket' => true] + $seen;
        }
        return $seen;
    }

    /** @param int[] $ids */
    private static function reste(array $ids): bool
    {
        return countElementsInTable(PluginControledepartPassage::getTable(), ['id' => $ids, 'statut' => PluginControledepartPassage::ACTIFS]) > 0;
    }

    /** Bon du plugin Gestion, ou null. Son texte vient d'un fichier du serveur : le poste de scan attend 5 secondes au plus. */
    private static function bon(string $numero): ?array
    {
        if ($numero === '' || !Plugin::isPluginActive('gestion') || !is_callable(['PluginGestionDepart', 'parNumero'])) {
            return null;
        }
        return PluginGestionDepart::parNumero($numero);
    }

    /** @return array<string,mixed> réponse du contrat */
    public static function repondre(string $brut, string $bl = ''): array
    {
        global $DB;

        $seen = self::chercher($brut);
        $rows = $seen['fiches'] === [] ? [] : iterator_to_array($DB->request([
            'FROM'  => PluginControledepartPassage::getTable(),
            'WHERE' => ['id' => $seen['fiches']],
            'ORDER' => 'id',
        ]), false);
        $left = array_values(array_filter($rows, static fn(array $f): bool => in_array($f['statut'], PluginControledepartPassage::ACTIFS, true)));

        $number = PluginControledepartBon::numero($bl);
        if ($number === '' && $seen['type'] === 'bl') {
            $number = $seen['code'];
        }
        $compared = self::comparer($left, $number, $seen['bon']);

        if ($rows === []) {
            $answer = self::inconnu($seen);
        } elseif ($seen['ambigu']) {
            $answer = self::ambigu($seen['code'], $left !== [] ? $left : $rows);
        } elseif (in_array($seen['type'], ['numero_serie', 'numero_interne'], true)) {
            $answer = PluginControledepartDecision::pourFiche($rows[0]);
            $answer += ['total' => count($left), 'valides' => (int) ($left !== [] && $answer['autorise'] && !$answer['avertissement'])];
        } else {
            $answer = PluginControledepartDecision::pourPlusieurs($rows, $seen['type'] === 'commande' ? self::attendus($rows) : null);
        }
        if ($answer['autorise'] && !$answer['avertissement'] && !$seen['ambigu']) {
            foreach ($left as $f) {
                [$result, $on] = $compared['fiches'][(int) $f['id']];
                $one = PluginControledepartDecision::avecBon($f, $result, $on);
                if ($one['motif'] === 'bl_different') {
                    $answer = $one + $answer;
                    break;
                }
            }
        }

        $clients = array_values(array_unique(array_map(PluginControledepartPassage::client(...), $rows)));
        return [
            'ok'             => true,
            'api'            => PluginControledepartApi::VERSION,
            'code'           => $seen['code'],
            'reconnu_comme'  => $seen['type'],
            'trouve'         => $seen['type'] !== 'inconnu',
            'autorise'       => $answer['autorise'],
            'avertissement'  => $answer['avertissement'],
            'motif'          => $answer['motif'],
            'message'        => $answer['message'],
            'niveau'         => $answer['niveau'],
            'total'          => $answer['total'],
            'valides'        => $answer['valides'],
            'client'         => $clients === [] ? null : implode(' / ', array_slice($clients, 0, 3)),
            'comparaison_bl' => $compared['resultat'],
            'tronque'        => count($rows) > self::MAX,
            'fiches'         => array_map(self::ligne(...), array_slice($rows, 0, self::MAX)),
        ];
    }

    /** PC attendus dans le lot, déjà partis compris ; null quand la quantité n'est pas connue. */
    private static function attendus(array $rows): ?int
    {
        $lots_id = (int) (array_values(array_filter($rows, static fn(array $f): bool => in_array($f['statut'], PluginControledepartPassage::ACTIFS, true)))[0] ?? $rows[0])['plugin_controledepart_lots_id'];
        $wanted  = $lots_id > 0 ? PluginControledepartMoteur::lot($lots_id)['quantite'] : null;
        return $wanted === null ? null : (int) $wanted;
    }

    /**
     * Niveau d'un code inconnu : neuf ou SAV, on ne sait pas, donc le plus élevé des deux.
     *
     * @param int|null $entities_id client, quand un bon le donne
     */
    public static function niveauInconnu(?int $entities_id = null): int
    {
        return max(PluginControledepartConfig::niveau('neuf', $entities_id), PluginControledepartConfig::niveau('sav', $entities_id));
    }

    /**
     * Décision de chaque PC au moment de son départ : comme repondre(), avec les bons scannés en même temps ou, sans eux, ceux
     * déjà rattachés.
     *
     * @param array<int,array<string,mixed>>        $rows fiches
     * @param array<int,array{0:string,1:?array}> $bons numéro, et bon du plugin Gestion s'il est déjà lu
     * @param int                                   $date heure du départ
     * @return array<int,array<string,mixed>> fiche => décision
     */
    public static function auDepart(array $rows, array $bons, int $date): array
    {
        $all = $bons === [] ? [self::comparer($rows, '', null)['fiches']]
            : array_map(static fn(array $bon): array => self::comparer($rows, (string) $bon[0], $bon[1])['fiches'], $bons);
        $decisions = [];
        foreach ($rows as $f) {
            $id   = (int) $f['id'];
            $seen = array_column(array_column($all, $id), 1, 0);
            // Plusieurs bons, plusieurs PC : il suffit que l'un d'eux soit le sien, ou puisse l'être.
            $result = isset($seen['conforme']) ? 'conforme' : (isset($seen['non_verifiable']) || !isset($seen['different']) ? 'non_verifiable' : 'different');
            $one    = PluginControledepartDecision::avecBon($f, $result, (string) ($seen[$result] ?? ''));
            if ($one['niveau'] >= 3 && in_array($f['statut'], ['valide', 'force'], true) && strtotime((string) $f['date_valide']) > $date + PluginControledepartMessage::AVANCE) {
                $one = ['autorise' => $one['niveau'] === 3, 'avertissement' => $one['niveau'] === 3, 'motif' => 'a_verifier',
                        'message' => sprintf(__('%s : validé après son départ.', 'controledepart'), $f['code'])] + $one;
            }
            $decisions[$id] = $one;
        }
        return $decisions;
    }

    private static function inconnu(array $seen): array
    {
        $level = self::niveauInconnu($seen['bon'] === null ? null : (int) $seen['bon']['entities_id']);
        $empty = $seen['code'] === '';
        $warn  = !$empty && ($level === 3 || ($level === 4 && PluginControledepartConfig::enTransition()));
        return [
            'autorise'      => !$empty && ($level < 3 || $warn),
            'avertissement' => $warn,
            'motif'         => 'inconnu',
            'message'       => match (true) {
                $empty                 => __('Aucun code reçu. Rescanner l\'étiquette.', 'controledepart'),
                $seen['type'] === 'bl' => __('Bon de livraison connu, mais aucun contrôle pour ses PC. Scanner le numéro de série du PC.', 'controledepart'),
                default                => __('Aucun contrôle connu pour ce PC. Faire le contrôle, puis rescanner.', 'controledepart'),
            },
            'niveau'        => $level,
            'total'         => 0,
            'valides'       => 0,
        ];
    }

    /** Le code désigne plusieurs clients, ou à la fois un PC et un bon : jamais un choix à la place de la personne. */
    private static function ambigu(string $code, array $rows): array
    {
        $all   = PluginControledepartDecision::pourPlusieurs($rows);
        $level = max(array_map('intval', array_column($rows, 'niveau_applique')));
        return [
            'autorise'      => $level <= 3,
            'avertissement' => $level === 3,
            'motif'         => 'ambigu',
            'message'       => sprintf(__('%s correspond à plusieurs clients ou à plusieurs dossiers. Scanner le numéro de série de chaque PC.', 'controledepart'), $code),
            'niveau'        => $level,
            'total'         => $all['total'],
            'valides'       => $all['valides'],
        ];
    }

    /**
     * Numéros de série et bon. Rien n'est écrit : la comparaison déjà gardée sert d'abord, sinon le texte du bon est lu.
     *
     * @param string $number bon présenté ; vide : les bons déjà rattachés à chaque PC
     * @return array{resultat:string,fiches:array<int,array{0:string,1:string}>} fiche => [résultat, numéro du bon]
     */
    public static function comparer(array $rows, string $number, ?array $bon): array
    {
        $text = null;
        $each = [];
        foreach ($rows as $f) {
            $id    = (int) $f['id'];
            $known = [];
            foreach (PluginControledepartBon::pourFiche($id) as $line) {
                // Un bon lu puis écarté n'est pas celui du PC : il ne compte que s'il est présenté.
                if ($line['comparaison'] !== '' && ($number === '' ? !$line['auto'] || PluginControledepartBon::porte($line) : $line['numero'] === $number)) {
                    $known[$line['comparaison']] ??= (string) $line['numero'];
                }
            }
            if ($known === [] && $number !== '') {
                $bon  ??= self::bon($number);
                $text ??= $bon === null ? '' : $bon['texte']();
                $known  = [PluginControledepartBon::comparer($text, (string) $f['code'], (bool) $f['numero_interne'], $number) => $number];
            }
            $each[$id] = ['non_verifiable', $number];
            foreach (['conforme', 'different'] as $result) {
                if (isset($known[$result])) {
                    $each[$id] = [$result, $known[$result]];
                    break;
                }
            }
        }
        $results = array_unique(array_column($each, 0));
        return [
            'resultat' => match (true) {
                in_array('different', $results, true) => 'different',
                $results === ['conforme']             => 'conforme',
                default                               => 'non_verifiable',
            },
            'fiches'   => $each,
        ];
    }

    private static function ligne(array $f): array
    {
        $free = in_array($f['statut'], ['valide', 'force'], true);
        return [
            'id'           => (int) $f['id'],
            'controle_id'  => $f['socle_controle'],
            'numero_serie' => (string) $f['code'],
            'modele'       => (string) $f['modele'],
            'statut'       => (string) $f['statut'],
            'auto_valide'  => (bool) $f['auto_valide'],
            'valide_par'   => $free ? (string) $f['valide_par'] : null,
            'valide_le'    => $free ? PluginControledepartApi::date($f['date_valide']) : null,
            'motif_refus'  => $f['statut'] === 'refuse' ? (string) $f['refus_motif'] : null,
        ];
    }
}
