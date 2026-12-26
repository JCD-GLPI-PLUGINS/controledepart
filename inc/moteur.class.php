<?php

if (!defined('GLPI_ROOT')) {
    die("Sorry. You can't access this file directly");
}

/**
 * Tout ce qui change une fiche ou un lot passe par ici : écrans, plugins reliés, appels extérieurs, tickets.
 *
 * Chaque action se fait seule (un verrou pour tout le plugin) et en entier (une transaction) : deux responsables ne
 * valident jamais le même PC, un tirage ne change pas en cours de route, une panne ne laisse rien à moitié fait. Les
 * mails partent après, une fois l'enregistrement sûr.
 */
class PluginControledepartMoteur
{
    /** Un seul passage à la fois : attente maximale, en secondes. */
    private const ATTENTE = 10;

    /** Longueur des défauts rappelés dans l'historique d'un contrôle. */
    private const RESUME = 2000;

    private static int $depth = 0;

    /** @var array<int,true> lots à regarder en fin d'action : la demande de validation peut-elle partir ? */
    private static array $lots = [];

    /** @var array<int,true> tirages qu'un PC vient de quitter */
    private static array $tirages = [];

    /** @var array<int,true> tickets dont un PC a changé d'état */
    private static array $tickets = [];

    /** Numéros corrigés, par ticket : ancien => nouveau. */
    private static array $numeros = [];

    /** @var array<int,int> tickets fusionnés : ancien => gardé */
    private static array $fusions = [];

    /** @var array<int,true> PC sans lot dont la demande de validation part en fin d'action */
    private static array $seuls = [];

    /** @var array<int,callable> à faire une fois l'enregistrement terminé (mails) */
    private static array $apres = [];

    // ---- Verrou et transaction --------------------------------------------------------------------------------

    /**
     * @template T
     * @param callable():T $action
     * @return T
     */
    public static function executer(callable $action)
    {
        global $DB;

        if (self::$depth > 0) {
            return $action();
        }
        $lock = $DB->quote('controledepart_' . md5((string) $DB->dbdefault));
        $row  = $DB->doQuery("SELECT GET_LOCK($lock, " . self::ATTENTE . ') AS ok')->fetch_assoc();
        if ((int) ($row['ok'] ?? 0) !== 1) {
            throw new PluginControledepartOccupe(__('Un autre enregistrement est en cours. Recommencer dans quelques secondes.', 'controledepart'));
        }
        self::$depth   = 1;
        self::$lots    = [];
        self::$tirages = [];
        self::$tickets = [];
        self::$numeros = [];
        self::$fusions = [];
        self::$seuls   = [];
        self::$apres   = [];
        try {
            $DB->beginTransaction();
            try {
                $result = $action();
                foreach (array_keys(self::$tirages) as $tirages_id) {
                    self::completerTirage($tirages_id);
                }
                foreach (array_keys(self::$lots) as $lots_id) {
                    self::demander($lots_id);
                }
                self::demanderSeuls();
                $DB->commit();
            } catch (Throwable $e) {
                $DB->rollBack();
                throw $e;
            }
        } finally {
            self::$depth = 0;
            $DB->doQuery("SELECT RELEASE_LOCK($lock)");
        }

        [$after, $tickets, $numbers, $merged] = [self::$apres, array_keys(self::$tickets), self::$numeros, self::$fusions];
        [self::$apres, self::$tickets, self::$numeros, self::$fusions] = [[], [], [], []];
        foreach ($after as $callback) {
            self::sansErreur($callback);
        }
        // Les autres plugins peuvent suivre un ticket : RP crée la tâche de livraison quand tout est autorisé, corrige le numéro
        // d'un PC dans sa liste des matériels, et reporte une livraison qui attend sur le ticket gardé par une fusion.
        foreach ($tickets as $tickets_id) {
            self::sansErreur(static fn() => Plugin::doHook('controledepart_ticket', ['tickets_id' => $tickets_id, 'numeros' => $numbers[$tickets_id] ?? [], 'vers' => $merged[$tickets_id] ?? 0]));
        }
        return $result;
    }

    /** Fait tout ce que ferait l'action, règles comprises, puis l'annule : rien ne reste, aucun mail ne part. */
    public static function essayer(callable $action): void
    {
        $end = new RuntimeException();
        try {
            self::executer(static function () use ($action, $end): void {
                $action();
                throw $end;
            });
        } catch (RuntimeException $e) {
            if ($e !== $end) {
                throw $e;
            }
        }
    }

    /** Un mail qui ne part pas ne fait pas échouer une validation déjà enregistrée. */
    private static function sansErreur(callable $callback): void
    {
        try {
            $callback();
        } catch (Throwable $e) {
            PluginControledepartJournal::panne($e);
        }
    }

    private static function table(string $name): string
    {
        return PluginControledepartSchema::PREFIX . $name;
    }

    private static function now(): string
    {
        return date('Y-m-d H:i:s');
    }

    // ---- Lecture et écriture ----------------------------------------------------------------------------------

    /** @return array<string,mixed> fiche relue dans la base */
    public static function fiche(int $id): array
    {
        global $DB;
        $row = $DB->request(['FROM' => self::table('passages'), 'WHERE' => ['id' => $id]])->current();
        if ($row === null) {
            throw new PluginControledepartRefus(__("Cette fiche n'existe pas. Rouvrir la liste des contrôles.", 'controledepart'));
        }
        return $row;
    }

    /** @return array<string,mixed>|null */
    public static function ficheActive(string $code): ?array
    {
        global $DB;
        // GLPI cherche le mot « NULL » comme une absence de valeur : il trouverait une fiche terminée.
        return PluginControledepartCode::texte($code) === '' ? null : $DB->request(['FROM' => self::table('passages'), 'WHERE' => ['code_actif' => $code]])->current();
    }

    /** @return array<string,mixed> */
    public static function lot(int $id): array
    {
        global $DB;
        $row = $DB->request(['FROM' => self::table('lots'), 'WHERE' => ['id' => $id]])->current();
        if ($row === null) {
            throw new PluginControledepartRefus(__("Ce lot n'existe plus. Rouvrir la liste des lots.", 'controledepart'));
        }
        return $row;
    }

    /** @return array<int,array<string,mixed>> fiches d'un lot, sauf celles fermées sans départ ; un PC revenu compte une fois */
    public static function fichesDuLot(int $lots_id): array
    {
        global $DB;
        $rows = [];
        if ($lots_id > 0) {
            foreach ($DB->request(['FROM' => self::table('passages'), 'WHERE' => ['plugin_controledepart_lots_id' => $lots_id, 'NOT' => ['statut' => 'clos']], 'ORDER' => 'id']) as $row) {
                $rows[(int) $row['id']] = $row;
            }
        }
        return PluginControledepartDecision::actuelles($rows);
    }

    private static function ecrire(array &$f, array $values): void
    {
        global $DB;

        $values['date_mod'] = self::now();
        $DB->update(self::table('passages'), $values, ['id' => $f['id']]);
        if ($f['tickets_id'] > 0) {
            self::$tickets[(int) $f['tickets_id']] = true;
        }
        $f = $values + $f;
        if ($f['tickets_id'] > 0) {
            self::$tickets[(int) $f['tickets_id']] = true;
        }
    }

    private static function noter(array $f, string $action, string $message = '', array $data = []): void
    {
        PluginControledepartHistorique::ajouter(
            ['fiches_id' => $f['id'], 'lots_id' => $f['plugin_controledepart_lots_id'], 'tickets_id' => $f['tickets_id']],
            $action,
            $message,
            $data
        );
    }

    /** Change d'état. Une fiche qui n'attend plus quitte son tirage, qui est complété si besoin. */
    private static function changerStatut(array &$f, string $statut, array $values = []): void
    {
        $tirage = (int) $f['tirages_id'];
        $values += ['statut' => $statut];
        if (!in_array($statut, PluginControledepartPassage::ACTIFS, true)) {
            $values += ['code_actif' => null];
        }
        if ($statut !== 'valide') {
            $values += ['auto_valide' => 0];
            $values += ['tirages_id' => 0];
        }
        self::ecrire($f, $values);
        if ($tirage > 0) {
            self::$tirages[$tirage] = true;
        }
        if ($f['plugin_controledepart_lots_id'] > 0) {
            self::$lots[(int) $f['plugin_controledepart_lots_id']] = true;
        }
    }

    // ---- État d'une fiche --------------------------------------------------------------------------------------

    /** Tous les contrôles attendus sont-ils faits et bons ? */
    private static function complet(array $f): bool
    {
        if ($f['origine'] === 'sav' && $f['type_sortie'] !== 'envoi_constructeur') {
            return (int) $f['liste_ok'] === 1 && ($f['socle_ok'] === null ? !$f['socle_attendu'] : (int) $f['socle_ok'] === 1);
        }
        // Neuf, ou envoi chez le constructeur : le dernier contrôle gagne.
        return (int) ($f['liste_ok'] ?? $f['socle_ok']) === 1;
    }

    /** Un responsable doit-il regarder ce PC ? */
    private static function aValider(array $f): bool
    {
        return (int) $f['niveau_applique'] >= 3
            && $f['type_sortie'] !== 'envoi_constructeur'
            && PluginControledepartConfig::typeConcerne((string) $f['type_appareil']);
    }

    /** @param bool $auto un responsable vient de vérifier son propre PC : validé aussitôt */
    private static function evaluer(array &$f, bool $auto = false): void
    {
        $statut = !self::complet($f) ? 'en_preparation' : (self::aValider($f) ? 'a_verifier' : 'controle');
        if ($statut === 'a_verifier' && $auto) {
            // À l'heure du contrôle, qui peut arriver en retard : le PC est peut-être parti entre-temps.
            self::poserValidation($f, true, self::dernierControle($f));
            return;
        }
        if ($statut === $f['statut']) {
            return;
        }
        self::changerStatut($f, $statut, ['date_demande' => null, 'date_relance' => null]);
        if ($statut === 'a_verifier' && (int) $f['plugin_controledepart_lots_id'] === 0) {
            self::$seuls[(int) $f['id']] = true;
        }
    }

    /** Niveau de la fiche, posé à sa création, et quand son client ou son origine change. */
    private static function poserNiveau(array &$f): void
    {
        $level = PluginControledepartConfig::niveau((string) $f['origine'], $f['client_connu'] ? (int) $f['entities_id'] : null);
        self::ecrire($f, ['niveau' => $level, 'niveau_applique' => $level]);
    }

    /** Remet le PC en préparation : sa validation ne compte plus. */
    private static function annuler(array &$f, string $message, array $values = []): void
    {
        $was = $f['statut'];
        self::changerStatut($f, 'en_preparation', $values + [
            'users_id_valide' => 0, 'valide_par' => '', 'date_valide' => null, 'date_demande' => null, 'date_relance' => null, 'est_force' => 0,
        ]);
        self::noter($f, 'annulation', $message, ['avant' => $was]);
    }

    // ---- Contrôle saisi dans GLPI ------------------------------------------------------------------------------

    /**
     * Enregistre un contrôle fait dans GLPI : écran « Nouveau contrôle » ou rapport d'atelier.
     *
     * Clés de $c : fiches_id ou code (ou sans_numero), origine, tickets_id, entities_id, commande, quantite,
     * type_appareil, type_sortie, pc_ouvert, marque, modele, reponses, source (glpi, rapport), collegue (faire vérifier
     * par quelqu'un d'autre), refait (« Refaire le contrôle » : compte même si les réponses n'ont pas changé), attendre
     * (d'autres PC suivent : ne pas envoyer la demande tout de suite).
     *
     * @return array<string,mixed>|null la fiche ; null quand le niveau du client est « Rapport seul »
     */
    public static function controler(array $c): ?array
    {
        return self::executer(static function () use ($c): ?array {
            $users_id = (int) Session::getLoginUserID();
            $f        = self::ouvrir($c);
            if ($f === null) {
                return null;
            }
            if (($c['source'] ?? '') === 'rapport' && empty($c['refait']) && self::inchange($f, $c)) {
                // Rapport régénéré sans changement, par qui que ce soit : la fiche et sa validation restent.
                return $f;
            }
            $type    = in_array($c['type_appareil'] ?? '', PluginControledepartConfig::TYPES, true) ? $c['type_appareil'] : $f['type_appareil'];
            $sortie  = in_array($c['type_sortie'] ?? '', PluginControledepartPassage::SORTIES, true) ? $c['type_sortie'] : 'normal';
            $opened  = isset($c['pc_ouvert']) && $c['pc_ouvert'] !== '' ? (int) (bool) $c['pc_ouvert'] : null;
            if ($opened === null && $f['origine'] === 'sav' && $sortie !== 'envoi_constructeur') {
                throw new PluginControledepartRefus(sprintf(__('%s : répondre à la question « PC ouvert ? ».', 'controledepart'), $f['code']));
            }
            $values = ['type_appareil' => $type, 'type_sortie' => $sortie, 'pc_ouvert' => $opened];

            $boss    = (int) $f['niveau_applique'] >= 3 && PluginControledepartResponsable::est($users_id);
            $usage   = PluginControledepartListe::usagePour((string) $f['origine'], $sortie, $boss);
            $answers = $sortie === 'envoi_constructeur' ? [] : PluginControledepartListe::lireReponses($usage, $type, $c['reponses'] ?? []);
            $result  = PluginControledepartListe::resultat($answers);
            $print   = self::empreinte($usage, $sortie, $opened, $answers);

            self::ecrire($f, $values);
            self::enregistrerControle($f, [
                'source'    => $c['source'] ?? 'glpi',
                'nature'    => $boss ? 'responsable' : 'liste',
                'resultat'  => $result,
                'pc_ouvert' => $opened,
                'empreinte' => $print,
                'users_id'  => $users_id,
                'auteur'    => getUserName($users_id),
                'reponses'  => $answers,
                'ts'        => time(),
            ], $boss && empty($c['collegue']));
            if (!empty($c['attendre']) && $f['origine'] === 'sav') {
                unset(self::$lots[(int) $f['plugin_controledepart_lots_id']]);
            }
            return $f;
        });
    }

    /**
     * Les réponses reçues sont-elles celles du contrôle en vigueur ? Elles sont comparées à ce contrôle, pas à la liste de
     * la personne connectée : un responsable peut régénérer le rapport d'un technicien. Rien de reçu : rien de changé.
     */
    private static function inchange(array $f, array $c): bool
    {
        global $DB;

        if (!in_array($f['statut'], ['controle', 'a_verifier', 'valide', 'force'], true)) {
            return false;
        }
        $check = $DB->request([
            'FROM'  => self::table('controles'),
            'WHERE' => ['fiches_id' => $f['id'], 'en_vigueur' => 1, 'source' => ['glpi', 'rapport']],
            'ORDER' => 'id DESC',
            'LIMIT' => 1,
        ])->current();
        if ($check === null) {
            return false;
        }
        foreach (['type_appareil' => $f['type_appareil'], 'type_sortie' => $check['type_sortie']] as $key => $known) {
            if (($c[$key] ?? '') !== '' && $c[$key] !== $known) {
                return false;
            }
        }
        if (isset($c['pc_ouvert']) && $c['pc_ouvert'] !== '' && $check['pc_ouvert'] !== null && (int) (bool) $c['pc_ouvert'] !== (int) $check['pc_ouvert']) {
            return false;
        }
        $posted = is_array($c['reponses'] ?? null) ? $c['reponses'] : [];
        if ($posted === [] || $check['type_sortie'] === 'envoi_constructeur') {
            return true;
        }
        foreach ($DB->request(['FROM' => self::table('reponses'), 'WHERE' => ['controles_id' => $check['id']]]) as $row) {
            $line = is_array($posted[$row['code']] ?? null) ? $posted[$row['code']] : [];
            if (($line['reponse'] ?? '') !== $row['reponse'] || ($row['reponse'] === 'defaut' && trim((string) ($line['commentaire'] ?? '')) !== (string) $row['commentaire'])) {
                return false;
            }
        }
        return true;
    }

    /** Trouve la fiche active du PC, ou la crée. Null quand rien n'est à suivre (niveau 1). */
    private static function ouvrir(array $c): ?array
    {
        $origine    = ($c['origine'] ?? '') === 'sav' ? 'sav' : 'neuf';
        $tickets_id = $origine === 'sav' ? (int) ($c['tickets_id'] ?? 0) : 0;
        $entity     = isset($c['entities_id']) ? (int) $c['entities_id'] : null;

        if (!empty($c['fiches_id'])) {
            $f = self::fiche((int) $c['fiches_id']);
            if (!in_array($f['statut'], PluginControledepartPassage::ACTIFS, true)) {
                throw new PluginControledepartRefus(sprintf(__('La fiche du PC %s est terminée. Faire un nouveau contrôle.', 'controledepart'), $f['code']));
            }
            self::majDossier($f, $c, false);
            return $f;
        }

        $raw  = trim((string) ($c['code'] ?? ''));
        $code = PluginControledepartCode::nettoyer($raw);
        if ($raw === '' && !empty($c['sans_numero'])) {
            $f = null;
        } else {
            if (PluginControledepartCode::estBidon($code)) {
                throw new PluginControledepartRefus(($c['source'] ?? '') === 'rapport' && $code !== '' ? PluginControledepartCarte::fauxNumero($raw, (int) ($c['tickets_id'] ?? 0)) : ($code === ''
                    ? __('Scanner ou taper le numéro de série. Si le PC n\'en a pas, choisir « PC sans numéro ».', 'controledepart')
                    : sprintf(__('« %s » n\'est pas un vrai numéro de série. Relire l\'étiquette, ou choisir « PC sans numéro ».', 'controledepart'), $raw)));
            }
            if (mb_strlen($code) > PluginControledepartCode::MAX) {
                throw new PluginControledepartRefus(sprintf(__('Ce numéro dépasse %d caractères. Relire l\'étiquette.', 'controledepart'), PluginControledepartCode::MAX));
            }
            $f = self::ficheActive($code);
        }

        $before = null;
        if ($f !== null && $tickets_id > 0 && (int) $f['tickets_id'] > 0 && (int) $f['tickets_id'] !== $tickets_id) {
            $elsewhere = PluginControledepartTicket::dejaAilleurs($f, $tickets_id);
            if ($elsewhere !== '') {
                throw new PluginControledepartRefus($elsewhere);
            }
            self::fermerPassage($f, $tickets_id);
            [$before, $f] = [$f, null];
        }
        if ($f !== null) {
            if ($origine === 'sav' && $f['origine'] !== 'sav') {
                self::devenirSav($f, $tickets_id);
            }
            self::majDossier($f, $c, false);
            return $f;
        }
        if (PluginControledepartConfig::niveau($origine, $entity) < 2) {
            return null;
        }
        $f = self::creer($c, $origine, $tickets_id, $entity, $code !== '' ? $code : PluginControledepartCode::nouveauNumero(), $raw);
        if ($before !== null) {
            self::reprendreEnvois($f, $before);
        }
        return $f;
    }

    /**
     * PC revenu sur un nouveau ticket : l'outil l'a parfois contrôlé ou réinstallé avant la liste de ce ticket. Ces envois sont
     * arrivés sur l'ancienne fiche, encore ouverte, mais ils parlent de ce passage.
     */
    private static function reprendreEnvois(array &$f, array $before): void
    {
        global $DB;

        $end = self::finDuTicket((int) $before['tickets_id']) ?: self::dernierControle($before, ['glpi', 'rapport']);
        if ((int) $before['socle_ts'] <= $end) {
            return;
        }
        $DB->update(self::table('controles'), ['fiches_id' => $f['id']], ['fiches_id' => $before['id'], 'source' => 'socle', 'controle_ts' => ['>', $end]]);
        self::ecrire($f, array_intersect_key($before, array_flip(['socle_ok', 'socle_controle', 'socle_ts', 'socle_attendu', 'type_appareil'])));
        self::noter($f, $before['socle_attendu'] ? 'deploiement' : 'controle', __('Reçu avant l\'ouverture de cette fiche', 'controledepart'));
    }

    /** Heure de résolution d'un ticket ; 0 si elle n'est pas connue. */
    private static function finDuTicket(int $tickets_id): int
    {
        global $DB;
        $row = $tickets_id > 0 ? $DB->request(['SELECT' => ['solvedate', 'closedate'], 'FROM' => 'glpi_tickets', 'WHERE' => ['id' => $tickets_id]])->current() : null;
        return (int) strtotime((string) ($row['solvedate'] ?? $row['closedate'] ?? ''));
    }

    /** Le PC est revenu sur un autre ticket sans que son départ ait été enregistré : c'est un nouveau passage. */
    private static function fermerPassage(array $f, int $tickets_id): void
    {
        $reason = sprintf(__('Nouveau passage, ticket %d', 'controledepart'), $tickets_id);
        self::changerStatut($f, 'clos', ['cloture_motif' => $reason]);
        self::noter($f, 'cloture', $reason);
    }

    private static function creer(array $c, string $origine, int $tickets_id, ?int $entity, string $code, string $raw): array
    {
        global $DB;

        $now      = self::now();
        $material = PluginControledepartPassage::materielConnu($code);
        $values   = [
            'name'           => $code,
            'entities_id'    => $entity ?? PluginControledepartPassage::entiteParDefaut(),
            'client_connu'   => $entity === null ? 0 : 1,
            'code'           => $code,
            'code_actif'     => $code,
            'numero_brut'    => mb_substr($raw, 0, 255),
            // Numéro interne rescanné au passage suivant : il le reste.
            'numero_interne' => (int) ($raw === '' || !empty($c['numero_interne'])
                || countElementsInTable(self::table('passages'), ['code' => $code, 'numero_interne' => 1]) > 0),
            'origine'        => $origine,
            'statut'         => 'en_preparation',
            'tickets_id'     => $tickets_id,
            'type_appareil'  => 'autre',
            'itemtype'       => $material['itemtype'] ?? '',
            'items_id'       => $material['items_id'] ?? 0,
            'marque'         => $material['marque'] ?? '',
            'modele'         => $material['modele'] ?? '',
            'date_creation'  => $now,
            'date_mod'       => $now,
        ];
        $DB->insert(self::table('passages'), $values);
        $f = self::fiche($DB->insertId());
        self::poserNiveau($f);
        self::noter($f, 'creation', $origine === 'sav' && $tickets_id > 0 ? sprintf(__('Ticket %d', 'controledepart'), $tickets_id) : '');
        self::majDossier($f, $c, false, false);
        return $f;
    }

    /** Le PC neuf arrive en SAV avant d'être parti : même fiche, son contrôle est gardé. */
    private static function devenirSav(array &$f, int $tickets_id): void
    {
        self::quitterLot($f);
        // La liste « PC neuf » ne remplace pas celle du SAV.
        self::ecrire($f, ['origine' => 'sav', 'tickets_id' => $tickets_id, 'hors_lot' => 0, 'liste_ok' => null]);
        self::poserNiveau($f);
        self::noter($f, 'ticket', $tickets_id > 0
            ? sprintf(__('Le PC neuf passe en SAV, ticket %d', 'controledepart'), $tickets_id)
            : __('Le PC neuf passe en SAV', 'controledepart'));
        if (in_array($f['statut'], ['controle', 'a_verifier', 'valide', 'force'], true)) {
            self::annuler($f, __('Contrôle SAV à faire', 'controledepart'));
        }
    }

    /**
     * Client, bon de commande, ticket : range le PC dans son lot et repose son niveau si le client change.
     * Une clé absente de $c ne change rien.
     *
     * @param bool $evaluer faux quand un contrôle suit : c'est lui qui décidera de l'état
     */
    private static function majDossier(array &$f, array $c, bool $evaluer = true, bool $tracer = true): void
    {
        $values  = [];
        $changes = [];
        if (array_key_exists('entities_id', $c) && $c['entities_id'] !== null
            && ((int) $c['entities_id'] !== (int) $f['entities_id'] || !$f['client_connu'])) {
            $values += ['entities_id' => (int) $c['entities_id'], 'client_connu' => 1];
            $changes[] = sprintf(__('client : %s', 'controledepart'), PluginControledepartConfig::client((int) $c['entities_id']));
        } elseif (!empty($c['client_retire']) && $f['client_connu']) {
            $values += ['entities_id' => PluginControledepartPassage::entiteParDefaut(), 'client_connu' => 0];
            $changes[] = __('client à compléter', 'controledepart');
        }
        if (array_key_exists('commande', $c) && $c['commande'] !== null) {
            $order = PluginControledepartCode::commande($c['commande']);
            if (mb_strlen($order) > 64) {
                throw new PluginControledepartRefus(__('Le bon de commande dépasse 64 caractères. Le raccourcir.', 'controledepart'));
            }
            if ($order !== $f['commande']) {
                $values   += ['commande' => $order];
                $changes[] = $order === '' ? __('bon de commande retiré', 'controledepart') : sprintf(__('bon de commande : %s', 'controledepart'), $order);
            }
        }
        if ($f['origine'] === 'sav' && (int) ($c['tickets_id'] ?? 0) > 0 && (int) $f['tickets_id'] === 0) {
            $values   += ['tickets_id' => (int) $c['tickets_id']];
            $changes[] = sprintf(__('ticket %d', 'controledepart'), $c['tickets_id']);
        }
        foreach (['marque', 'modele'] as $field) {
            $text = PluginControledepartCode::texte($c[$field] ?? '');
            if ($text !== '' || (isset($c[$field]) && !empty($c['vider']))) {
                $values[$field] = $text;
            }
        }
        if (isset($values['entities_id']) || isset($values['commande'])) {
            $values['hors_lot'] = 0;
        }
        if ($values !== []) {
            self::ecrire($f, $values);
        }
        if (isset($values['entities_id']) && in_array($f['statut'], PluginControledepartPassage::ACTIFS, true)) {
            self::poserNiveau($f);
        }
        self::rangerDansLot($f);
        if ($changes !== [] && $tracer) {
            // Après le changement de lot : l'historique de l'ancien lot ne dit pas le nom du nouveau client.
            self::noter($f, 'dossier', ucfirst(implode(' ; ', $changes)));
        }
        if (isset($c['quantite']) && (int) $c['quantite'] > 0 && $f['origine'] === 'neuf' && (int) $f['plugin_controledepart_lots_id'] > 0
            && self::lot((int) $f['plugin_controledepart_lots_id'])['quantite'] === null) {
            self::poserQuantite((int) $f['plugin_controledepart_lots_id'], (int) $c['quantite']);
        }
        // Le niveau du nouveau client peut demander une validation, ou ne plus en demander. Une validation déjà donnée reste.
        if ($evaluer && in_array($f['statut'], ['controle', 'a_verifier'], true)) {
            self::evaluer($f);
        }
    }

    private static function empreinte(string $usage, string $sortie, ?int $opened, array $answers): string
    {
        return hash('sha256', json_encode([$usage, $sortie, $opened, array_map(
            static fn(array $a): array => [$a['code'], $a['reponse'], $a['commentaire'], $a['valeur'], (bool) $a['obligatoire']],
            $answers
        )]));
    }


    /** Garde le contrôle et ses réponses, puis met la fiche dans l'état qui en découle. */
    private static function enregistrerControle(array &$f, array $check, bool $auto = false): void
    {
        global $DB;

        $socle = $check['source'] === 'socle';
        $table = self::table('controles');
        $where = ['fiches_id' => $f['id'], 'en_vigueur' => 1];
        if ($f['origine'] === 'sav') {
            // SAV : la liste et le contrôle de Socle s'ajoutent, aucun ne remplace l'autre.
            $where['source'] = $socle ? 'socle' : ['glpi', 'rapport'];
        }
        $DB->update($table, ['en_vigueur' => 0], $where);
        $DB->insert($table, [
            'fiches_id'     => $f['id'],
            'source'        => $check['source'],
            'nature'        => $check['nature'],
            'externe_id'    => (string) ($check['externe_id'] ?? ''),
            'users_id'      => $check['users_id'],
            'auteur'        => mb_substr($check['auteur'], 0, 255),
            'resultat'      => $check['resultat'],
            'pc_ouvert'     => $check['pc_ouvert'],
            'type_sortie'   => $f['type_sortie'],
            'empreinte'     => $check['empreinte'],
            'applique'      => 1,
            'en_vigueur'    => 1,
            'date_controle' => date('Y-m-d H:i:s', $check['ts']),
            'controle_ts'   => $check['ts'],
            'date_creation' => self::now(),
        ]);
        $id = $DB->insertId();
        self::enregistrerReponses($id, $check['reponses']);

        $ok     = $check['resultat'] === 'conforme' ? 1 : 0;
        $values = ['date_controle' => date('Y-m-d H:i:s', $check['ts']), 'refus_motif' => '', 'refus_precision' => null, 'refus_par' => '', 'date_refus' => null];
        if ($f['origine'] === 'sav') {
            $values[$socle ? 'socle_ok' : 'liste_ok'] = $ok;
        } else {
            $values += $socle ? ['socle_ok' => $ok, 'liste_ok' => null] : ['liste_ok' => $ok, 'socle_ok' => null, 'socle_attendu' => 0];
        }
        if (!$socle || (int) $f['users_id_tech'] === 0 || $f['origine'] !== 'sav') {
            $values += ['users_id_tech' => $check['users_id'], 'tech_nom' => mb_substr($check['auteur'], 0, 255)];
        }

        $faults = array_filter($check['reponses'], static fn(array $a): bool => $a['reponse'] === 'defaut');
        $text   = $f['type_sortie'] === 'envoi_constructeur' ? __('Envoi chez le constructeur', 'controledepart')
            : ($ok === 1 ? __('Conforme', 'controledepart') : __('Non conforme', 'controledepart'));
        if ($faults !== []) {
            $text .= ' : ' . self::resumer(array_map(static fn(array $a): string => $a['libelle'] . ($a['commentaire'] !== '' ? ' (' . $a['commentaire'] . ')' : ''), $faults));
        }
        $was = $f['statut'];
        self::ecrire($f, $values);
        self::noter($f, 'controle', $text, ['controles_id' => $id, 'source' => $check['source']]);

        if (in_array($was, ['valide', 'force'], true)) {
            self::annuler($f, __('Contrôle refait', 'controledepart'));
        } elseif ($was === 'a_verifier') {
            // Contrôle refait pendant l'attente : le PC sort de la demande en cours, puis revient comme complément.
            self::changerStatut($f, 'en_preparation', ['date_demande' => null, 'date_relance' => null]);
        }
        if ((int) $f['plugin_controledepart_lots_id'] > 0) {
            // Même si son état ne change pas : un PC en défaut qui part chez le constructeur complète son lot.
            self::$lots[(int) $f['plugin_controledepart_lots_id']] = true;
        }
        self::evaluer($f, $auto);
    }

    /** Premiers défauts d'un contrôle, pour l'historique. Tous sont gardés avec les réponses. */
    private static function resumer(array $faults): string
    {
        $kept = [];
        $size = 0;
        foreach ($faults as $text) {
            $size += mb_strlen($text);
            if ($kept !== [] && $size > self::RESUME) {
                break;
            }
            $kept[] = $text;
        }
        $more = count($faults) - count($kept);
        return implode(' ; ', $kept) . ($more > 0 ? ' ; ' . sprintf(_n('… et %d autre', '… et %d autres', $more, 'controledepart'), $more) : '');
    }

    private static function enregistrerReponses(int $controles_id, array $answers): void
    {
        global $DB;
        foreach ($answers as $answer) {
            $DB->insert(self::table('reponses'), [
                'controles_id' => $controles_id,
                'rang'         => $answer['rang'],
                'code'         => $answer['code'],
                'libelle'      => $answer['libelle'],
                'obligatoire'  => (int) $answer['obligatoire'],
                'reponse'      => $answer['reponse'],
                'valeur'       => (string) $answer['valeur'],
                'commentaire'  => $answer['commentaire'],
                'auto'         => (int) $answer['auto'],
            ]);
        }
    }

    // ---- Lots -------------------------------------------------------------------------------------------------

    /** Neufs : même client et même bon de commande. SAV : même ticket. */
    private static function rangerDansLot(array &$f): void
    {
        global $DB;

        $current = (int) $f['plugin_controledepart_lots_id'];
        if ($f['origine'] === 'sav') {
            $key = (int) $f['tickets_id'] > 0 ? 'T|' . $f['tickets_id'] : null;
        } elseif ($f['commande'] === '' || $f['hors_lot']) {
            $key = null;
        } else {
            $key = 'C|' . ($f['client_connu'] ? (int) $f['entities_id'] : '?') . '|' . $f['commande'];
        }
        $lot = $current > 0 ? self::lot($current) : null;
        if ($key === null) {
            // Un lot fait à la main garde ses PC tant que leur client et leur bon de commande ne changent pas.
            if ($lot !== null && ($lot['cle'] !== null || (int) $lot['entities_id'] !== (int) $f['entities_id'] || (int) $lot['client_connu'] !== (int) $f['client_connu'])) {
                self::changerDeLot($f, 0);
            }
            return;
        }
        if ($lot !== null && $lot['cle'] === $key) {
            if ((int) $lot['entities_id'] !== (int) $f['entities_id']) {
                $DB->update(self::table('lots'), ['entities_id' => $f['entities_id'], 'client_connu' => $f['client_connu'], 'date_mod' => self::now()], ['id' => $lot['id']]);
            }
            return;
        }

        $target = $DB->request(['FROM' => self::table('lots'), 'WHERE' => ['cle' => $key]])->current();
        $new    = $target === null;
        if ($new) {
            $now = self::now();
            $DB->insert(self::table('lots'), [
                'name'          => $f['origine'] === 'sav' ? sprintf(__('Ticket %d', 'controledepart'), $f['tickets_id']) : $f['commande'],
                'entities_id'   => $f['entities_id'],
                'cle'           => $key,
                'genre'         => $f['origine'],
                'commande'      => $f['origine'] === 'sav' ? '' : $f['commande'],
                'client_connu'  => $f['client_connu'],
                'tickets_id'    => $f['origine'] === 'sav' ? $f['tickets_id'] : 0,
                'date_creation' => $now,
                'date_mod'      => $now,
            ]);
            $target = self::lot($DB->insertId());
        }
        if ($lot === null || $f['origine'] === 'sav') {
            self::changerDeLot($f, (int) $target['id']);
            return;
        }

        $found = $f['client_connu'] && $lot['cle'] === 'C|?|' . $f['commande'];
        $gone  = !$found ? [] : iterator_to_array($DB->request(['FROM' => self::table('passages'), 'WHERE' => ['plugin_controledepart_lots_id' => $lot['id'], 'statut' => 'parti', 'NOT' => ['id' => $f['id']]], 'ORDER' => 'id']), false);
        $count = $found && self::reprendreCompte($lot, $target, $new);
        self::changerDeLot($f, (int) $target['id']);
        // Client enfin connu : ceux du même bon déjà partis rejoignent le vrai lot, sinon il leur manquerait toujours un PC.
        foreach ($gone as $other) {
            self::ecrire($other, ['entities_id' => $f['entities_id'], 'client_connu' => 1]);
            self::changerDeLot($other, (int) $target['id']);
            self::noter($other, 'dossier', ucfirst(sprintf(__('client : %s', 'controledepart'), PluginControledepartConfig::client((int) $f['entities_id']))));
        }
        if ($count) {
            self::poserCompte((int) $target['id'], $lot);
        }
    }

    /**
     * Client enfin connu : la quantité et « Lot terminé » valent pour tout le bon de commande, ils suivent ses PC dans le vrai
     * lot, sauf si celui-ci a reçu les siens plus tard.
     *
     * @param bool $vide le vrai lot n'a encore aucun PC : il attend les mêmes
     * @return bool vrai quand le compte est à poser, une fois les PC déplacés, par poserCompte()
     */
    private static function reprendreCompte(array $lot, array $target, bool $vide): bool
    {
        global $DB;

        if ($lot['quantite'] === null && !$lot['termine']) {
            return false;
        }
        $newer = $lot['dossier_ts'] !== null && (int) $lot['dossier_ts'] > (int) $target['dossier_ts'];
        if (!$newer && ($target['quantite'] !== null || $target['termine'])) {
            return false;
        }
        $values = $newer ? ['dossier_ts' => $lot['dossier_ts'], 'dossier_recu' => $lot['dossier_recu']] : [];
        if ($vide) {
            $values += ['quantite' => $lot['quantite'], 'termine' => $lot['termine']];
        }
        if ($values !== []) {
            $DB->update(self::table('lots'), $values, ['id' => $target['id']]);
        }
        return !$vide;
    }

    private static function poserCompte(int $lots_id, array $lot): void
    {
        if ($lot['termine']) {
            self::fermerLot($lots_id, count(self::encoreLa((int) $lot['id'])));
        } else {
            self::poserQuantite($lots_id, max(count(self::fichesDuLot($lots_id)), (int) $lot['quantite']));
        }
    }

    /** @return array<int,array<string,mixed>> PC d'un lot pas encore partis */
    private static function encoreLa(int $lots_id): array
    {
        return array_filter(self::fichesDuLot($lots_id), static fn(array $f): bool => $f['statut'] !== 'parti');
    }

    /** @param bool $de_moins le lot quitté attend un PC de moins. Toujours vrai pour un lot terminé : son compte est arrêté. */
    private static function changerDeLot(array &$f, int $lots_id, bool $de_moins = false): void
    {
        $old    = (int) $f['plugin_controledepart_lots_id'];
        $tirage = (int) $f['tirages_id'];
        $values = ['plugin_controledepart_lots_id' => $lots_id, 'tirages_id' => $f['statut'] === 'a_verifier' ? 0 : $tirage];
        if ($old === 0 && $tirage === 0) {
            // Demandé seul, donc à regarder d'office : dans un lot, c'est le tirage qui décide.
            $values['a_regarder'] = 0;
        }
        if ($f['statut'] === 'a_verifier' && $f['origine'] === 'neuf') {
            // Sa demande repartira avec celle du lot : d'ici là, rien à rappeler.
            $values += ['date_demande' => null, 'date_relance' => null];
        }
        self::ecrire($f, $values);
        if ($f['statut'] === 'a_verifier' && $tirage > 0) {
            self::$tirages[$tirage] = true;
        }
        if ($lots_id > 0) {
            self::$lots[$lots_id] = true;
        } elseif ($f['statut'] === 'a_verifier') {
            self::$seuls[(int) $f['id']] = true;
        }
        if ($old > 0) {
            self::$lots[$old] = true;
            if ($de_moins || self::lot($old)['termine']) {
                self::unDeMoins($old, (string) $f['code']);
            }
            self::retirerLotVide($old);
        }
    }

    /** Le PC quitte son lot de neufs : un PC de moins est attendu. */
    private static function quitterLot(array &$f): void
    {
        if ((int) $f['plugin_controledepart_lots_id'] > 0) {
            self::changerDeLot($f, 0, true);
        }
    }

    /**
     * À appeler une fois le PC sorti. Un complément retiré ne fait pas baisser le compte sous le nombre de PC présents, et un PC
     * revenu a déjà compté dans ce lot : son premier départ y reste.
     */
    private static function unDeMoins(int $lots_id, string $code): void
    {
        global $DB;
        $lot = self::lot($lots_id);
        $rows = self::fichesDuLot($lots_id);
        if ($lot['quantite'] !== null && $lot['genre'] !== 'sav' && !in_array($code, array_column($rows, 'code'), true)) {
            $DB->update(self::table('lots'), ['quantite' => max(count($rows), (int) $lot['quantite'] - 1), 'date_mod' => self::now()], ['id' => $lots_id]);
        }
    }

    private static function retirerLotVide(int $lots_id): void
    {
        global $DB;
        if (countElementsInTable(self::table('passages'), ['plugin_controledepart_lots_id' => $lots_id]) === 0) {
            $DB->delete(self::table('lots'), ['id' => $lots_id]);
            $DB->delete(self::table('tirages'), ['lots_id' => $lots_id]);
            unset(self::$lots[$lots_id]);
        }
    }

    private static function poserQuantite(int $lots_id, int $quantite): void
    {
        global $DB;
        $lot = self::lot($lots_id);
        if ((int) $lot['quantite'] !== $quantite || $lot['termine']) {
            $DB->update(self::table('lots'), ['quantite' => $quantite, 'termine' => 0, 'date_mod' => self::now()], ['id' => $lots_id]);
            PluginControledepartHistorique::ajouter(['lots_id' => $lots_id], 'lot', sprintf(_n('%d PC attendu', '%d PC attendus', $quantite, 'controledepart'), $quantite));
        }
        self::$lots[$lots_id] = true;
    }

    /**
     * « Lot terminé » : le lot est fermé au nombre de PC présents.
     *
     * @param int $suivent PC du même bon encore dans leur ancien lot : l'outil corrige un PC à la fois, une seule demande part
     *                     pour tous. Ceux qui ne suivent pas ne sont plus attendus au rappel suivant : refermerLots().
     */
    private static function fermerLot(int $lots_id, int $suivent = 0): void
    {
        global $DB;
        $lot   = self::lot($lots_id);
        $count = count(self::fichesDuLot($lots_id)) + $suivent;
        if (!$lot['termine'] || (int) $lot['quantite'] !== $count) {
            $DB->update(self::table('lots'), ['quantite' => $count, 'termine' => 1, 'date_mod' => self::now()], ['id' => $lots_id]);
            PluginControledepartHistorique::ajouter(['lots_id' => $lots_id], 'lot', sprintf(_n('Lot terminé : %d PC', 'Lot terminé : %d PC', $count, 'controledepart'), $count));
        }
        self::$lots[$lots_id] = true;
    }

    /** Lots terminés qui attendent des PC jamais venus : refermés au nombre de PC présents, et la demande part. */
    public static function refermerLots(string $avant): void
    {
        self::executer(static function () use ($avant): void {
            global $DB;
            foreach (iterator_to_array($DB->request([
                'SELECT'     => ['l.id', 'l.quantite'],
                'DISTINCT'   => true,
                'FROM'       => self::table('lots') . ' AS l',
                'INNER JOIN' => [self::table('passages') . ' AS f' => ['ON' => ['f' => 'plugin_controledepart_lots_id', 'l' => 'id']]],
                'WHERE'      => ['l.termine' => 1, 'l.date_mod' => ['<', $avant], 'f.statut' => PluginControledepartPassage::ACTIFS],
            ]), false) as $lot) {
                if ((int) $lot['quantite'] > count(self::fichesDuLot((int) $lot['id']))) {
                    self::fermerLot((int) $lot['id']);
                }
            }
        });
    }

    // ---- Demande de validation et tirage ------------------------------------------------------------------------

    /** PC sans lot : chacun est à regarder. Un seul mail par client pour ceux d'une même action. */
    private static function demanderSeuls(): void
    {
        $sent = [];
        foreach (array_keys(self::$seuls) as $id) {
            $f = self::fiche($id);
            if ($f['statut'] === 'a_verifier' && (int) $f['plugin_controledepart_lots_id'] === 0 && (int) $f['niveau_applique'] >= 3) {
                self::ecrire($f, ['date_demande' => self::now(), 'date_relance' => null, 'a_regarder' => 1]);
                self::noter($f, 'demande');
                $sent[(int) $f['entities_id']][] = $id;
            }
        }
        foreach ($sent as $ids) {
            self::prevenir('demande', $ids);
        }
    }

    /** Fin d'action sur un lot : si tout ce qui est attendu est contrôlé, la demande part, une seule fois. */
    private static function demander(int $lots_id): void
    {
        global $DB;

        $lot = $DB->request(['FROM' => self::table('lots'), 'WHERE' => ['id' => $lots_id]])->current();
        if ($lot === null) {
            return;
        }
        $rows = self::fichesDuLot($lots_id);
        if ($lot['genre'] === 'sav') {
            $ready = array_filter($rows, static fn(array $f): bool => in_array($f['statut'], ['en_preparation', 'refuse'], true) && !PluginControledepartDecision::chezConstructeur($f)) === [];
        } else {
            $done  = count(array_filter($rows, static fn(array $f): bool => in_array($f['statut'], PluginControledepartPassage::CONTROLES, true) || PluginControledepartDecision::chezConstructeur($f)));
            $ready = $lot['quantite'] !== null && $done >= (int) $lot['quantite'];
        }
        if ($ready) {
            self::tirer($lot, $rows);
        }
    }

    /** Fige la demande et tire au hasard les PC à regarder, parmi ceux qui n'ont pas encore été demandés. */
    private static function tirer(array $lot, array $rows): bool
    {
        global $DB;

        $waiting = array_filter($rows, static fn(array $f): bool => $f['statut'] === 'a_verifier' && (int) $f['tirages_id'] === 0 && (int) $f['niveau_applique'] >= 3);
        if ($waiting === []) {
            return false;
        }
        $now    = self::now();
        $last   = $DB->request(['SELECT' => ['MAX' => 'numero AS numero'], 'FROM' => self::table('tirages'), 'WHERE' => ['lots_id' => $lot['id']]])->current();
        $number = (int) ($last['numero'] ?? 0) + 1;
        $DB->insert(self::table('tirages'), ['lots_id' => $lot['id'], 'numero' => $number, 'date_creation' => $now]);
        $tirage = $DB->insertId();
        foreach ($waiting as $f) {
            self::ecrire($f, ['tirages_id' => $tirage, 'date_demande' => $now, 'date_relance' => null]);
            self::noter($f, 'demande');
        }
        $chosen = self::completerTirage($tirage);
        PluginControledepartHistorique::ajouter(['lots_id' => $lot['id']], 'tirage', sprintf(
            __('Demande %1$d : %2$d PC, à regarder : %3$s', 'controledepart'),
            $number,
            count($waiting),
            $chosen === [] ? __('aucun', 'controledepart') : implode(', ', $chosen)
        ));
        self::prevenir('demande', array_map(intval(...), array_keys($waiting)));
        return true;
    }

    /**
     * Désigne les PC à regarder d'un tirage. Rappelée quand un PC en sort : il en reste toujours assez, et un PC déjà
     * désigné le reste, donc personne ne peut relancer le hasard.
     *
     * @return string[] numéros à regarder
     */
    private static function completerTirage(int $tirages_id): array
    {
        global $DB;

        $draw = $DB->request(['FROM' => self::table('tirages'), 'WHERE' => ['id' => $tirages_id]])->current();
        if ($draw === null || $draw['statut'] !== 'ouvert') {
            return [];
        }
        $rows = [];
        foreach ($DB->request(['FROM' => self::table('passages'), 'WHERE' => ['tirages_id' => $tirages_id, 'statut' => 'a_verifier'], 'ORDER' => 'id']) as $row) {
            $rows[(int) $row['id']] = $row;
        }
        if ($rows === []) {
            [$users_id, $name] = PluginControledepartHistorique::acteur();
            $validated = countElementsInTable(self::table('passages'), ['tirages_id' => $tirages_id, 'statut' => 'valide']) > 0;
            $DB->update(self::table('tirages'), ['statut' => $validated ? 'valide' : 'annule', 'users_id' => $users_id, 'auteur' => $name, 'date_fin' => self::now()], ['id' => $tirages_id]);
            return [];
        }

        $always = array_filter($rows, static fn(array $f): bool => (int) $f['pc_ouvert'] === 1 || $f['deja_refuse']);
        $chosen = array_keys($always);
        $lot    = self::lot((int) $draw['lots_id']);
        if ($lot['genre'] !== 'sav') {
            $others = array_diff_key($rows, $always);
            $count  = PluginControledepartConfig::get('lot_tous')
                ? count($others)
                : min(count($others), max((int) PluginControledepartConfig::get('lot_min'), (int) ceil(count($rows) * (int) PluginControledepartConfig::get('lot_pct') / 100)));
            $kept   = array_keys(array_filter($others, static fn(array $f): bool => (bool) $f['a_regarder']));
            $free   = array_values(array_diff(array_keys($others), $kept));
            for ($missing = $count - count($kept); $missing > 0 && $free !== []; $missing--) {
                $i      = random_int(0, count($free) - 1);
                $kept[] = $free[$i];
                array_splice($free, $i, 1);
            }
            $chosen = array_merge($chosen, $kept);
        }
        $names = [];
        foreach ($rows as $id => $f) {
            $look = in_array($id, $chosen, true);
            if ($look !== (bool) $f['a_regarder']) {
                self::ecrire($f, ['a_regarder' => (int) $look]);
            }
            if ($look) {
                $names[] = $f['code'];
            }
        }
        $DB->update(self::table('tirages'), ['nb' => count($rows), 'nb_regarder' => count($chosen)], ['id' => $tirages_id]);
        return $names;
    }

    /** @param int[] $ids fiches concernées, réunies dans un seul mail */
    private static function prevenir(string $event, array $ids, array $options = []): void
    {
        if ($ids !== []) {
            [$users_id, $name] = PluginControledepartHistorique::acteur();
            self::$apres[] = static fn() => PluginControledepartNotificationTargetPassage::envoyer($event, $ids, $options + ['users_id' => $users_id, 'auteur' => $name]);
        }
    }

    // ---- Décisions des responsables ------------------------------------------------------------------------------

    /** « Vérifier ceux qui sont là » : la demande part sans attendre le reste du lot. */
    public static function verifierMaintenant(int $lots_id): void
    {
        PluginControledepartResponsable::exiger();
        self::executer(static function () use ($lots_id): void {
            if (self::lot($lots_id)['termine']) {
                // « Ceux qui sont là » : un lot terminé n'attend plus les autres.
                self::fermerLot($lots_id);
            }
            if (!self::tirer(self::lot($lots_id), self::fichesDuLot($lots_id))) {
                throw new PluginControledepartRefus(__('Aucun PC de ce lot ne peut être vérifié maintenant. Attendre la fin de leur contrôle.', 'controledepart'));
            }
        });
    }

    /**
     * Valide un PC, ou tous les PC d'une demande.
     *
     * @param int                 $fiches_id un PC seul ou un PC de SAV ; 0 pour une demande entière
     * @param int                 $tirages_id
     * @param int[]               $vus       PC cochés « regardé »
     * @param array<int,array>    $petites   petite liste du responsable, pour ses propres PC : fiche => réponses
     * @return int nombre de PC validés
     */
    public static function valider(int $fiches_id, int $tirages_id, array $vus, array $petites = []): int
    {
        PluginControledepartResponsable::exiger();
        return self::executer(static function () use ($fiches_id, $tirages_id, $vus, $petites): int {
            global $DB;

            $me = (int) Session::getLoginUserID();
            if ($fiches_id > 0) {
                $f = self::fiche($fiches_id);
                self::exigerEnAttente($f);
                // SAV : chaque PC se valide seul, sans attendre les autres du ticket.
                if ($f['origine'] !== 'sav' && (int) $f['tirages_id'] === 0 && (int) $f['plugin_controledepart_lots_id'] > 0) {
                    throw new PluginControledepartRefus(__('Ce PC fait partie d\'un lot en cours. Ouvrir le lot pour vérifier les PC qui sont là.', 'controledepart'));
                }
                if ($f['origine'] !== 'sav' && (int) $f['tirages_id'] > 0
                    && countElementsInTable(self::table('passages'), ['tirages_id' => $f['tirages_id'], 'statut' => 'a_verifier']) > 1) {
                    throw new PluginControledepartRefus(__('Ce PC fait partie d\'un lot. Valider le lot, ou sortir ce PC du lot.', 'controledepart'));
                }
                $rows = [$f];
                $vus  = [$fiches_id];
            } else {
                $draw = $DB->request(['FROM' => self::table('tirages'), 'WHERE' => ['id' => $tirages_id]])->current();
                if ($draw === null) {
                    throw new PluginControledepartRefus(__("Cette demande n'existe plus. Rouvrir le lot.", 'controledepart'));
                }
                if ($draw['statut'] === 'valide') {
                    throw new PluginControledepartRefus(sprintf(__('Déjà validé par %1$s le %2$s.', 'controledepart'), $draw['auteur'], Html::convDateTime($draw['date_fin'])));
                }
                $rows = iterator_to_array($DB->request(['FROM' => self::table('passages'), 'WHERE' => ['tirages_id' => $tirages_id, 'statut' => 'a_verifier'], 'ORDER' => 'id']), false);
                if ($rows === []) {
                    throw new PluginControledepartRefus(__("Cette demande n'attend plus rien : ses PC ont changé d'état. Rouvrir le lot.", 'controledepart'));
                }
                $missing = [];
                foreach ($rows as $f) {
                    if ($f['a_regarder'] && !in_array((int) $f['id'], $vus, true)) {
                        $missing[] = $f['code'];
                    }
                }
                if ($missing !== []) {
                    throw new PluginControledepartRefus(sprintf(__('Il reste des PC à regarder : %s.', 'controledepart'), implode(', ', $missing)));
                }
            }

            foreach ($rows as $f) {
                $own = (int) $f['users_id_tech'] === $me;
                if ($own && ($f['a_regarder'] || $f['origine'] === 'sav' || $fiches_id > 0)) {
                    self::petiteListe($f, $petites[(int) $f['id']] ?? [], $me);
                }
            }
            foreach ($rows as $f) {
                self::poserValidation($f, (int) $f['users_id_tech'] === $me);
            }
            return count($rows);
        });
    }

    /** Le responsable vérifie son propre PC : sa petite liste est obligatoire, et gardée avec la fiche. */
    private static function petiteListe(array $f, array $posted, int $users_id): void
    {
        global $DB;

        try {
            $answers = PluginControledepartListe::lireReponses('responsable', (string) $f['type_appareil'], $posted);
        } catch (PluginControledepartRefus $e) {
            throw new PluginControledepartRefus($f['code'] . ' : ' . $e->getMessage(), 0, $e);
        }
        if (PluginControledepartListe::resultat($answers) !== 'conforme') {
            throw new PluginControledepartRefus(sprintf(__('%s : un défaut est noté. Corriger le PC, ou le refuser.', 'controledepart'), $f['code']));
        }
        $DB->insert(self::table('controles'), [
            'fiches_id'     => $f['id'],
            'source'        => 'glpi',
            'nature'        => 'responsable',
            'users_id'      => $users_id,
            'auteur'        => getUserName($users_id),
            'resultat'      => 'conforme',
            'pc_ouvert'     => $f['pc_ouvert'],
            'type_sortie'   => $f['type_sortie'],
            'applique'      => 1,
            // Relue avec la fiche, sans remplacer la liste du technicien.
            'en_vigueur'    => 0,
            'date_controle' => self::now(),
            'controle_ts'   => time(),
            'date_creation' => self::now(),
        ]);
        self::enregistrerReponses($DB->insertId(), $answers);
    }

    private static function exigerEnAttente(array $f): void
    {
        if ($f['statut'] === 'a_verifier') {
            return;
        }
        throw new PluginControledepartRefus(match ($f['statut']) {
            'valide' => sprintf(__('%1$s : déjà validé par %2$s le %3$s.', 'controledepart'), $f['code'], $f['valide_par'], Html::convDateTime($f['date_valide'])),
            'refuse' => sprintf(__('%1$s : déjà refusé par %2$s le %3$s.', 'controledepart'), $f['code'], $f['refus_par'], Html::convDateTime($f['date_refus'])),
            default  => sprintf(__('%1$s : cette fiche n\'attend pas de vérification (état : %2$s).', 'controledepart'), $f['code'], PluginControledepartPassage::statuts()[$f['statut']] ?? $f['statut']),
        });
    }

    /** @param int $ts heure de la validation ; 0 : maintenant */
    private static function poserValidation(array &$f, bool $auto, int $ts = 0): void
    {
        // Auto-validé : le contrôle peut venir d'un outil relié, sans personne connectée ici.
        [$users_id, $name] = $auto ? [(int) $f['users_id_tech'], (string) $f['tech_nom']] : PluginControledepartHistorique::acteur();
        self::changerStatut($f, 'valide', [
            'auto_valide'     => (int) $auto,
            'users_id_valide' => $users_id,
            'valide_par'      => $name,
            'date_valide'     => $ts > 0 ? date('Y-m-d H:i:s', $ts) : self::now(),
            'date_demande'    => $f['date_demande'] ?? self::now(),
            // La vérification est faite : un prochain passage repart de zéro.
            'a_regarder'      => 0,
        ]);
        self::noter($f, 'validation', $auto ? __('Auto-validé : le responsable a préparé ce PC', 'controledepart') : '');
    }

    /** Refuse un PC. Lot de neufs : tous ses PC en attente sont à recontrôler. SAV : ce PC seulement. */
    public static function refuser(int $fiches_id, int $motifs_id, string $precision = ''): int
    {
        PluginControledepartResponsable::exiger();
        $motif = array_column(PluginControledepartListe::motifs(), null, 'id')[$motifs_id] ?? null;
        if ($motif === null) {
            throw new PluginControledepartRefus(__('Choisir le motif du refus.', 'controledepart'));
        }
        $precision = PluginControledepartCode::texte($precision, 1000);
        if ($motif['avec_texte'] && $precision === '') {
            throw new PluginControledepartRefus(sprintf(__('Motif « %s » : préciser en quelques mots.', 'controledepart'), $motif['name']));
        }
        return self::executer(static function () use ($fiches_id, $motif, $precision): int {
            $f = self::fiche($fiches_id);
            self::exigerEnAttente($f);
            [, $name] = PluginControledepartHistorique::acteur();
            $rows = [$f['id'] => $f];
            if ($f['origine'] !== 'sav' && (int) $f['plugin_controledepart_lots_id'] > 0) {
                $rows += array_filter(
                    self::fichesDuLot((int) $f['plugin_controledepart_lots_id']),
                    static fn(array $row): bool => $row['statut'] === 'a_verifier'
                );
            }
            $people = [];
            foreach ($rows as $row) {
                $origin = (int) $row['id'] === $fiches_id;
                self::changerStatut($row, 'refuse', [
                    'liste_ok'        => null,
                    // SAV : le contrôle de Socle, déjà bon, n'est pas à refaire.
                    'socle_ok'        => $row['origine'] === 'sav' ? $row['socle_ok'] : null,
                    'deja_refuse'     => $origin ? 1 : $row['deja_refuse'],
                    'nb_refus'        => (int) $row['nb_refus'] + ($origin ? 1 : 0),
                    'refus_motif'     => $motif['name'],
                    'refus_precision' => $origin ? $precision : sprintf(__('Défaut trouvé sur %s, tout le lot est à recontrôler.', 'controledepart'), $f['code']),
                    'refus_par'       => $name,
                    'date_refus'      => self::now(),
                    'date_relance'    => null,
                ]);
                self::noter($row, 'refus', $motif['name'] . ($precision !== '' && $origin ? ' : ' . $precision : '')
                    . ($origin ? '' : ' (' . sprintf(__('défaut trouvé sur %s', 'controledepart'), $f['code']) . ')'), ['motif' => $motif['name'], 'origine' => $origin]);
                $people[(int) $row['users_id_tech']][] = (int) $row['id'];
            }
            if ($f['origine'] !== 'sav' && (int) $f['plugin_controledepart_lots_id'] > 0) {
                self::cloreTirages((int) $f['plugin_controledepart_lots_id'], $name);
            }
            foreach ($people as $users_id => $ids) {
                if ($users_id > 0) {
                    self::prevenir('refus', $ids, ['technicien' => $users_id, 'motif' => $motif['name'], 'precision' => $precision, 'defaut' => $f['code']]);
                }
            }
            return count($rows);
        });
    }

    /**
     * Noms des techniciens que GLPI ne connaît pas (outil relié sans compte associé) : aucun mail ne peut leur parvenir.
     *
     * @param int[] $ids
     * @return string[]
     */
    public static function sansCompte(array $ids): array
    {
        global $DB;
        $names = $ids === [] ? [] : array_column(iterator_to_array($DB->request([
            'SELECT' => 'tech_nom', 'DISTINCT' => true, 'FROM' => PluginControledepartPassage::getTable(),
            'WHERE'  => ['id' => $ids, 'users_id_tech' => 0, 'NOT' => ['tech_nom' => '']], 'ORDER' => 'tech_nom',
        ]), false), 'tech_nom');
        return array_map('strval', $names);
    }

    private static function cloreTirages(int $lots_id, string $name): void
    {
        global $DB;
        $DB->update(self::table('tirages'), ['statut' => 'refuse', 'users_id' => (int) Session::getLoginUserID(), 'auteur' => $name, 'date_fin' => self::now()],
            ['lots_id' => $lots_id, 'statut' => 'ouvert']);
    }

    /** Départ forcé : le PC peut partir sans validation. Motif et précision obligatoires, autres responsables prévenus. */
    public static function forcer(array $ids, string $motif, string $precision): int
    {
        PluginControledepartResponsable::exiger();
        $motif     = PluginControledepartCode::texte($motif);
        $precision = PluginControledepartCode::texte($precision, 1000);
        if ($motif === '' || $precision === '') {
            throw new PluginControledepartRefus(__('Départ forcé : indiquer le motif et la précision.', 'controledepart'));
        }
        return self::executer(static function () use ($ids, $motif, $precision): int {
            [$users_id, $name] = PluginControledepartHistorique::acteur();
            $done = [];
            foreach (array_unique($ids) as $id) {
                $f = self::fiche((int) $id);
                $now = PluginControledepartDecision::pourFiche($f);
                // Un PC validé dont le bon porte un autre numéro de série est arrêté lui aussi.
                $free = $now['autorise'] && !$now['avertissement'] && ($now['motif'] !== 'valide' || !PluginControledepartBon::different((int) $f['id']));
                if (!in_array($f['statut'], PluginControledepartPassage::ACTIFS, true) || $free) {
                    continue;
                }
                $was = $f['statut'];
                self::changerStatut($f, 'force', [
                    'est_force' => 1, 'force_motif' => $motif, 'force_precision' => $precision, 'users_id_valide' => $users_id,
                    'valide_par' => $name, 'date_valide' => self::now(), 'date_relance' => null,
                ]);
                self::noter($f, 'forcage', $motif . ' : ' . $precision, ['avant' => $was]);
                $done[] = (int) $f['id'];
            }
            if ($done === []) {
                throw new PluginControledepartRefus(__('Ce PC peut déjà partir, ou sa fiche est terminée : rien à forcer.', 'controledepart'));
            }
            self::prevenir('force', $done, ['motif' => $motif, 'precision' => $precision]);
            return count($done);
        });
    }

    /**
     * PC prêt à partir et jamais contrôlé : un responsable crée sa fiche et force son départ, sans donner de réponses
     * qu'il n'a pas vérifiées.
     *
     * @param array $c mêmes clés que controler(), sans réponses
     */
    public static function creerEtForcer(array $c, string $motif, string $precision): int
    {
        PluginControledepartResponsable::exiger();
        return self::executer(static function () use ($c, $motif, $precision): int {
            $f = self::ouvrir($c);
            if ($f === null || (int) $f['niveau_applique'] < 3) {
                throw new PluginControledepartRefus(__('Pour ce client, le départ est libre : rien à forcer.', 'controledepart'));
            }
            if (in_array($c['type_appareil'] ?? '', PluginControledepartConfig::TYPES, true)) {
                self::ecrire($f, ['type_appareil' => $c['type_appareil']]);
            }
            self::forcer([(int) $f['id']], $motif, $precision);
            return (int) $f['id'];
        });
    }

    /**
     * Ferme une fiche sans départ : PC installé sur place, mis au rebut, fiche créée par erreur… Ou celle d'un PC parti chez
     * le constructeur qui ne reviendra pas : son départ reste noté.
     */
    public static function clore(int $fiches_id, string $motif): void
    {
        PluginControledepartResponsable::exiger();
        $motif = PluginControledepartCode::texte($motif);
        if ($motif === '') {
            throw new PluginControledepartRefus(__('Indiquer pourquoi la fiche est fermée.', 'controledepart'));
        }
        self::executer(static function () use ($fiches_id, $motif): void {
            $f    = self::fiche($fiches_id);
            $gone = $f['statut'] === 'parti' && PluginControledepartDecision::envoyeConstructeur($f);
            if (!$gone) {
                self::exigerActive($f);
            }
            self::changerStatut($f, 'clos', ['cloture_motif' => $motif]);
            if ((int) $f['plugin_controledepart_lots_id'] > 0) {
                self::unDeMoins((int) $f['plugin_controledepart_lots_id'], (string) $f['code']);
            }
            self::noter($f, 'cloture', $motif);
        });
    }

    private static function exigerActive(array $f): void
    {
        if (!in_array($f['statut'], PluginControledepartPassage::ACTIFS, true)) {
            throw new PluginControledepartRefus(sprintf(__('La fiche du PC %s est déjà terminée.', 'controledepart'), $f['code']));
        }
    }

    /** Un responsable revient sur une validation ou un départ forcé : le PC est de nouveau à vérifier. */
    public static function annulerValidation(int $fiches_id, string $raison): void
    {
        PluginControledepartResponsable::exiger();
        $raison = PluginControledepartCode::texte($raison);
        if ($raison === '') {
            throw new PluginControledepartRefus(__('Indiquer pourquoi la validation est annulée.', 'controledepart'));
        }
        self::executer(static function () use ($fiches_id, $raison): void {
            $f = self::fiche($fiches_id);
            if (!in_array($f['statut'], ['valide', 'force'], true)) {
                throw new PluginControledepartRefus(__("Ce PC n'est pas validé : rien à annuler.", 'controledepart'));
            }
            self::annuler($f, $raison);
            self::evaluer($f);
        });
    }

    /** Sort un PC de son lot : départ en plusieurs fois, PC cassé. Il est alors validé à part. */
    public static function sortirDuLot(int $fiches_id): void
    {
        PluginControledepartResponsable::exiger();
        self::executer(static function () use ($fiches_id): void {
            $f = self::fiche($fiches_id);
            self::exigerActive($f);
            $lots_id = (int) $f['plugin_controledepart_lots_id'];
            if ($lots_id === 0 || $f['origine'] === 'sav') {
                throw new PluginControledepartRefus(__("Ce PC n'est pas dans un lot de PC neufs : rien à sortir. Recharger la page.", 'controledepart'));
            }
            $name = self::lot($lots_id)['name'];
            self::noter($f, 'lot', sprintf(__('Sorti du lot %s', 'controledepart'), $name));
            self::ecrire($f, ['hors_lot' => 1]);
            self::quitterLot($f);
        });
    }

    // ---- Lots, à la main -------------------------------------------------------------------------------------------

    public static function terminerLot(int $lots_id): void
    {
        self::executer(static function () use ($lots_id): void {
            $lot = self::lot($lots_id);
            if ($lot['genre'] === 'sav') {
                throw new PluginControledepartRefus(__('Un lot de SAV suit son ticket : il n\'y a rien à terminer.', 'controledepart'));
            }
            if ($lot['termine']) {
                throw new PluginControledepartRefus(__('Ce lot est déjà terminé. Pour attendre d\'autres PC, changer la quantité.', 'controledepart'));
            }
            self::fermerLot($lots_id);
        });
    }

    public static function changerQuantite(int $lots_id, int $quantite): void
    {
        self::executer(static function () use ($lots_id, $quantite): void {
            $lot     = self::lot($lots_id);
            $present = count(self::fichesDuLot($lots_id));
            if ($lot['genre'] === 'sav') {
                throw new PluginControledepartRefus(__('Un lot de SAV suit son ticket : pas de quantité à indiquer.', 'controledepart'));
            }
            if ($quantite < $present || $quantite > 100000) {
                throw new PluginControledepartRefus(sprintf(__('Le lot compte déjà %d PC. Indiquer ce nombre ou plus.', 'controledepart'), $present));
            }
            self::poserQuantite($lots_id, $quantite);
        });
    }

    /** Réunit des PC neufs sans bon de commande. */
    public static function regrouper(array $ids, string $name): int
    {
        return self::executer(static function () use ($ids, $name): int {
            global $DB;

            $rows = array_map(self::fiche(...), array_values(array_unique(array_map('intval', $ids))));
            if (count($rows) < 2) {
                throw new PluginControledepartRefus(__('Choisir au moins deux PC à regrouper.', 'controledepart'));
            }
            foreach ($rows as $f) {
                self::exigerActive($f);
                if ($f['origine'] !== 'neuf' || (int) $f['plugin_controledepart_lots_id'] > 0) {
                    throw new PluginControledepartRefus(sprintf(__('%s ne peut pas être regroupé : seuls les PC neufs sans lot le peuvent.', 'controledepart'), $f['code']));
                }
                if ((int) $f['entities_id'] !== (int) $rows[0]['entities_id'] || $f['client_connu'] !== $rows[0]['client_connu']) {
                    throw new PluginControledepartRefus(__('Ces PC ne sont pas tous au même client. Filtrer la liste par client, puis recommencer.', 'controledepart'));
                }
            }
            $now  = self::now();
            $name = PluginControledepartCode::texte($name);
            $DB->insert(self::table('lots'), [
                'name' => $name !== '' ? $name : sprintf(__('Lot du %s', 'controledepart'), Html::convDateTime($now)),
                'entities_id' => $rows[0]['entities_id'], 'client_connu' => $rows[0]['client_connu'], 'genre' => 'manuel',
                'quantite' => count($rows), 'termine' => 1, 'date_creation' => $now, 'date_mod' => $now,
            ]);
            $lots_id = $DB->insertId();
            foreach ($rows as $f) {
                // Un PC qui a un bon de commande reste ici : sans cela, le prochain contrôle le rendrait à son ancien lot.
                self::ecrire($f, ['hors_lot' => 1]);
                self::changerDeLot($f, $lots_id);
                self::noter($f, 'lot', __('Regroupé à la main', 'controledepart'));
            }
            return $lots_id;
        });
    }

    // ---- Dossier ---------------------------------------------------------------------------------------------------

    /** Corrige le client, le bon de commande, la marque ou le modèle. La validation reste. */
    public static function modifierDossier(int $fiches_id, array $values): void
    {
        self::executer(static function () use ($fiches_id, $values): void {
            $f = self::fiche($fiches_id);
            self::exigerActive($f);
            if ($f['origine'] === 'sav' && (int) $f['tickets_id'] > 0) {
                // Le client d'un SAV est celui du ticket.
                unset($values['entities_id'], $values['commande']);
            }
            // Une personne qui vide la marque ou le modèle les retire. Un outil relié qui ne les donne pas n'y touche pas.
            self::majDossier($f, $values + ['vider' => true]);
        });
    }

    /** Client connu ou corrigé pour tout un lot : la quantité, la demande en cours et les PC déjà partis suivent. */
    public static function completerClient(int $lots_id, int $entities_id): void
    {
        self::executer(static function () use ($lots_id, $entities_id): void {
            $lot = self::lot($lots_id);
            if ($lot['genre'] === 'sav') {
                throw new PluginControledepartRefus(__('Le client d\'un SAV est celui de son ticket. Changer l\'entité du ticket.', 'controledepart'));
            }
            self::changerClientDuLot($lot, $entities_id, '');
        });
    }

    /**
     * @param int|null $entities_id null : le client n'existe plus, il est à compléter
     * @param string   $nom         ancien nom du client, gardé pour aider à le compléter
     */
    private static function changerClientDuLot(array $lot, ?int $entities_id, string $nom): void
    {
        global $DB;

        $client = ['entities_id' => $entities_id ?? PluginControledepartPassage::entiteParDefaut(), 'client_connu' => $entities_id === null ? 0 : 1];
        $text   = $entities_id === null ? __('Client à compléter', 'controledepart') : sprintf(__('Client : %s', 'controledepart'), PluginControledepartConfig::client($entities_id));
        $key    = $lot['cle'] === null ? null : 'C|' . ($entities_id ?? '?') . '|' . $lot['commande'];
        if ($key === $lot['cle'] && (int) $lot['entities_id'] === $client['entities_id'] && (int) $lot['client_connu'] === $client['client_connu']) {
            return;
        }
        $rows = [];
        foreach ($DB->request(['FROM' => self::table('passages'), 'WHERE' => ['plugin_controledepart_lots_id' => $lot['id']], 'ORDER' => 'id']) as $row) {
            $rows[] = $row;
        }
        $target = $key === null ? null : $DB->request(['FROM' => self::table('lots'), 'WHERE' => ['cle' => $key]])->current();
        $count  = false;
        if ($target === null) {
            // Le lot garde ses PC, sa quantité et son tirage : seul le client change.
            $DB->update(self::table('lots'), $client + ['cle' => $key, 'date_mod' => self::now()], ['id' => $lot['id']]);
        } else {
            $count = self::reprendreCompte($lot, $target, false);
        }
        foreach ($rows as $f) {
            self::ecrire($f, $client + ($nom !== '' ? ['client_nom' => mb_substr($nom, 0, 255)] : []));
            if ($target !== null) {
                self::changerDeLot($f, (int) $target['id']);
            }
            self::noter($f, 'dossier', $text);
            if (in_array($f['statut'], PluginControledepartPassage::ACTIFS, true)) {
                self::poserNiveau($f);
                if (in_array($f['statut'], ['controle', 'a_verifier'], true)) {
                    self::evaluer($f);
                }
            }
        }
        if ($count) {
            self::poserCompte((int) $target['id'], $lot);
        }
        self::$lots[(int) ($target['id'] ?? $lot['id'])] = true;
    }

    /** Client supprimé de GLPI : ses PC attendent un autre client. Sans cela, plus personne ne pourrait les ouvrir. */
    public static function clientSupprime(int $entities_id, string $nom, int $remplacant = 0): void
    {
        global $DB;

        $where = ['entities_id' => $entities_id];
        if (countElementsInTable(self::table('passages'), $where) + countElementsInTable(self::table('lots'), $where) === 0) {
            return;
        }
        $client = $remplacant > 0 ? $remplacant : null;
        self::executer(static function () use ($DB, $where, $client, $nom): void {
            foreach (iterator_to_array($DB->request(['FROM' => self::table('lots'), 'WHERE' => $where + ['NOT' => ['genre' => 'sav']], 'ORDER' => 'id']), false) as $lot) {
                self::changerClientDuLot($lot, $client, $client === null ? $nom : '');
            }
            foreach (iterator_to_array($DB->request(['FROM' => self::table('passages'), 'WHERE' => $where, 'ORDER' => 'id']), false) as $f) {
                if ($client === null) {
                    self::ecrire($f, ['client_nom' => mb_substr($nom, 0, 255)]);
                }
                if (in_array($f['statut'], PluginControledepartPassage::ACTIFS, true)) {
                    self::majDossier($f, $client === null ? ['client_retire' => true] : ['entities_id' => $client]);
                } else {
                    self::ecrire($f, ['entities_id' => $client ?? PluginControledepartPassage::entiteParDefaut(), 'client_connu' => $client === null ? 0 : 1]);
                }
            }
            $DB->update(self::table('lots'), ['entities_id' => $client ?? PluginControledepartPassage::entiteParDefaut(), 'client_connu' => $client === null ? 0 : 1], $where);
        });
    }

    /** Numéro corrigé : ce n'est peut-être pas le PC qui a été vérifié, donc la validation tombe. */
    public static function changerNumero(int $fiches_id, string $raw): void
    {
        $code = PluginControledepartCode::nettoyer($raw);
        if (PluginControledepartCode::estBidon($code) || mb_strlen($code) > PluginControledepartCode::MAX) {
            throw new PluginControledepartRefus(sprintf(__('« %s » n\'est pas un vrai numéro de série. Relire l\'étiquette.', 'controledepart'), trim($raw)));
        }
        self::executer(static function () use ($fiches_id, $code, $raw): void {
            $f = self::fiche($fiches_id);
            self::exigerActive($f);
            if ($code === $f['code']) {
                return;
            }
            $other = self::ficheActive($code);
            if ($other !== null) {
                throw new PluginControledepartRefus(sprintf(__('Le numéro %s a déjà une fiche en cours. Ouvrir cette fiche, ou relire l\'étiquette.', 'controledepart'), $code));
            }
            global $DB;
            $old      = $f['code'];
            $material = PluginControledepartPassage::materielConnu($code);
            // Le contrôle de Socle, fait ou attendu, et la comparaison avec les bons valaient pour l'ancien numéro.
            self::ecrire($f, ['name' => $code, 'code' => $code, 'code_actif' => $code, 'numero_brut' => mb_substr(trim($raw), 0, 255), 'numero_interne' => 0,
                              'itemtype' => $material['itemtype'] ?? '', 'items_id' => $material['items_id'] ?? 0,
                              'socle_ok' => null, 'socle_controle' => null, 'socle_ts' => null, 'socle_attendu' => 0]);
            $DB->update(self::table('controles'), ['en_vigueur' => 0], ['fiches_id' => $f['id'], 'source' => 'socle']);
            $DB->update(self::table('bons'), ['comparaison' => ''], ['fiches_id' => $f['id']]);
            self::noter($f, 'numero', sprintf(__('%1$s devient %2$s', 'controledepart'), $old, $code), ['avant' => $old]);
            self::$numeros[(int) $f['tickets_id']][$old] = $code;
            self::reprendre($f, __('Numéro de série modifié', 'controledepart'));
        });
    }

    /** Le PC est à recontrôler. Le contrôle de Socle, lui, reste bon pour un SAV. */
    private static function reprendre(array &$f, string $raison): void
    {
        if (in_array($f['statut'], ['controle', 'a_verifier', 'valide', 'force'], true)) {
            self::annuler($f, $raison, ['liste_ok' => null] + ($f['origine'] === 'sav' ? [] : ['socle_ok' => null]));
        }
    }

    // ---- Départ -------------------------------------------------------------------------------------------------

    /**
     * Enregistre le départ de PC. Le départ a déjà eu lieu, ou vient d'être autorisé : il est toujours enregistré. S'il
     * n'était pas autorisé, les responsables sont prévenus.
     *
     * @param int[] $ids
     * @param array $c         source, mode, operateur, colis, transporteur, poste, date, evenement_id, code, forcage ;
     *                         sorties_id (départ déjà gardé sans fiche), sans_mail (l'appelant prévient lui-même)
     * @param array $decisions fiche => décision, quand la fiche seule ne dit pas tout (bon d'un autre PC, code inconnu)
     * @return array{partis:int[],non_autorises:int[],deja:int[]}
     */
    public static function enregistrerSortie(array $ids, array $c = [], array $decisions = []): array
    {
        return self::executer(static function () use ($ids, $c, $decisions): array {
            global $DB;

            $result = ['partis' => [], 'non_autorises' => [], 'deja' => []];
            $date   = $c['date'] ?? self::now();
            foreach (array_unique(array_map('intval', $ids)) as $id) {
                $f   = self::fiche($id);
                $was = $f['statut'];
                if ($was === 'parti' || ($was === 'clos' && $f['date_sortie'] !== null)) {
                    $result['deja'][] = $id;
                    continue;
                }
                $decision = $decisions[$id] ?? PluginControledepartDecision::pourFiche($f);
                if ($was === 'clos') {
                    // Fiche fermée sans départ, et le PC part quand même : elle reste fermée, son départ se voit.
                    self::ecrire($f, ['depart_non_controle' => $decision['autorise'] ? 0 : 1, 'date_sortie' => $date, 'sortie_mode' => (string) ($c['mode'] ?? '')]);
                } else {
                    self::changerStatut($f, 'parti', [
                        'statut_avant'        => $was,
                        'date_sortie'         => $date,
                        'sortie_mode'         => (string) ($c['mode'] ?? ''),
                        'depart_non_controle' => $decision['autorise'] ? 0 : 1,
                        'aurait_bloque'       => $decision['avertissement'] ? 1 : $f['aurait_bloque'],
                        'auto_valide'         => $f['auto_valide'],
                    ]);
                }
                if (isset($c['sorties_id'])) {
                    $DB->update(self::table('sorties'), ['fiches_id' => $id], ['id' => $c['sorties_id']]);
                } else {
                    $DB->insert(self::table('sorties'), self::ligneSortie($id, $c + ['code' => $f['code'], 'date' => $date], (bool) $decision['autorise']));
                }
                self::noter($f, 'depart', (string) ($c['detail'] ?? ''), ['avant' => $was]);
                $result['partis'][] = $id;
                if (!$decision['autorise']) {
                    self::noter($f, 'non_controle', $decision['message']);
                    $result['non_autorises'][] = $id;
                } elseif ($decision['avertissement']) {
                    self::noter($f, 'aurait_bloque', $decision['message']);
                }
            }
            if (empty($c['sans_mail'])) {
                self::prevenir('non_controle', $result['non_autorises'], ['precision' => (string) ($c['detail'] ?? '')]);
            }
            return $result;
        });
    }

    /** @return array<string,mixed> */
    private static function ligneSortie(int $fiches_id, array $c, bool $allowed): array
    {
        $text = static fn(string $key, int $max, string $default = ''): string => mb_substr((string) ($c[$key] ?? $default), 0, $max);
        return [
            'fiches_id'     => $fiches_id,
            'evenement_id'  => $text('evenement_id', 36),
            'source'        => $text('source', 16, 'glpi'),
            'mode'          => $text('mode', 20),
            'code'          => $text('code', 255),
            'colis'         => $text('colis', 255),
            'transporteur'  => $text('transporteur', 255),
            'operateur'     => $text('operateur', 255, PluginControledepartHistorique::acteur()[1]),
            'poste'         => $text('poste', 255),
            'autorisee'     => (int) $allowed,
            'forcage'       => empty($c['forcage']) ? null : json_encode($c['forcage'], JSON_UNESCAPED_UNICODE),
            'date_sortie'   => $c['date'] ?? self::now(),
            'date_creation' => self::now(),
        ];
    }

    /** Des PC jamais contrôlés viennent de partir : une fiche est créée pour que leur départ se voie. */
    private static function partiSansControle(array $rows, int $level, bool $free, string $message, array $context): array
    {
        $decisions = [];
        foreach ($rows as $f) {
            self::ecrire($f, ['niveau' => $level, 'niveau_applique' => $level]);
            $decisions[(int) $f['id']] = ['autorise' => $free, 'avertissement' => $free, 'motif' => 'inconnu', 'message' => $message, 'niveau' => $level];
        }
        return self::enregistrerSortie(array_keys($decisions), $context, $decisions);
    }

    /**
     * Départ d'une signature. Déjà faite, elle ne peut plus être refusée : si un autre enregistrement est en cours, ou en cas
     * de panne, la tâche automatique s'en charge.
     *
     * @param array $data fiches (PC qui partent), decisions (fiche => décision du moment, restés là compris), ticket et
     *                    niveau (ticket d'atelier sans fiche), contexte (comme enregistrerSortie)
     * @param bool  $later sans même essayer maintenant
     * @return array{partis:int[],non_autorises:int[],deja:int[],plus_tard:bool}
     */
    public static function enregistrerSignature(array $data, bool $later = false): array
    {
        $none = ['partis' => [], 'non_autorises' => [], 'deja' => [], 'plus_tard' => false];
        if ($data['fiches'] === [] && $data['decisions'] === [] && $data['ticket'] === 0) {
            return $none;
        }
        try {
            return $later ? self::departPlusTard($data) + $none : self::departSigne($data) + $none;
        } catch (Throwable $e) {
            PluginControledepartJournal::panne($e);
            return self::departPlusTard($data) + $none;
        }
    }

    private static function departPlusTard(array $data): array
    {
        $data['contexte'] += ['operateur' => PluginControledepartHistorique::acteur()[1]];
        self::aReprendre('depart', (int) $data['ticket'], 0, $data);
        return ['plus_tard' => true];
    }

    private static function departSigne(array $data): array
    {
        return self::executer(static function () use ($data): array {
            global $DB;

            $detail = (string) ($data['contexte']['detail'] ?? '');
            $result = self::enregistrerSortie($data['fiches'], $data['contexte'], $data['decisions']);
            // Restés là, ces PC auraient dû arrêter la signature.
            $stopped = [];
            foreach (array_diff_key($data['decisions'], array_flip($data['fiches'])) as $id => $one) {
                if ($one['autorise']) {
                    self::noterAuraitBloque([(int) $id], trim($detail . ' : ' . $one['message'], ' :'));
                } else {
                    $stopped[] = $one + ['fiche' => self::fiche((int) $id)];
                }
            }
            if ($stopped !== []) {
                self::signaler($stopped, $detail);
            }
            // Une seconde page de la même signature trouve la fiche déjà créée.
            $tickets_id = (int) $data['ticket'];
            $ticket     = $tickets_id > 0 && PluginControledepartTicket::reponseAttendue($tickets_id, null, true) > 0
                ? $DB->request(['SELECT' => 'entities_id', 'FROM' => 'glpi_tickets', 'WHERE' => ['id' => $tickets_id]])->current() : null;
            if ($ticket !== null) {
                $codes = PluginControledepartTicket::numerosConnus($tickets_id);
                $rows  = array_map(static fn(string $code): array => self::creer([], 'sav', $tickets_id, (int) $ticket['entities_id'], $code, $code), $codes)
                    ?: [self::creer([], 'sav', $tickets_id, (int) $ticket['entities_id'], PluginControledepartCode::nouveauNumero(), '')];
                $gone  = self::partiSansControle($rows, (int) $data['niveau'], $data['niveau'] <= 3, __('Aucun contrôle fait pour ce ticket d\'atelier.', 'controledepart'), $data['contexte']);
                foreach ($gone as $key => $ids) {
                    $result[$key] = array_merge($result[$key], $ids);
                }
            }
            return $result;
        });
    }

    /** Une signature vient d'être refusée : la trace dit laquelle, et pourquoi. */
    public static function noterRefusDepart(array $decisions, string $detail): void
    {
        self::executer(static function () use ($decisions, $detail): void {
            foreach ($decisions as $one) {
                self::noter($one['fiche'], 'refus_depart', ($detail !== '' ? $detail . ' : ' : '') . $one['message']);
            }
        });
    }

    /** Un document déjà signé apparaît pour des PC non validés : la fiche ne change pas, les responsables sont prévenus. */
    public static function signaler(array $decisions, string $detail): void
    {
        self::executer(static function () use ($decisions, $detail): void {
            foreach ($decisions as $one) {
                self::noter($one['fiche'], 'non_controle', $detail . ' : ' . $one['message']);
            }
            self::prevenir('non_controle', array_map(static fn(array $one): int => (int) $one['fiche']['id'], $decisions), ['precision' => $detail]);
        });
    }

    /** Départ libre au niveau 3 : la trace reste, comptée une fois par PC. */
    public static function noterAuraitBloque(array $ids, string $detail): void
    {
        self::executer(static function () use ($ids, $detail): void {
            foreach ($ids as $id) {
                $f = self::fiche((int) $id);
                if (!$f['aurait_bloque']) {
                    self::ecrire($f, ['aurait_bloque' => 1]);
                    self::noter($f, 'aurait_bloque', $detail);
                }
            }
        });
    }

    /** Client absent, colis revenu : la fiche reprend son état d'avant le départ. */
    public static function annulerDepart(int $fiches_id, string $raison): void
    {
        PluginControledepartResponsable::exiger();
        $raison = PluginControledepartCode::texte($raison);
        if ($raison === '') {
            throw new PluginControledepartRefus(__('Indiquer pourquoi le départ est annulé.', 'controledepart'));
        }
        self::executer(static function () use ($fiches_id, $raison): void {
            global $DB;

            $f = self::fiche($fiches_id);
            if ($f['statut'] !== 'parti') {
                throw new PluginControledepartRefus(__("Ce PC n'est pas noté comme parti.", 'controledepart'));
            }
            if (self::ficheActive((string) $f['code']) !== null) {
                throw new PluginControledepartRefus(sprintf(__('Le PC %s a déjà une nouvelle fiche en cours. Continuer sur cette fiche.', 'controledepart'), $f['code']));
            }
            $statut = in_array($f['statut_avant'], PluginControledepartPassage::ACTIFS, true) ? $f['statut_avant'] : 'en_preparation';
            // La règle du moment s'applique : le réglage a pu changer pendant le trajet.
            $level  = min((int) $f['niveau'], PluginControledepartConfig::niveau((string) $f['origine'], $f['client_connu'] ? (int) $f['entities_id'] : null));
            self::changerStatut($f, $statut, ['code_actif' => $f['code'], 'statut_avant' => '', 'date_sortie' => null, 'sortie_mode' => '', 'depart_non_controle' => 0, 'aurait_bloque' => 0,
                                              'niveau_applique' => $level, 'auto_valide' => $f['auto_valide'], 'date_demande' => null]);
            $DB->update(self::table('sorties'), ['annulee' => 1], ['fiches_id' => $fiches_id, 'annulee' => 0]);
            self::noter($f, 'retour', $raison);
            if (in_array($statut, ['controle', 'a_verifier'], true)) {
                self::evaluer($f);
                if ((int) $f['plugin_controledepart_lots_id'] === 0) {
                    self::$seuls[(int) $f['id']] = true;
                }
            }
        });
    }

    // ---- Réglages --------------------------------------------------------------------------------------------------

    /**
     * Le niveau d'une fiche ne monte jamais : le plus bas des deux s'applique, celui de sa création ou celui en vigueur.
     * Baisser un niveau libère les PC en attente, sans rien effacer. Sert aussi quand les types d'appareil concernés changent.
     */
    public static function recalculerNiveaux(): void
    {
        self::executer(static function (): void {
            global $DB;
            foreach ($DB->request(['FROM' => self::table('passages'), 'WHERE' => ['statut' => PluginControledepartPassage::ACTIFS], 'ORDER' => 'id']) as $f) {
                $level = min((int) $f['niveau'], PluginControledepartConfig::niveau((string) $f['origine'], $f['client_connu'] ? (int) $f['entities_id'] : null));
                $old   = (int) $f['niveau_applique'];
                if ($level !== $old) {
                    self::ecrire($f, ['niveau_applique' => $level]);
                    self::noter($f, 'niveau', sprintf(__('Niveau %1$d, avant : %2$d', 'controledepart'), $level, $old));
                }
                if (in_array($f['statut'], ['controle', 'a_verifier'], true)) {
                    self::evaluer($f);
                }
            }
        });
    }

    // ---- Outils reliés -------------------------------------------------------------------------------------------------

    /**
     * Contrôle reçu d'un outil relié. Les dates du message décident, jamais l'heure d'arrivée : un contrôle plus ancien que
     * le dernier connu est gardé sans effet. Le client et la commande suivent, à part, l'envoi le plus récent.
     *
     * @param array $m message vérifié par PluginControledepartMessage::controle()
     * @return array{applique:bool,origine:string,fiche:?array} fiche : null quand le client est au niveau 1
     */
    public static function recevoirControle(array $m): array
    {
        return self::executer(static function () use ($m): array {
            global $DB;

            $known = $DB->request([
                'SELECT'     => ['c.fiches_id', 'c.controle_ts'],
                'FROM'       => self::table('controles') . ' AS c',
                'INNER JOIN' => [self::table('passages') . ' AS f' => ['ON' => ['f' => 'id', 'c' => 'fiches_id']]],
                'WHERE'      => ['c.source' => 'socle', 'c.externe_id' => $m['controle_id'], 'f.code' => $m['code']],
                'ORDER'      => 'c.id DESC',
                'LIMIT'      => 1,
            ])->current();
            // Même contrôle, renvoyé sous un autre identifiant d'envoi : seul son dossier peut avoir changé.
            if ($known !== null && ($m['nature'] === 'dossier' || (int) $known['controle_ts'] === $m['termine'])) {
                return self::recevoirDossierSeul(self::fiche((int) $known['fiches_id']), $m);
            }
            $renamed = $known === null ? self::ficheRenommee($m['code'], $m['controle_id'], $m['nature'] === 'dossier' ? null : $m['termine']) : null;
            if ($renamed !== null) {
                return self::recevoirDossierSeul($renamed, $m);
            }
            if ($m['resultat'] === null) {
                throw PluginControledepartApiErreur::champ('controle.resultat', __('ce contrôle n\'est pas connu ici : envoyer ses points et son résultat.', 'controledepart'));
            }

            $f   = self::ficheActive($m['code']);
            $old = $f === null ? self::derniereFiche($m['code']) : self::ancienPassage($f, $m['termine']);
            if ($old !== null && ($f !== null || $m['nature'] === 'correction' || $m['termine'] < self::finDuPassage($old))) {
                $before = self::lotDe($old);
                self::garderControle($old, $m, __('Reçu après la fin de ce passage, sans effet', 'controledepart'));
                self::completerParti($old, $m);
                // La quantité vaut pour tout le lot, dont les autres PC sont peut-être encore là.
                self::recevoirQuantite($old, $m, $before);
                return ['applique' => false, 'origine' => $old['origine'], 'fiche' => $old];
            }
            $left   = $f === null ? self::sortieSansFiche($m['code'], $m['termine']) : null;
            $ticket = PluginControledepartTicket::atelierDuPc($m['code']);
            if ($ticket !== null && $left !== null && strtotime((string) $left['date_sortie']) < $ticket['date']) {
                // Contrôlé, puis parti, avant l'ouverture de ce ticket : c'était un PC neuf.
                $ticket = null;
            }
            $entity = $ticket !== null ? (int) $ticket['entities_id'] : ($m['entite_connue'] ? $m['entite'] : null);
            // Neuf : le dernier contrôle gagne, qu'il vienne d'ici ou de l'outil. SAV : la liste et ce contrôle s'ajoutent.
            $applies = $f === null || $m['termine'] >= ($f['origine'] === 'neuf' ? self::dernierControle($f) : (int) $f['socle_ts']);
            if ($f !== null && $ticket !== null && $applies && self::autrePassage($f, $ticket, $m['termine'])) {
                self::fermerPassage($f, (int) $ticket['id']);
                $f = null;
            }
            $new = $f === null;
            if ($new) {
                $origin = $ticket !== null ? 'sav' : 'neuf';
                if (PluginControledepartConfig::niveau($origin, $entity) < 2) {
                    return ['applique' => true, 'origine' => $origin, 'fiche' => null];
                }
                // Le client et le lot d'un SAV sont ceux de son ticket : pas de bon de commande.
                $f = self::creer(['commande' => $ticket !== null ? '' : $m['commande'], 'marque' => $m['marque'], 'modele' => $m['modele'], 'numero_interne' => $m['numero_interne']],
                    $origin, (int) ($ticket['id'] ?? 0), $entity, $m['code'], $m['brut']);
            } elseif ($ticket !== null && $applies && $f['origine'] !== 'sav') {
                self::devenirSav($f, (int) $ticket['id']);
                self::majDossier($f, ['entities_id' => $entity], false);
            }

            $before = self::lotDe($f);
            self::recevoirDossier($f, $m, !$applies);
            if ($applies) {
                $sav    = $f['origine'] === 'sav';
                $values = ['socle_controle' => $m['controle_id'], 'socle_ts' => $m['termine'], 'type_appareil' => $m['type_appareil']];
                // Le choix du technicien reste, sauf « envoi chez le constructeur » : l'outil dit que le PC en est revenu.
                $back = $sav && $f['type_sortie'] === 'envoi_constructeur' && $m['type_sortie'] !== 'envoi_constructeur' && $m['termine'] > self::dernierControle($f, ['glpi', 'rapport']);
                if (!$sav || $f['liste_ok'] === null || $back) {
                    $values['type_sortie'] = $m['type_sortie'];
                }
                if ($back) {
                    $values['liste_ok'] = null;
                }
                if (!$sav || $m['pc_ouvert'] === 1) {
                    $values['pc_ouvert'] = $m['pc_ouvert'];
                }
                self::ecrire($f, $values);
                $users_id = PluginControledepartCorrespondance::utilisateur($m['identifiant'], $m['technicien']);
                $own      = !$sav || in_array((int) $f['users_id_tech'], [0, $users_id], true);
                self::enregistrerControle($f, self::controleDuMessage($m, $users_id), $m['authentifie'] && $own && $users_id > 0 && PluginControledepartResponsable::est($users_id));
            } else {
                self::garderControle($f, $m, __('Plus ancien que le dernier contrôle, sans effet', 'controledepart'));
            }
            self::recevoirQuantite($f, $m, $before);
            $left ??= $new ? self::sortieSansFiche($m['code'], $m['termine']) : null;
            if ($left !== null) {
                self::reprendreSortie($f, $left);
            }
            return ['applique' => $applies, 'origine' => $f['origine'], 'fiche' => $f];
        });
    }

    /** @return array<string,mixed>|null lot d'une fiche, s'il y en a un */
    private static function lotDe(array $f): ?array
    {
        return (int) $f['plugin_controledepart_lots_id'] > 0 ? self::lot((int) $f['plugin_controledepart_lots_id']) : null;
    }

    /** @return array<string,mixed>|null dernière fiche de ce numéro, active ou non */
    private static function derniereFiche(string $code): ?array
    {
        global $DB;
        return $DB->request(['FROM' => self::table('passages'), 'WHERE' => ['code' => $code], 'ORDER' => 'id DESC', 'LIMIT' => 1])->current();
    }

    /** Heure du dernier contrôle en vigueur d'une fiche, début de réinstallation compris. */
    private static function dernierControle(array $f, array $sources = []): int
    {
        global $DB;
        $last = (int) ($DB->request(['SELECT' => ['MAX' => 'controle_ts AS ts'], 'FROM' => self::table('controles'),
            'WHERE' => ['fiches_id' => $f['id'], 'en_vigueur' => 1] + ($sources === [] ? [] : ['source' => $sources])])->current()['ts'] ?? 0);
        return $sources === [] ? max($last, (int) $f['socle_ts']) : $last;
    }

    /**
     * Passage déjà terminé auquel appartient un message daté de $ts : d'avant son départ, ou d'avant son dernier contrôle. Une
     * fiche fermée sans départ l'a parfois été après coup : l'heure de sa fermeture ne dit rien.
     *
     * @param array $actuelle fiche en cours du même PC
     */
    private static function ancienPassage(array $actuelle, int $ts): ?array
    {
        global $DB;
        foreach ($DB->request(['FROM' => self::table('passages'), 'WHERE' => ['code' => $actuelle['code'], 'NOT' => ['id' => $actuelle['id']]], 'ORDER' => 'id']) as $old) {
            $last = (int) ($DB->request(['SELECT' => ['MAX' => 'controle_ts AS ts'], 'FROM' => self::table('controles'),
                'WHERE' => ['fiches_id' => $old['id'], 'applique' => 1]])->current()['ts'] ?? 0);
            if ($ts < max($last, $old['date_sortie'] === null ? 0 : (int) strtotime($old['date_sortie']))) {
                return $old;
            }
        }
        return null;
    }

    /**
     * Le PC est-il revenu sur un autre ticket d'atelier ? Oui si ce ticket a été ouvert après le sien, déjà fini quand le message
     * a été fait. Un message plus ancien que les contrôles de la fiche n'en dit rien.
     */
    private static function autrePassage(array $f, array $ticket, int $ts): bool
    {
        global $DB;

        $own = (int) $f['tickets_id'];
        if ($f['origine'] !== 'sav' || $own === 0 || $own === $ticket['id'] || PluginControledepartTicket::estOuvert($own)) {
            return false;
        }
        $opened = $DB->request(['SELECT' => 'date', 'FROM' => 'glpi_tickets', 'WHERE' => ['id' => $own]])->current()['date'] ?? null;
        return $ts >= max(self::dernierControle($f), self::finDuTicket($own)) && $ticket['date'] >= (int) strtotime((string) $opened);
    }

    /**
     * Fiche dont le numéro a été corrigé ici, alors que l'outil garde l'ancien.
     *
     * @param int|null $ts heure du contrôle, s'il doit être le même
     */
    private static function ficheRenommee(string $code, string $controle_id, ?int $ts): ?array
    {
        global $DB;
        foreach ($DB->request([
            'SELECT'     => ['e.fiches_id', 'e.donnees'],
            'FROM'       => self::table('evenements') . ' AS e',
            'INNER JOIN' => [self::table('controles') . ' AS c' => ['ON' => ['c' => 'fiches_id', 'e' => 'fiches_id']]],
            'WHERE'      => ['e.action' => 'numero', 'c.source' => 'socle', 'c.externe_id' => $controle_id] + ($ts === null ? [] : ['c.controle_ts' => $ts]),
            'ORDER'      => 'e.id DESC',
        ]) as $row) {
            if ((json_decode((string) $row['donnees'], true)['avant'] ?? null) === $code) {
                return self::fiche((int) $row['fiches_id']);
            }
        }
        return null;
    }

    /** Seuls le client, le bon de commande, la quantité ou « Lot terminé » ont changé : la validation reste. */
    private static function recevoirDossierSeul(array $f, array $m): array
    {
        $applies = in_array($f['statut'], PluginControledepartPassage::ACTIFS, true);
        $before  = self::lotDe($f);
        if (!$applies) {
            self::noter($f, 'dossier', __('Reçu après la fin de ce passage, sans effet', 'controledepart'));
            self::completerParti($f, $m);
        } elseif (!self::recevoirDossier($f, $m, true)) {
            self::noter($f, 'dossier', __('Plus ancien que le dernier dossier reçu, sans effet', 'controledepart'));
            return ['applique' => false, 'origine' => $f['origine'], 'fiche' => $f];
        }
        // La quantité vaut pour tout le lot : elle compte même si ce PC est déjà parti.
        self::recevoirQuantite($f, $m, $before);
        return ['applique' => $applies, 'origine' => $f['origine'], 'fiche' => $f];
    }

    /**
     * PC parti avant que son client soit connu : il rejoint son lot, auquel il manquerait toujours un PC. Son état, lui, ne
     * change pas.
     */
    private static function completerParti(array &$f, array $m): void
    {
        if ($f['statut'] === 'parti' && $f['origine'] === 'neuf' && !$f['client_connu']) {
            self::recevoirDossier($f, $m, false);
        }
    }

    /**
     * Départ gardé sans fiche, d'après ce contrôle : numéro encore inconnu aux niveaux 1 et 2, ou fiche déjà partie.
     *
     * @return array<string,mixed>|null
     */
    private static function sortieSansFiche(string $code, int $termine): ?array
    {
        global $DB;
        foreach ($DB->request([
            'FROM'  => self::table('sorties'),
            'WHERE' => ['fiches_id' => 0, 'sans_pc' => 0, 'annulee' => 0, 'date_sortie' => ['>=', date('Y-m-d H:i:s', $termine)]],
            'ORDER' => ['date_sortie', 'id'],
        ]) as $row) {
            if (PluginControledepartCode::nettoyer($row['code']) === $code) {
                return $row;
            }
        }
        return null;
    }

    /** Le contrôle fait avant un départ arrive après lui : sa fiche, tout juste créée, suit ce départ, sinon le PC semblerait encore là. */
    private static function reprendreSortie(array &$f, array $row): void
    {
        // Le poste avait peut-être eu le droit de le laisser partir : c'est cette réponse qui compte.
        $level = (int) $f['niveau_applique'];
        $text  = __('Parti avant l\'arrivée de son contrôle', 'controledepart');
        self::enregistrerSortie([(int) $f['id']], ['mode' => $row['mode'], 'date' => $row['date_sortie'], 'sorties_id' => (int) $row['id'], 'detail' => $text], [(int) $f['id'] => [
            'autorise' => $row['autorisee'] || $level < 4, 'avertissement' => !$row['autorisee'] && $level === 3, 'motif' => 'inconnu', 'message' => $text, 'niveau' => $level,
        ]]);
        $f = self::fiche((int) $f['id']);
    }

    private static function controleDuMessage(array $m, int $users_id): array
    {
        return [
            'source'     => 'socle',
            'nature'     => $m['nature'] === 'correction' ? 'correction' : 'nouveau',
            'externe_id' => $m['controle_id'],
            'resultat'   => $m['resultat'],
            'pc_ouvert'  => $m['pc_ouvert'],
            'empreinte'  => '',
            'users_id'   => $users_id,
            'auteur'     => $users_id > 0 ? getUserName($users_id) : $m['technicien'],
            'reponses'   => $m['points'],
            'ts'         => $m['termine'],
        ];
    }

    /** Contrôle sans effet, trop ancien ou reçu après le départ : gardé avec la fiche, pour l'historique. */
    private static function garderControle(array $f, array $m, string $raison): void
    {
        global $DB;

        $check = self::controleDuMessage($m, 0);
        $DB->insert(self::table('controles'), [
            'fiches_id' => $f['id'], 'source' => $check['source'], 'nature' => $check['nature'], 'externe_id' => $check['externe_id'], 'auteur' => $check['auteur'],
            'resultat' => $check['resultat'], 'pc_ouvert' => $check['pc_ouvert'], 'type_sortie' => $m['type_sortie'], 'applique' => 0, 'en_vigueur' => 0,
            'date_controle' => date('Y-m-d H:i:s', $check['ts']), 'controle_ts' => $check['ts'], 'date_creation' => self::now(),
        ]);
        $id = $DB->insertId();
        self::enregistrerReponses($id, $check['reponses']);
        self::noter($f, 'controle_ancien', $raison, ['controles_id' => $id, 'source' => 'socle']);
    }

    /**
     * Le passage en cours a commencé à la création de la fiche, ou à un contrôle fait avant et reçu après. PC revenu sans départ
     * noté : à la fin de son ancien ticket, car sa fiche a suivi jusque-là.
     */
    private static function debutDuPassage(array $f): int
    {
        global $DB;
        $first = $DB->request(['SELECT' => ['MIN' => 'controle_ts AS ts'], 'FROM' => self::table('controles'), 'WHERE' => ['fiches_id' => $f['id']]])->current()['ts'] ?? null;
        $start = min((int) strtotime($f['date_creation']), (int) ($first ?? PHP_INT_MAX));
        $old   = $DB->request([
            'FROM'  => self::table('passages'),
            'WHERE' => ['code' => $f['code'], 'id' => ['<', $f['id']], 'statut' => 'clos', 'date_sortie' => null, 'tickets_id' => ['>', 0]],
            'ORDER' => 'id DESC',
            'LIMIT' => 1,
        ])->current();
        return $old === null ? $start : min($start, max(self::finDuTicket((int) $old['tickets_id']), self::dernierControle($old)));
    }

    /** Quand ce passage s'est-il terminé ? Départ, ou fermeture sans départ. */
    private static function finDuPassage(array $f): int
    {
        global $DB;

        $date = $f['date_sortie'] ?? $DB->request([
            'SELECT' => 'date_creation', 'FROM' => self::table('evenements'), 'WHERE' => ['fiches_id' => $f['id'], 'action' => 'cloture'], 'ORDER' => 'id DESC', 'LIMIT' => 1,
        ])->current()['date_creation'] ?? $f['date_mod'];
        return (int) strtotime((string) $date);
    }

    /**
     * Client et bon de commande : seul ce qui a changé depuis le dernier envoi est appliqué. Une valeur identique, même
     * vide, ne remplace donc pas ce qui a été complété ici.
     *
     * @return bool faux quand un envoi plus récent est déjà arrivé
     */
    private static function recevoirDossier(array &$f, array $m, bool $evaluer): bool
    {
        if ($f['dossier_ts'] !== null && $m['emis'] < (int) $f['dossier_ts']) {
            return false;
        }
        $old = json_decode((string) $f['dossier_recu'], true) ?: ['entite' => null, 'connue' => false, 'code' => null, 'nom' => null, 'commande' => ''];
        $new = ['entite' => $m['entite'], 'connue' => $m['entite_connue'], 'code' => $m['client_code'], 'nom' => $m['client_nom'], 'commande' => $m['commande']];
        $values = ['dossier_ts' => $m['emis'], 'dossier_recu' => json_encode($new, JSON_UNESCAPED_UNICODE)];
        foreach (['code', 'nom'] as $key) {
            if ($new[$key] !== $old[$key]) {
                $values['client_' . $key] = (string) $new[$key];
            }
        }
        self::ecrire($f, $values);

        $c = ['marque' => $m['marque'], 'modele' => $m['modele']];
        // Le client d'un SAV est celui de son ticket.
        if ($f['origine'] !== 'sav' || (int) $f['tickets_id'] === 0) {
            if ($new['entite'] !== $old['entite'] && ($new['connue'] || $old['connue'])) {
                $c += $new['connue'] ? ['entities_id' => $new['entite']] : ['client_retire' => true];
            }
            if ($new['commande'] !== $old['commande']) {
                $c['commande'] = $new['commande'];
            }
        }
        self::majDossier($f, $c, $evaluer);
        return true;
    }

    /**
     * Quantité attendue et « Lot terminé » : pour tout le lot, selon l'envoi le plus récent, et seulement si elles ont changé.
     *
     * @param array|null $avant lot de ce PC avant cet envoi : l'outil corrige un PC à la fois, les autres vont suivre
     */
    private static function recevoirQuantite(array $f, array $m, ?array $avant): void
    {
        global $DB;

        $lots_id = (int) $f['plugin_controledepart_lots_id'];
        $lot     = $lots_id > 0 ? self::lot($lots_id) : null;
        if ($lot === null || $lot['genre'] !== 'neuf' || $lot['commande'] !== $m['commande'] || ($lot['dossier_ts'] !== null && $m['emis'] < (int) $lot['dossier_ts'])) {
            return;
        }
        $old = json_decode((string) $lot['dossier_recu'], true) ?: ['quantite' => null, 'termine' => false];
        $new = ['quantite' => $m['quantite'], 'termine' => $m['lot_termine']];
        $DB->update(self::table('lots'), ['dossier_ts' => $m['emis'], 'dossier_recu' => json_encode($new)], ['id' => $lots_id]);
        $moved  = $avant !== null && (int) $avant['id'] !== $lots_id && $avant['genre'] === 'neuf';
        $others = $moved ? count(self::encoreLa((int) $avant['id'])) : 0;
        if ($moved && json_decode((string) $avant['dossier_recu'], true) === $new && count(self::fichesDuLot($lots_id)) === 1) {
            // Premier PC d'un nouveau lot, même compte envoyé : ce qui a été ajusté ici (lot terminé, PC sorti du lot) vaut toujours.
            // Les PC déjà partis, eux, restent dans l'ancien lot ; celui-ci, s'il est revenu, y a laissé son premier départ.
            $gone = count(array_filter(self::fichesDuLot((int) $avant['id']), static fn(array $one): bool => $one['statut'] === 'parti' && $one['code'] !== $f['code']));
            $new  = ['quantite' => $avant['quantite'] === null ? null : max(1, (int) $avant['quantite'] + self::sortisDuLot($avant) - $gone), 'termine' => (bool) $avant['termine']];
        }
        if ($new === $old && !($new['termine'] && $others > 0)) {
            return;
        }
        if ($new['termine']) {
            self::fermerLot($lots_id, $others);
        } elseif ($new['quantite'] !== null) {
            self::poserQuantite($lots_id, $new['quantite']);
        } else {
            $DB->update(self::table('lots'), ['quantite' => null, 'termine' => 0, 'date_mod' => self::now()], ['id' => $lots_id]);
            PluginControledepartHistorique::ajouter(['lots_id' => $lots_id], 'lot', __('Quantité retirée', 'controledepart'));
        }
    }

    /** PC sortis de ce lot à la main : si l'outil corrige leur client ou leur bon de commande, ils reviennent avec les autres. */
    private static function sortisDuLot(array $lot): int
    {
        return countElementsInTable(self::table('passages'), [
            'plugin_controledepart_lots_id' => 0, 'hors_lot' => 1, 'origine' => 'neuf', 'statut' => PluginControledepartPassage::ACTIFS,
            'commande' => $lot['commande'], 'entities_id' => $lot['entities_id'], 'client_connu' => $lot['client_connu'],
        ]);
    }

    /**
     * Le PC est réinstallé : ses contrôles d'avant ne valent plus. SAV : la liste déjà faite reste, il manque le nouveau
     * contrôle de l'outil.
     *
     * @return array{applique:bool,fiche:?array}
     */
    public static function recevoirDeploiement(string $code, int $date): array
    {
        return self::executer(static function () use ($code, $date): array {
            global $DB;

            $f   = self::ficheActive($code);
            $old = $f === null ? self::derniereFiche($code) : self::ancienPassage($f, $date);
            if ($f === null || $old !== null) {
                // PC inconnu, parti ou fiche fermée : rien à remettre en préparation.
                if ($old !== null) {
                    self::noter($old, 'deploiement', __('Reçu après la fin de ce passage, sans effet', 'controledepart'));
                }
                return ['applique' => false, 'fiche' => $f ?? $old];
            }
            $sav  = $f['origine'] === 'sav';
            $last = $sav ? max((int) $f['socle_ts'], self::debutDuPassage($f)) : self::dernierControle($f);
            if ($date < $last) {
                self::noter($f, 'deploiement', __('Plus ancien que le dernier contrôle, sans effet', 'controledepart'));
                return ['applique' => false, 'fiche' => $f];
            }
            $ticket = $sav ? PluginControledepartTicket::atelierDuPc($code) : null;
            if ($ticket !== null && self::autrePassage($f, $ticket, $date)) {
                self::fermerPassage($f, $ticket['id']);
                if (PluginControledepartConfig::niveau('sav', $ticket['entities_id']) < 2) {
                    return ['applique' => true, 'fiche' => null];
                }
                $f = self::creer([], 'sav', $ticket['id'], $ticket['entities_id'], $code, $code);
            }
            $where = ['fiches_id' => $f['id'], 'en_vigueur' => 1] + ($sav ? ['source' => 'socle'] : []);
            $DB->update(self::table('controles'), ['en_vigueur' => 0], $where);
            $values = ['socle_ok' => null, 'socle_attendu' => 1, 'socle_ts' => $date] + ($sav ? [] : ['liste_ok' => null]);
            self::noter($f, 'deploiement');
            if ($f['statut'] === 'en_preparation') {
                self::ecrire($f, $values);
            } else {
                self::annuler($f, __('PC réinstallé', 'controledepart'), $values);
            }
            return ['applique' => true, 'fiche' => $f];
        });
    }

    /**
     * Départ enregistré par un poste de scan. Il a déjà eu lieu : il est toujours gardé, même pour un code inconnu.
     *
     * @param array  $s     message vérifié par PluginControledepartMessage::sortie()
     * @param string $event identifiant de l'envoi
     * @return array{enregistres:int,deja_partis:int,alertes:int} nombres de PC
     */
    public static function recevoirSortie(array $s, string $event): array
    {
        return self::executer(static function () use ($s, $event): array {
            $forced = $s['forcage'];
            $detail = implode(', ', array_filter([
                $s['poste'] !== '' ? sprintf(__('Poste %s', 'controledepart'), $s['poste']) : __('Poste de scan', 'controledepart'),
                $s['operateur'],
                $s['transporteur'],
                $s['colis'] !== '' ? sprintf(__('colis %s', 'controledepart'), $s['colis']) : '',
                $forced === null ? '' : sprintf(__('départ forcé par %1$s (%2$s)', 'controledepart'), $forced['par'], implode(' : ', array_filter([$forced['motif'], $forced['precision']]))),
            ]));
            $context = array_intersect_key($s, array_flip(['mode', 'colis', 'transporteur', 'operateur', 'poste', 'forcage']))
                + ['source' => 'kiosque', 'evenement_id' => $event, 'date' => date('Y-m-d H:i:s', $s['date']), 'detail' => $detail, 'sans_mail' => true];
            if ($s['codes'] === []) {
                self::tracerSortie($context + ['code' => '', 'sans_pc' => 1]);
            }
            $codes = array_map(static fn(string $code): array => ['brut' => $code] + PluginControledepartEtat::chercher($code), $s['codes']);
            $isBon = static fn(array $one): bool => $one['type'] === 'bl' || $one['bon'] !== null;
            // Les bons en dernier : ils accompagnent souvent les PC scannés avec eux.
            usort($codes, static fn(array $a, array $b): int => $isBon($a) <=> $isBon($b));
            $bons = array_map(static fn(array $one): array => [$one['code'], $one['bon']], array_values(array_filter($codes, $isBon)));
            $pcs  = array_merge([], ...array_column(array_filter($codes, static fn(array $one): bool => !$isBon($one) && !$one['ambigu']), 'fiches'));
            $done = ['enregistres' => [], 'deja_partis' => [], 'alertes' => [], 'a_part' => []];
            foreach ($codes as $one) {
                $send = ['bons' => $bons, 'pcs' => $pcs, 'vus' => array_keys($done['enregistres'] + $done['deja_partis'])];
                foreach (self::sortieDuCode($one, $s['date'], $context + ['code' => $one['brut']], $send) as $key => $ids) {
                    $done[$key] += array_flip($ids);
                    if (!$isBon($one) && $key === 'enregistres') {
                        // Un PC jamais contrôlé vient d'avoir sa fiche : un bon du même envoi peut être le sien.
                        $pcs = array_merge($pcs, $ids);
                    }
                }
            }
            // Deux codes du même envoi peuvent désigner le même PC.
            $done['deja_partis'] = array_diff_key($done['deja_partis'], $done['enregistres']);
            if (self::refusPasse($context)) {
                // Le poste avait reçu un refus : même si chaque PC est validé, un responsable doit le voir.
                $done['alertes'] += $done['enregistres'];
            }
            // Un seul mail pour tout l'envoi.
            self::prevenir('non_controle', array_keys($done['alertes']), ['precision' => $detail]);
            $done['alertes'] += $done['a_part'];
            unset($done['a_part']);
            return array_map(count(...), $done);
        });
    }

    /** La personne a-t-elle passé outre un refus ? Oui, sauf si GLPI ne répondait pas. */
    private static function refusPasse(array $context): bool
    {
        return $context['forcage'] !== null && $context['forcage']['cause'] !== 'glpi_indisponible';
    }

    /**
     * @param array $seen réponse de PluginControledepartEtat::chercher(), avec le code « brut »
     * @param array $send l'envoi : « bons », comme pour PluginControledepartEtat::auDepart() ; « pcs », fiches scannées autrement
     *                    que par un bon ; « vus », fiches déjà comptées
     * @return array{enregistres:int[],deja_partis:int[],alertes:int[],a_part:int[]} fiches ; a_part : alertes déjà envoyées
     */
    private static function sortieDuCode(array $seen, int $date, array $context, array $send): array
    {
        $none   = ['enregistres' => [], 'deja_partis' => [], 'alertes' => [], 'a_part' => []];
        $code   = $seen['brut'];
        $rows   = array_map(self::fiche(...), $seen['fiches']);
        $active = array_values(array_filter($rows, static fn(array $f): bool => in_array($f['statut'], PluginControledepartPassage::ACTIFS, true)));

        if ($seen['ambigu']) {
            // Rien ne dit quel PC est parti : aucun n'est noté parti, un responsable s'en occupe.
            self::tracerSortie($context + ['autorisee' => 0]);
            $text  = sprintf(__('%1$s : code scanné « %2$s », qui désigne plusieurs clients ou dossiers. Noter le départ sur la bonne fiche.', 'controledepart'), $context['detail'], $code);
            $ids   = [];
            // Tous déjà partis, et la personne a passé outre le refus : un responsable doit aussi le voir.
            $about = $active === [] && self::refusPasse($context) ? $rows : $active;
            foreach (array_filter($about, static fn(array $f): bool => (int) $f['niveau_applique'] >= 3) as $f) {
                self::noter($f, 'non_controle', $text);
                $ids[] = (int) $f['id'];
            }
            self::prevenir('non_controle', $ids, ['precision' => $text]);
            return ['a_part' => $ids] + $none;
        }
        if ($rows === []) {
            return self::sortieInconnue($seen, $code, $context, $send) + $none;
        }
        if ($seen['par_ticket'] && array_intersect($seen['fiches'], $send['pcs']) !== []) {
            // Rien de lisible sur ce bon, mais un PC de son ticket est scanné avec lui : les autres PC du ticket ne partent pas.
            self::accompagner(array_filter($rows, static fn(array $f): bool => in_array((int) $f['id'], $send['pcs'], true)), $seen);
            return $none;
        }
        if ($seen['bon'] !== null) {
            self::garderBon($rows, $seen);
        }

        // Le PC est revenu, et a été contrôlé ou réinstallé depuis ce départ, arrivé en retard : sa nouvelle préparation continue.
        $late = array_filter($active, static fn(array $f): bool => max((int) strtotime((string) $f['date_controle']), (int) $f['socle_ts']) > $date + PluginControledepartMessage::AVANCE);
        foreach ($late as $f) {
            self::tracerSortie($context);
            self::noter($f, 'depart', sprintf(__('Départ du %s reçu en retard, avant le dernier contrôle : sans effet', 'controledepart'), Html::convDateTime($context['date'])));
        }
        // Un numéro de série désigne sa fiche, même fermée. Un bon ou une commande : les PC encore là.
        $gone  = array_filter($rows, static fn(array $f): bool => $f['statut'] === 'parti' || ($f['statut'] === 'clos' && $f['date_sortie'] !== null));
        $gone  = array_map('intval', array_column($gone, 'id'));
        $leave = array_values(array_filter(count($rows) === 1 ? $rows : $active, static fn(array $f): bool => !in_array((int) $f['id'], $gone, true) && !in_array($f, $late, true)));
        $alert = self::refusPasse($context) ? array_map('intval', array_column($late, 'id')) : [];
        if ($leave === []) {
            return ['deja_partis' => $gone, 'alertes' => $late === [] && array_intersect($seen['fiches'], $send['vus']) === [] ? self::sortieSansPc($rows, $context) : $alert] + $none;
        }
        $result = self::enregistrerSortie(array_column($leave, 'id'), $context, PluginControledepartEtat::auDepart($leave, $send['bons'], $date));
        return ['enregistres' => $result['partis'], 'deja_partis' => $gone, 'alertes' => array_merge($alert, $result['non_autorises'])] + $none;
    }

    /**
     * Code scanné au départ alors que tous ses PC sont déjà partis, ou que leurs fiches sont fermées : rien à compter, mais le
     * passage reste écrit. Les responsables sont prévenus si la personne a passé outre un refus, ou si aucun départ n'explique ce scan.
     *
     * @return int[] fiches à signaler
     */
    private static function sortieSansPc(array $rows, array $context): array
    {
        self::tracerSortie($context + ['autorisee' => 0]);
        $forced = self::refusPasse($context);
        $ids    = [];
        foreach ($rows as $f) {
            $closed = $f['statut'] === 'clos' && $f['date_sortie'] === null;
            $text   = $closed ? __('Code scanné au départ, alors que la fiche est fermée', 'controledepart') : __('Code scanné de nouveau au départ, PC déjà parti', 'controledepart');
            $alert  = $forced || ($closed && !PluginControledepartDecision::pourFiche($f)['autorise']);
            self::noter($f, $alert ? 'non_controle' : 'depart', $context['detail'] . ' : ' . $text);
            if ($alert) {
                $ids[] = (int) $f['id'];
            }
        }
        return $ids;
    }

    /**
     * Code qu'aucune fiche ne porte : un PC jamais contrôlé est parti. Au niveau 3 ou 4, sa fiche est créée pour le montrer.
     *
     * Un bon sans PC connu est d'abord celui des PC scannés avec lui, sauf s'ils sont à un autre client, ou s'il annonce un autre
     * numéro alors qu'un autre bon de l'envoi leur va.
     *
     * @param array $send l'envoi, comme pour sortieDuCode()
     */
    private static function sortieInconnue(array $seen, string $code, array $context, array $send): array
    {
        $bon = $seen['bon'];
        if ($bon !== null) {
            $rows = array_filter(array_map(self::fiche(...), array_values(array_unique($send['pcs']))), static fn(array $f): bool
                => (!$f['client_connu'] || self::memeClient((int) $f['entities_id'], (int) $bon['entities_id']))
                && (PluginControledepartEtat::comparer([$f], (string) $seen['code'], $bon)['resultat'] !== 'different'
                    || array_filter($send['bons'], static fn(array $b): bool => PluginControledepartEtat::comparer([$f], (string) $b[0], $b[1])['resultat'] !== 'different') === []));
            if ($rows !== []) {
                self::accompagner($rows, $seen);
                return [];
            }
        }
        $level = PluginControledepartEtat::niveauInconnu($bon === null ? null : (int) $bon['entities_id']);
        if ($level < 3) {
            self::tracerSortie($context);
            return [];
        }
        $fake  = $bon !== null || PluginControledepartCode::estBidon($seen['code']) || mb_strlen($seen['code']) > PluginControledepartCode::MAX;
        $f     = self::creer(['numero_interne' => $fake], 'neuf', 0, $bon === null ? null : (int) $bon['entities_id'], $fake ? PluginControledepartCode::nouveauNumero() : $seen['code'], $code);
        if ($bon !== null) {
            PluginControledepartBon::rattacher([(int) $f['id']], $bon['numero'], (int) $bon['surveys_id']);
        }
        $free   = $level === 3 || PluginControledepartConfig::enTransition();
        $result = self::partiSansControle([$f], $level, $free, __('Aucun contrôle connu pour ce PC.', 'controledepart'), $context);
        return ['enregistres' => $result['partis'], 'alertes' => $result['non_autorises']];
    }

    /** Même entité, ou l'une est au-dessus de l'autre : un bon est parfois au client, et le PC à l'un de ses sites. */
    private static function memeClient(int $a, int $b): bool
    {
        return $a === $b || in_array($a, getAncestorsOf('glpi_entities', $b), false) || in_array($b, getAncestorsOf('glpi_entities', $a), false);
    }

    /** Rattache un bon aux PC scannés avec lui, sauf s'il annonce un autre numéro. */
    private static function accompagner(array $rows, array $seen): void
    {
        $results = self::garderBon($rows, $seen);
        PluginControledepartBon::rattacher(array_keys($results, 'non_verifiable', true), (string) $seen['code'], (int) $seen['bon']['surveys_id']);
    }

    /**
     * Garde ce que dit de chaque PC un bon scanné au départ.
     *
     * @return array<int,string> fiche => comparaison
     */
    private static function garderBon(array $rows, array $seen): array
    {
        $results = array_map(static fn(array $one): string => $one[0], PluginControledepartEtat::comparer($rows, (string) $seen['code'], $seen['bon'])['fiches']);
        PluginControledepartBon::garder((string) $seen['code'], (int) $seen['bon']['surveys_id'], array_diff($results, ['non_verifiable']));
        return $results;
    }

    /** Passage au poste de scan sans départ de PC : colis sans PC, code libre au niveau 1 ou 2, code ambigu, PC déjà parti. */
    private static function tracerSortie(array $c): void
    {
        global $DB;
        $DB->insert(self::table('sorties'), self::ligneSortie(0, $c, (bool) ($c['autorisee'] ?? true)) + ['sans_pc' => (int) ($c['sans_pc'] ?? 0)]);
    }

    // ---- Tickets ---------------------------------------------------------------------------------------------------

    /** Ticket rouvert : ses PC pas encore partis sont à recontrôler. Pour les autres, c'est noté : ils reviennent peut-être. */
    public static function ticketRouvert(int $tickets_id): void
    {
        self::surTicket($tickets_id, static function (array $f): void {
            if ($f['statut'] === 'parti') {
                self::noter($f, 'rouvert', __('Après le départ. Si le PC revient : nouveau contrôle, sur une nouvelle fiche.', 'controledepart'));
            } else {
                self::reprendre($f, __('Ticket rouvert', 'controledepart'));
            }
        }, ['parti']);
    }

    /** Ticket changé d'entité : ses fiches actives suivent. */
    public static function ticketTransfere(int $tickets_id, int $entities_id): void
    {
        self::surTicket($tickets_id, static function (array $f) use ($entities_id): void {
            self::majDossier($f, ['entities_id' => $entities_id]);
        });
    }

    /** Ticket fusionné dans un autre : ses PC continuent sur le ticket gardé. */
    public static function ticketFusionne(int $tickets_id, int $garde): void
    {
        global $DB;

        $target = $DB->request(['SELECT' => 'entities_id', 'FROM' => 'glpi_tickets', 'WHERE' => ['id' => $garde]])->current();
        if ($target === null || $garde === $tickets_id || countElementsInTable(self::table('passages'), ['tickets_id' => $tickets_id]) === 0) {
            return;
        }
        self::executer(static function () use ($DB, $tickets_id, $garde, $target): void {
            self::$fusions[$tickets_id] = $garde;
            foreach (iterator_to_array($DB->request(['FROM' => self::table('passages'), 'WHERE' => ['tickets_id' => $tickets_id], 'ORDER' => 'id']), false) as $f) {
                self::ecrire($f, ['tickets_id' => $garde]);
                if (in_array($f['statut'], PluginControledepartPassage::ACTIFS, true)) {
                    self::majDossier($f, ['entities_id' => (int) $target['entities_id']]);
                }
                self::noter($f, 'ticket', sprintf(__('Ticket %1$d fusionné dans le ticket %2$d', 'controledepart'), $tickets_id, $garde));
            }
        });
    }

    /** @param string[] $aussi autres états concernés */
    private static function surTicket(int $tickets_id, callable $action, array $aussi = []): void
    {
        global $DB;

        $where = ['tickets_id' => $tickets_id, 'statut' => array_merge(PluginControledepartPassage::ACTIFS, $aussi)];
        if ($tickets_id <= 0 || countElementsInTable(self::table('passages'), $where) === 0) {
            return;
        }
        self::executer(static function () use ($DB, $where, $action): void {
            foreach (iterator_to_array($DB->request(['FROM' => self::table('passages'), 'WHERE' => $where, 'ORDER' => 'id']), false) as $f) {
                $action($f);
            }
        });
    }

    /** Ticket supprimé pour de bon : la fiche reste, avec son numéro. */
    public static function ticketPurge(int $tickets_id): void
    {
        global $DB;

        if (countElementsInTable(self::table('passages'), ['tickets_id' => $tickets_id]) === 0) {
            return;
        }
        self::executer(static function () use ($DB, $tickets_id): void {
            foreach (iterator_to_array($DB->request(['FROM' => self::table('passages'), 'WHERE' => ['tickets_id' => $tickets_id]]), false) as $f) {
                self::noter($f, 'ticket', sprintf(__('Ticket %d supprimé', 'controledepart'), $tickets_id));
                $DB->update(self::table('passages'), ['tickets_id' => 0], ['id' => $f['id']]);
            }
            // Le lot garde ses PC, sans ticket.
            $DB->update(self::table('lots'), ['tickets_id' => 0, 'cle' => null], ['cle' => 'T|' . $tickets_id]);
        });
    }

    /**
     * Départ, ou changement de ticket, que le plugin n'a pas pu suivre (autre enregistrement trop long, panne) : la tâche
     * automatique le reprend. Sans cela, un PC resterait validé après la réouverture de son ticket.
     */
    public static function aReprendre(string $action, int $tickets_id, int $cible = 0, array $donnees = []): void
    {
        global $DB;
        $DB->insert(self::table('reprises'), [
            'action' => $action, 'tickets_id' => $tickets_id, 'cible' => $cible, 'date_creation' => self::now(),
            'donnees' => $donnees === [] ? null : json_encode($donnees, JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR),
        ]);
    }

    public static function reprendreTickets(): int
    {
        global $DB;

        $done = 0;
        foreach (iterator_to_array($DB->request(['FROM' => self::table('reprises'), 'ORDER' => 'id', 'LIMIT' => 200]), false) as $row) {
            try {
                if ($row['action'] === 'depart') {
                    self::departSigne(json_decode((string) $row['donnees'], true, 32, JSON_THROW_ON_ERROR));
                } else {
                    PluginControledepartTicket::suivre((string) $row['action'], (int) $row['tickets_id'], (int) $row['cible']);
                }
            } catch (Throwable $e) {
                PluginControledepartJournal::panne($e);
                continue;
            }
            $DB->delete(self::table('reprises'), ['id' => $row['id']]);
            $done++;
        }
        return $done;
    }

    // ---- Relance ---------------------------------------------------------------------------------------------------

    /** SAV saisi « d'autres PC suivent » puis oublié : la demande part quand même. */
    public static function envoyerDemandesOubliees(string $avant): int
    {
        return self::executer(static function () use ($avant): int {
            global $DB;

            $sent = 0;
            foreach ($DB->request([
                'SELECT'     => 'f.plugin_controledepart_lots_id AS lots_id',
                'DISTINCT'   => true,
                'FROM'       => self::table('passages') . ' AS f',
                'INNER JOIN' => [self::table('lots') . ' AS l' => ['ON' => ['f' => 'plugin_controledepart_lots_id', 'l' => 'id']]],
                'WHERE'      => ['f.statut' => 'a_verifier', 'f.tirages_id' => 0, 'f.date_controle' => ['<', $avant], 'l.genre' => 'sav'],
            ]) as $row) {
                // Même si un autre PC du ticket n'est pas prêt : celui-ci peut être vérifié.
                $sent += (int) self::tirer(self::lot((int) $row['lots_id']), self::fichesDuLot((int) $row['lots_id']));
            }
            return $sent;
        });
    }

    /** @param int[] $ids */
    public static function marquerRelance(array $ids): void
    {
        if ($ids === []) {
            return;
        }
        self::executer(static function () use ($ids): void {
            foreach ($ids as $id) {
                $f = self::fiche((int) $id);
                self::ecrire($f, ['date_relance' => self::now()]);
                self::noter($f, 'relance');
            }
        });
    }
}
