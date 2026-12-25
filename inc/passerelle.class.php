<?php

if (!defined('GLPI_ROOT')) {
    die("Sorry. You can't access this file directly");
}

/**
 * La seule classe que les autres plugins appellent. Ils ne lisent jamais les tables de Contrôle départ.
 *
 * Avant tout appel : plugin actif, et version() au moins égale à celle attendue. Une règle non respectée lève un
 * PluginControledepartRefus, dont le message est écrit pour la personne à l'écran ; toute autre exception est une panne.
 * Aucun appel ne demande de session : la page ouverte par un client n'en a pas.
 *
 * Un « sujet » dit de quoi on parle, avec au moins l'un des deux :
 *   'tickets_id' => 12, ou [12, 15] quand un bon change de ticket ;
 *   'bons'       => [['numero' => 'BL0001', 'surveys_id' => 5, 'entities_id' => 3, 'texte' => '…']].
 * `texte`, facultatif, est le texte du PDF, ou une fonction qui le donne : elle n'est appelée que s'il peut servir.
 * 'atelier' => true dit que le PC est à l'atelier (« Le client repart avec ») : il lui faut une fiche.
 * 'rapport' => false dit que les bons sont signés seuls. Un PC du ticket, pas validé, ne les arrête alors pas s'il est sur
 * un autre bon : l'un des 'bons', ou l'un des 'autres' (même forme, ou une fonction qui les donne).
 */
class PluginControledepartPasserelle
{
    /** Augmente quand un appel change de sens. Ajouter un appel ne la change pas. */
    public const VERSION = 1;

    public static function version(): int
    {
        return self::VERSION;
    }

    /** Niveau en vigueur, de 1 à 4. Au niveau 1, rien n'est à montrer. */
    public static function niveau(string $origine, ?int $entities_id): int
    {
        return PluginControledepartConfig::niveau($origine, $entities_id);
    }

    // ---- « Ce PC peut-il partir ? » --------------------------------------------------------------------------------

    /**
     * Décision, sans rien écrire : pour un écran.
     *
     * @return array{autorise:bool,avertissement:bool,message:string,niveau:int,concerne:bool,fiches:int[],bons:array<string,string>}
     *         `concerne` : un PC suivi est en jeu ; `fiches` : lesquels ; `bons` : numéro du bon => ce qui le bloque
     */
    public static function peutPartir(array $sujet): array
    {
        return self::conclure(self::examiner($sujet));
    }

    /**
     * Décision au moment d'une signature, quand rien n'est encore enregistré. Garde la comparaison avec les bons, et une
     * trace si la réponse est non.
     *
     * @param string $detail ce qui est demandé, pour l'historique : « Signature du bon BL0001 »
     * @return array mêmes clés que peutPartir()
     */
    public static function avantSignature(array $sujet, string $detail = ''): array
    {
        return self::aLHeure(static function () use ($sujet, $detail): array {
            $seen    = self::examiner($sujet);
            $free    = self::garderComparaisons($seen);
            $result  = self::conclure($seen);
            $stopped = $result['autorise'] ? [] : self::decisions($seen, 'bloquants');
            if ($stopped !== [] && $free) {
                self::sansGener(static fn() => PluginControledepartMoteur::noterRefusDepart($stopped, $detail));
            }
            return $result;
        });
    }

    /**
     * La signature est enregistrée : les PC sont partis. Toujours accepté ; un PC non validé donne un « départ non
     * contrôlé » et prévient les responsables. Appelé deux fois pour la même signature, ne compte qu'une fois.
     *
     * Si un autre enregistrement occupe le plugin trop longtemps, le départ est noté et repris par la tâche automatique.
     *
     * @param array $contexte source (rp, gestion), mode (signature, distance, hors_ligne, transporteur, manuel), instant
     *                        (secondes, moment de la signature), operateur, transporteur, colis, evenement_id, detail
     * @return array{partis:int[],non_autorises:int[],deja:int[],plus_tard:bool}
     */
    public static function enregistrerSortie(array $sujet, array $contexte = []): array
    {
        return self::aLHeure(static function () use ($sujet, $contexte): array {
            $seen = self::examiner($sujet, true);
            $free = self::garderComparaisons($seen);
            $ids  = [];
            foreach ($seen['parts'] as $part) {
                $ids += array_flip($part['partent']);
            }
            $ids = array_values(array_filter(array_keys($ids), static fn(int $id): bool
                => in_array($seen['fiches'][$id]['statut'], PluginControledepartPassage::ACTIFS, true)));
            $event = (string) ($contexte['evenement_id'] ?? '');
            $time  = (int) ($contexte['instant'] ?? 0);
            // L'heure vient parfois d'un téléphone : ni dans le futur, ni trop vieille.
            $exact = $time > time() - 90 * DAY_TIMESTAMP && $time <= time();
            unset($contexte['instant'], $contexte['date']);
            $contexte = [
                'evenement_id' => strlen($event) > 36 ? substr(hash('sha256', $event), 0, 36) : $event,
                'date'         => date('Y-m-d H:i:s', $exact ? $time : time()),
            ] + $contexte;
            [$level, , $tickets_id] = self::controleManquant($seen);
            // La décision du moment part avec le départ : un PC validé, signé avec le bon d'un autre, ne se voit pas sur sa fiche.
            return PluginControledepartMoteur::enregistrerSignature([
                'fiches'    => $ids,
                'decisions' => array_map(static fn(array $one): array => array_diff_key($one, ['fiche' => 0]),
                    self::decisions($seen, 'bloquants') + self::decisions($seen, 'avertis')),
                'ticket'    => $tickets_id,
                'niveau'    => $level,
                'contexte'  => $contexte,
            ], !$free);
        });
    }

    /** Bon déjà signé, ajouté après coup : rien n'est bloqué, mais un PC non validé laisse une trace et une alerte. */
    public static function archiver(array $sujet, string $detail): void
    {
        self::aLHeure(static function () use ($sujet, $detail): void {
            $seen = self::examiner($sujet);
            self::garderComparaisons($seen);
            $found = self::decisions($seen, 'bloquants');
            if ($found !== []) {
                PluginControledepartMoteur::signaler($found, $detail);
            }
        });
    }

    // ---- Ticket ------------------------------------------------------------------------------------------------------

    /**
     * Où en est un ticket, pour proposer la bonne étape.
     *
     * @return array mêmes clés que peutPartir(), et `a_faire` : un contrôle reste à faire ou à refaire ; `actifs` et
     *               `partis` : nombre de PC encore là, et partis
     */
    public static function etat(int $tickets_id): array
    {
        $seen   = self::examiner(['tickets_id' => $tickets_id]);
        $result = self::conclure($seen);
        $todo   = !$result['concerne'] && $result['message'] !== '';
        foreach ($seen['fiches'] as $f) {
            $todo = $todo || $f['statut'] === 'refuse' || ($f['statut'] === 'en_preparation' && (int) $f['niveau_applique'] >= 2 && (int) $f['liste_ok'] !== 1);
        }
        $status = array_column($seen['fiches'], 'statut');
        return $result + [
            'a_faire' => $todo,
            'actifs'  => count(array_intersect($status, PluginControledepartPassage::ACTIFS)),
            'partis'  => count(array_keys($status, 'parti', true)),
        ];
    }

    // ---- Fenêtres de RP et de Gestion --------------------------------------------------------------------------------

    /**
     * Carte à poser avant le bouton d'envoi d'une fenêtre. Vide quand il n'y a rien à montrer.
     *
     * @param string $contexte atelier (rapport d'atelier), rapport (rapport d'intervention), bon (bon seul)
     * @param array  $options  codes (numéros de série de la fenêtre), bons (comme un sujet), atelier (le PC est à l'atelier),
     *                         signature (faux : cette fenêtre n'en recueille pas, rien ne sera fermé)
     */
    public static function carte(int $tickets_id, string $contexte, array $options = []): string
    {
        return PluginControledepartCarte::afficher($tickets_id, $contexte, $options);
    }

    /** Carte de l'onglet des rapports d'un ticket : état de chaque PC, et ce qu'il reste à faire. */
    public static function carteOnglet(int $tickets_id): string
    {
        return PluginControledepartCarte::onglet($tickets_id);
    }

    /**
     * Rapport d'atelier envoyé : enregistre le contrôle de chaque PC et demande la validation. À appeler avant de produire
     * quoi que ce soit : tout est enregistré, ou rien.
     *
     * @param array $materiels lignes du rapport : serial, marque, modele, avant (numéro que la ligne portait)
     * @param array $reponses  champs reçus ; ceux de la carte commencent par `cd_`
     */
    public static function enregistrerDepuisRapport(int $tickets_id, array $materiels, array $reponses): void
    {
        self::aLHeure(static fn() => PluginControledepartCarte::enregistrer($tickets_id, $materiels, $reponses, true));
    }

    /**
     * Résultat des contrôles, à imprimer dans le rapport d'atelier.
     *
     * @return array<int,array{titre:string,resultat:string,points:array<int,array{0:string,1:string}>}>
     */
    public static function pourRapport(int $tickets_id): array
    {
        return PluginControledepartCarte::pourRapport($tickets_id);
    }

    // ---- Lecture d'un sujet ------------------------------------------------------------------------------------------

    /** RP et Gestion changent l'heure de PHP pour leurs PDF : les dates du plugin restent à celle de GLPI. */
    private static function aLHeure(callable $action)
    {
        $zone = date_default_timezone_get();
        $glpi = defined('PLUGIN_CONTROLEDEPART_FUSEAU') ? PLUGIN_CONTROLEDEPART_FUSEAU : $zone;
        if ($zone === $glpi) {
            return $action();
        }
        date_default_timezone_set($glpi);
        try {
            return $action();
        } finally {
            date_default_timezone_set($zone);
        }
    }

    /** Écriture facultative : son échec est au journal, sans gêner la signature. Faux si un autre enregistrement est en cours. */
    private static function sansGener(callable $action): bool
    {
        try {
            $action();
        } catch (Throwable $e) {
            PluginControledepartJournal::panne($e);
            return !$e instanceof PluginControledepartOccupe;
        }
        return true;
    }

    /** @return array<int,array> fiche => décision ; « bloquants » ou « avertis », tous bons réunis */
    private static function decisions(array $seen, string $list): array
    {
        $found = [];
        foreach ($seen['parts'] as $part) {
            foreach ($part['tri'][$list] as $one) {
                $id = (int) $one['fiche']['id'];
                if (!isset($found[$id]) || $one['motif'] === 'bl_different') {
                    $found[$id] = $one;
                }
            }
        }
        return $found;
    }

    /**
     * PC en jeu, bon par bon : le message dit lequel est arrêté.
     *
     * @param bool $depart vrai pour savoir aussi quels PC partent
     * @return array{tickets:int[],atelier:bool,concerne:bool,fiches:array<int,array>,parts:array<int,array>}
     */
    private static function examiner(array $sujet, bool $depart = false): array
    {
        $seen     = ['tickets' => array_values(array_unique(array_filter(array_map('intval', (array) ($sujet['tickets_id'] ?? []))))),
                     'atelier' => !empty($sujet['atelier']), 'fiches' => [], 'parts' => []];
        $ofTicket = [];
        foreach ($seen['tickets'] as $tickets_id) {
            foreach (PluginControledepartDecision::fichesDuTicket($tickets_id) as $f) {
                $ofTicket[(int) $f['id']] = $f;
            }
        }
        $report = ($sujet['rapport'] ?? true) !== false;
        foreach ($sujet['bons'] ?? [] as $bon) {
            $number = PluginControledepartBon::numero($bon['numero'] ?? '');
            if ($number !== '') {
                $seen['parts'][] = self::lireBon(['numero' => $number] + $bon, $ofTicket);
            }
        }
        if ($seen['parts'] === []) {
            $report          = true;
            $seen['parts'][] = ['bon' => null, 'surveys_id' => 0, 'fiches' => $ofTicket, 'comparaisons' => [], 'siens' => [], 'partent' => []];
        }
        if ($depart || !$report) {
            self::repartir($seen['parts'], $ofTicket, $report, $sujet['autres'] ?? []);
        }
        foreach ($seen['parts'] as $i => $part) {
            $seen['parts'][$i]['tri'] = PluginControledepartDecision::trier($part['fiches'], $part['comparaisons'], (string) $part['bon']);
            $seen['fiches'] += $part['fiches'];
        }
        $seen['concerne'] = array_filter($seen['fiches'], static fn(array $f): bool => $f['statut'] !== 'clos') !== [];
        return $seen;
    }

    /**
     * Trois PC, trois bons, un PC pas validé : seul son bon attend. Chaque PC du ticket suit le bon qui le porte ; porté par
     * aucun, il compte pour tous les bons, car rien ne dit qu'il reste là.
     *
     * Avec le rapport d'intervention, tous les PC du ticket comptent. Tous partent, sauf ceux d'un bon pas encore signé.
     *
     * @param array|callable $autres bons du ticket pas encore signés, lus seulement s'ils peuvent changer la réponse
     */
    private static function repartir(array &$parts, array $ofTicket, bool $report, $autres): void
    {
        $here = array_filter($ofTicket, static fn(array $f): bool => in_array($f['statut'], PluginControledepartPassage::ACTIFS, true));
        if ($here === []) {
            return;
        }
        $every = $report || in_array([], array_column($parts, 'siens'), true);
        $owner = []; // fiche => bons qui la portent
        foreach ($parts as $part) {
            foreach ($part['siens'] as $id) {
                $owner[$id][$part['bon']] = true;
            }
        }
        $others = null;
        $list   = static function () use (&$others, $autres): array {
            if ($others === null) {
                $others = [];
                foreach (is_callable($autres) ? $autres() : (array) $autres as $bon) {
                    $others[PluginControledepartBon::numero($bon['numero'] ?? '')] = $bon['texte'] ?? '';
                }
            }
            return $others;
        };
        $stuck = [];
        foreach (array_merge(...array_values(PluginControledepartDecision::trier($here))) as $one) {
            $stuck[(int) $one['fiche']['id']] = true;
        }
        foreach (array_diff(array_keys($here), array_keys($owner)) as $id) {
            foreach (PluginControledepartBon::pourFiche($id) as $line) {
                // Un bon déjà signé, ou inconnu ici, ne retient pas un PC remis avec le rapport.
                if (PluginControledepartBon::porte($line) && (!$report || isset($list()[$line['numero']]))) {
                    $owner[$id][$line['numero']] = true;
                }
            }
            if (isset($owner[$id]) || (!$every && !isset($stuck[$id]))) {
                continue;
            }
            foreach ($list() as $number => $text) {
                if (PluginControledepartBon::comparer(self::texte($text), (string) $here[$id]['code'], (bool) $here[$id]['numero_interne']) === 'conforme') {
                    $owner[$id][$number] = true;
                }
            }
        }
        foreach ($parts as $i => $part) {
            foreach (array_diff(array_keys($here), $part['siens']) as $id) {
                $elsewhere = array_diff_key($owner[$id] ?? [], [(string) $part['bon'] => true]) !== [];
                if ($elsewhere && !$report) {
                    unset($parts[$i]['fiches'][$id]);
                } elseif (!$elsewhere && ($report ? $i === 0 : $part['siens'] === [])) {
                    $parts[$i]['partent'][] = $id;
                }
            }
        }
    }

    /** PC d'un bon : ceux qui lui sont rattachés, ceux dont il porte le numéro, et ceux de son ticket. */
    private static function lireBon(array $bon, array $ofTicket): array
    {
        $linked = [];
        foreach (PluginControledepartBon::fichesLiees($bon['numero'], (int) ($bon['surveys_id'] ?? 0)) as $id) {
            $linked[$id] = PluginControledepartMoteur::fiche($id);
        }
        $rows   = $linked + $ofTicket;
        $entity = (int) ($bon['entities_id'] ?? 0);
        $active = static fn(array $f): bool => in_array($f['statut'], PluginControledepartPassage::ACTIFS, true);
        $text   = '';
        if (isset($bon['texte']) && (array_filter($rows, $active) !== []
            || countElementsInTable(PluginControledepartPassage::getTable(), ['statut' => PluginControledepartPassage::ACTIFS, 'OR' => ['entities_id' => $entity, 'client_connu' => 0]]) > 0)) {
            $text = self::texte($bon['texte']);
        }
        $results = [];
        if (trim($text) !== '') {
            $rows += PluginControledepartBon::fichesDansTexte($text, $entity);
            foreach ($rows as $id => $f) {
                $result = $f['statut'] === 'clos' ? '' : PluginControledepartBon::comparer($text, (string) $f['code'], (bool) $f['numero_interne'], $bon['numero']);
                // Un PC déjà parti ne compte que si ce bon est le sien : les autres PC du ticket n'y sont alors pour rien.
                if ($active($f) || $result === 'conforme') {
                    $results[$id] = $result;
                }
            }
        } else {
            foreach (array_keys(array_filter($linked, $active)) as $id) {
                foreach (PluginControledepartBon::pourFiche($id) as $line) {
                    if ($line['numero'] === $bon['numero']) {
                        $results[$id] = (string) $line['comparaison'];
                    }
                }
            }
        }
        $good = array_keys(array_filter($results, static fn(string $r): bool => $r === 'conforme'));
        if ($good !== []) {
            // Le bon nomme ses PC : il ne dit rien des autres PC du ticket.
            $results = array_filter($results, static fn(string $r, int $id): bool => $r === 'conforme' || isset($linked[$id]), ARRAY_FILTER_USE_BOTH);
        }
        $own = array_values(array_unique(array_merge($good, array_keys($linked))));
        return [
            'bon'          => $bon['numero'],
            'surveys_id'   => (int) ($bon['surveys_id'] ?? 0),
            'fiches'       => $rows,
            'comparaisons' => $results,
            'lu'           => trim($text) !== '',
            'siens'        => $own,
            'partent'      => $own,
        ];
    }

    /** Un PDF illisible ne gêne pas une signature : le bon est seulement « non vérifiable ». */
    private static function texte($texte): string
    {
        try {
            return (string) (is_callable($texte) ? $texte() : $texte);
        } catch (Throwable $e) {
            PluginControledepartJournal::panne($e);
            return '';
        }
    }

    /**
     * Rattache au bon les PC qu'il nomme, et garde ce qui arrête les autres. Un essai refusé ne rattache personne.
     *
     * @return bool faux si un autre enregistrement est en cours
     */
    private static function garderComparaisons(array $seen): bool
    {
        return self::sansGener(static function () use ($seen): void {
            foreach ($seen['parts'] as $part) {
                if (empty($part['lu'])) {
                    continue;
                }
                $wrong = [];
                foreach (array_merge(...array_values($part['tri'])) as $one) {
                    if ($one['motif'] === 'bl_different') {
                        $wrong[] = (int) $one['fiche']['id'];
                    }
                }
                $keep = array_filter($part['comparaisons'], static fn(string $r, int $id): bool
                    => $r === 'conforme' || in_array($id, $part['siens'], true) || in_array($id, $wrong, true), ARRAY_FILTER_USE_BOTH);
                PluginControledepartBon::garder((string) $part['bon'], $part['surveys_id'], $keep, array_keys(array_diff_key($part['fiches'], $keep)));
            }
        });
    }

    /**
     * Ticket d'atelier sans fiche ni réponse, ou PC revenu à l'atelier sur un ticket rouvert.
     *
     * @return array{0:int,1:string,2:int} niveau, message, ticket ; niveau 0 : rien ne manque
     */
    private static function controleManquant(array $seen): array
    {
        $found = [0, '', 0];
        $here  = array_intersect(array_column($seen['fiches'], 'statut'), PluginControledepartPassage::ACTIFS) !== [];
        foreach ($here || ($seen['concerne'] && !$seen['atelier']) ? [] : $seen['tickets'] as $tickets_id) {
            $level = PluginControledepartTicket::reponseAttendue($tickets_id, null, $seen['atelier']);
            // Ticket déjà résolu : il l'a été sans ce contrôle, il ne se réclame plus.
            if ($level > $found[0] && PluginControledepartTicket::estOuvert($tickets_id)) {
                $found = [$level, __('Aucun PC contrôlé pour ce ticket d\'atelier. Faire le contrôle, ou choisir « Aucun matériel concerné » dans l\'onglet « Contrôle départ » du ticket.', 'controledepart'), $tickets_id];
            }
        }
        return $found;
    }

    private static function conclure(array $seen): array
    {
        $result = ['autorise' => true, 'avertissement' => false, 'message' => '', 'niveau' => 1, 'concerne' => $seen['concerne'],
                   'fiches' => array_keys($seen['fiches']), 'bons' => []];
        $block  = [];
        $warn   = [];
        foreach ($seen['fiches'] as $f) {
            if ($f['statut'] !== 'clos') {
                $result['niveau'] = max($result['niveau'], (int) $f['niveau_applique']);
            }
        }
        foreach ($seen['parts'] as $part) {
            foreach ($part['tri']['bloquants'] as $one) {
                $block[$one['message']] = true;
                if ($part['bon'] !== null) {
                    $result['bons'][$part['bon']] = trim(($result['bons'][$part['bon']] ?? '') . ' ' . $one['message']);
                }
            }
            foreach ($part['tri']['avertis'] as $one) {
                $warn[$one['message']] = true;
            }
        }
        [$missing, $text] = self::controleManquant($seen);
        if ($missing > 0) {
            $result['niveau'] = max($result['niveau'], $missing);
            $missing === 4 ? $block[$text] = true : $warn[$text] = true;
        }
        if ($block !== []) {
            return ['autorise' => false, 'message' => implode(' ', array_keys($block))] + $result;
        }
        return ['avertissement' => $warn !== [], 'message' => implode(' ', array_keys($warn))] + $result;
    }
}
