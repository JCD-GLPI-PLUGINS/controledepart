<?php

if (!defined('GLPI_ROOT')) {
    die("Sorry. You can't access this file directly");
}

/**
 * Entrée des outils reliés (Socle, kiosque). Le contrat est dans docs/developpeur/api.md : ses champs ne changent pas ici
 * seuls, les autres outils doivent suivre.
 *
 * Pas de session ni d'utilisateur : une clé de liaison par outil, et l'historique porte le nom de la liaison.
 */
class PluginControledepartApi
{
    public const VERSION = 1;

    private const CORPS_MAX = 256 * 1024;

    /** Appels par minute : une clé, et les appels refusés avant même d'en reconnaître une, par adresse. */
    private const PAR_CLE   = 120;
    private const MAUVAISES = 30;

    private const LISTE_MAX = 50;

    /** Appel => méthode. */
    private const APPELS = ['ping' => 'GET', 'controles' => 'POST', 'evenements' => 'POST', 'etat' => 'GET', 'sorties' => 'POST', 'liste' => 'GET'];

    /** Répond à un appel, et termine. Toute réponse est du JSON, panne comprise. */
    public static function servir(string $appel): never
    {
        // Un avertissement de PHP ne doit pas casser le JSON.
        ob_start();
        // Mémoire ou temps dépassé : GLPI passe l'erreur à ce gestionnaire, et rendrait sinon une page web.
        set_exception_handler(static function (Throwable $e) use ($appel): void {
            $error = self::panne();
            PluginControledepartJournal::panne($e);
            self::journal($appel, $error, null);
            self::rendre(500, self::enErreur($error));
        });
        $liaison = null;
        $headers = [];
        try {
            $liaison         = self::ouvrir($appel, $headers);
            [$code, $answer] = self::repondre($appel, $liaison);
        } catch (Throwable $e) {
            $error = match (true) {
                $e instanceof PluginControledepartApiErreur => $e,
                $e instanceof PluginControledepartOccupe    => new PluginControledepartApiErreur(503, 'indisponible', $e->getMessage(), '', 5),
                default                                     => self::panne(),
            };
            if ($error->http === 500) {
                PluginControledepartJournal::panne($e);
            }
            $code   = $error->http;
            $answer = self::enErreur($error);
            if ($error->attendre > 0) {
                $headers['Retry-After'] = (string) $error->attendre;
            }
            self::journal($appel, $error, $liaison);
        }
        self::rendre($code, $answer, $headers);
    }

    private static function panne(): PluginControledepartApiErreur
    {
        return new PluginControledepartApiErreur(500, 'erreur_interne', __('Erreur dans GLPI. L\'envoi sera refait. Si cela dure, prévenir un administrateur de GLPI.', 'controledepart'));
    }

    private static function enErreur(PluginControledepartApiErreur $error): array
    {
        return ['ok' => false, 'error' => $error->erreur, 'message' => $error->getMessage()] + ($error->champ !== '' ? ['champ' => $error->champ] : []);
    }

    private static function rendre(int $code, array $answer, array $headers = []): never
    {
        while (ob_get_level() > 0 && ob_end_clean());
        header('Content-Type: application/json; charset=UTF-8');
        header('Cache-Control: no-store');
        header('X-Content-Type-Options: nosniff');
        foreach ($headers as $name => $value) {
            header("$name: $value");
        }
        // En dernier : PHP remplace le code par 401 dès qu'il voit l'en-tête WWW-Authenticate.
        http_response_code($code);
        echo json_encode($answer, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_INVALID_UTF8_SUBSTITUTE);
        exit;
    }

    /** Refus : une ligne, sans clé ni contenu. Les appels refusés en masse n'en écrivent pas d'autre. */
    private static function journal(string $appel, PluginControledepartApiErreur $error, ?array $liaison): void
    {
        if ($error->http !== 429) {
            PluginControledepartJournal::noter(sprintf('%s | %s | %d %s%s', $liaison['name'] ?? '-', $appel, $error->http, $error->erreur, $error->champ !== '' ? ' (' . $error->champ . ')' : ''));
        }
    }

    /** Date de la base, en ISO 8601 avec fuseau. */
    public static function date(?string $date): ?string
    {
        return $date === null ? null : date('c', (int) strtotime($date));
    }

    // ---- Accès -------------------------------------------------------------------------------------------------------

    /** Méthode, limites, clé et droit. @return array<string,mixed> liaison */
    private static function ouvrir(string $appel, array &$headers): array
    {
        global $DB;

        $method  = self::APPELS[$appel];
        $address = substr(hash('sha256', (string) \Glpi\Toolbox\IPUtilities::getClientIP()), 0, 32);
        if ($_SERVER['REQUEST_METHOD'] !== $method) {
            self::compter('refus:' . $address, self::MAUVAISES);
            $headers['Allow'] = $method;
            throw new PluginControledepartApiErreur(405, 'methode_invalide', sprintf(__('Cet appel se fait en %s.', 'controledepart'), $method));
        }
        // Plusieurs outils partagent souvent une adresse (proxy) : une clé reconnue n'est jamais freinée par les refus des autres.
        $keys = self::cles();
        $row  = null;
        foreach ($keys as $key) {
            $found = PluginControledepartLiaison::parCle($key);
            if ($found !== null && ($row === null || $found['is_active'])) {
                $row = $found;
            }
            if ($row !== null && $row['is_active']) {
                break;
            }
        }
        if ($row === null) {
            self::compter('refus:' . $address, self::MAUVAISES);
            $headers['WWW-Authenticate'] = 'Bearer';
            throw $keys === []
                ? new PluginControledepartApiErreur(401, 'cle_absente', __('Aucune clé de liaison reçue. Coller la clé dans les réglages de l\'outil.', 'controledepart'))
                : new PluginControledepartApiErreur(401, 'cle_invalide', __('Clé de liaison inconnue. En créer une dans Contrôle départ, puis la coller dans l\'outil.', 'controledepart'));
        }
        if (!$row['is_active']) {
            throw new PluginControledepartApiErreur(403, 'liaison_desactivee', __('Cette clé a été révoquée. En créer une autre dans Contrôle départ, puis la coller dans l\'outil.', 'controledepart'));
        }
        self::compter('liaison:' . $row['id'], self::PAR_CLE);
        PluginControledepartHistorique::auNomDe((string) $row['name']);
        if ($row['date_dernier'] === null || strtotime($row['date_dernier']) < time() - 60) {
            $DB->update(PluginControledepartSchema::PREFIX . 'liaisons', ['date_dernier' => date('Y-m-d H:i:s')], ['id' => $row['id']]);
        }
        if ($appel !== 'ping' && !in_array($appel, PluginControledepartLiaison::DROITS[$row['type']] ?? [], true)) {
            throw new PluginControledepartApiErreur(403, 'droit_manquant', sprintf(__('Une clé « %s » ne donne pas accès à cet appel.', 'controledepart'), $row['type']));
        }
        return $row;
    }

    /** @return string[] clés présentées : en-tête Authorization, puis en-tête de secours */
    private static function cles(): array
    {
        $keys = [];
        foreach (['HTTP_AUTHORIZATION', 'REDIRECT_HTTP_AUTHORIZATION'] as $name) {
            if (preg_match('/^Bearer\s+(\S+)$/i', trim((string) ($_SERVER[$name] ?? '')), $found) === 1) {
                $keys[] = $found[1];
            }
        }
        $keys[] = trim((string) ($_SERVER['HTTP_X_CONTROLEDEPART_KEY'] ?? ''));
        return array_values(array_unique(array_filter($keys, static fn(string $k): bool => $k !== '' && strlen($k) <= 200)));
    }

    /** Compte un appel dans la minute en cours. */
    private static function compter(string $key, int $max): void
    {
        global $DB;

        $table  = PluginControledepartSchema::PREFIX . 'appels';
        $minute = intdiv(time(), 60);
        // Une seule requête : deux appels au même instant comptent pour deux.
        $DB->doQuery("INSERT INTO `$table` (`cle`, `minute`, `nombre`) VALUES (" . $DB->quote($key) . ", $minute, 1) ON DUPLICATE KEY UPDATE `nombre` = `nombre` + 1");
        $count = (int) ($DB->request(['SELECT' => 'nombre', 'FROM' => $table, 'WHERE' => ['cle' => $key, 'minute' => $minute]])->current()['nombre'] ?? 0);
        if ($count === 1) {
            $DB->delete($table, ['minute' => ['<', $minute - 5]]);
        }
        if ($count > $max) {
            $wait = 60 - time() % 60;
            throw new PluginControledepartApiErreur(429, 'trop_appels', sprintf(__('Trop d\'appels. Réessayer dans %d secondes.', 'controledepart'), $wait), '', $wait);
        }
    }

    // ---- Appels -------------------------------------------------------------------------------------------------------

    /** @return array{0:int,1:array<string,mixed>} [code HTTP, réponse] */
    private static function repondre(string $appel, array $liaison): array
    {
        $param = static fn(string $name): string => is_string($_GET[$name] ?? null) ? $_GET[$name] : '';
        switch ($appel) {
            case 'ping':
                return [200, self::ping($liaison)];
            case 'etat':
                return [200, PluginControledepartEtat::repondre($param('code'), $param('bl'))];
            case 'liste':
                if ($param('statut') !== 'a_verifier') {
                    throw PluginControledepartApiErreur::champ('statut', sprintf(__('une de ces valeurs est attendue : %s.', 'controledepart'), 'a_verifier'));
                }
                return [200, self::liste()];
        }

        $body = self::corps();
        return self::uneFois($appel, $body, static fn(string $id): array => match ($appel) {
            'controles'  => self::controle($body, $liaison),
            'evenements' => self::evenement($body),
            'sorties'    => self::sortie($body, $id),
        });
    }

    /** @return array<string,mixed> */
    private static function corps(): array
    {
        $raw = (int) ($_SERVER['CONTENT_LENGTH'] ?? 0) > self::CORPS_MAX ? false : file_get_contents('php://input', false, null, 0, self::CORPS_MAX + 1);
        if ($raw === false || strlen($raw) > self::CORPS_MAX) {
            throw new PluginControledepartApiErreur(413, 'corps_trop_grand', __('Envoi trop grand : 256 Ko au plus.', 'controledepart'));
        }
        $body = json_decode($raw, true, 32);
        if (!is_array($body) || array_is_list($body)) {
            throw new PluginControledepartApiErreur(400, 'corps_invalide', __('Le contenu reçu n\'est pas un objet JSON en UTF-8.', 'controledepart'));
        }
        if (($body['api'] ?? null) !== self::VERSION) {
            throw new PluginControledepartApiErreur(400, 'api_inconnue', sprintf(__('Version du contrat inconnue. Ce plugin comprend « api » : %d.', 'controledepart'), self::VERSION));
        }
        return $body;
    }

    /**
     * Le même envoi reçu deux fois donne la même réponse, sans rien refaire. L'effet et sa trace sont enregistrés ensemble :
     * un envoi refusé ou interrompu ne laisse rien, et peut être refait.
     */
    private static function uneFois(string $appel, array $body, callable $action): array
    {
        $id    = PluginControledepartMessage::evenement($body);
        $print = self::empreinte($body);
        return PluginControledepartMoteur::executer(static function () use ($appel, $id, $print, $action): array {
            global $DB;

            $table = PluginControledepartSchema::PREFIX . 'envois';
            $known = $DB->request(['FROM' => $table, 'WHERE' => ['evenement_id' => $id]])->current();
            if ($known !== null) {
                if ($known['appel'] !== $appel || $known['empreinte'] !== $print) {
                    throw new PluginControledepartApiErreur(409, 'evenement_deja_utilise', __('Cet identifiant a déjà servi pour un autre envoi. En créer un nouveau.', 'controledepart'));
                }
                return [200, json_decode((string) $known['reponse'], true)];
            }
            [$code, $answer] = $action($id);
            $DB->insert($table, [
                'evenement_id' => $id, 'appel' => $appel, 'empreinte' => $print, 'date_creation' => date('Y-m-d H:i:s'),
                'reponse' => json_encode($answer, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_INVALID_UTF8_SUBSTITUTE),
            ]);
            return [$code, $answer];
        });
    }

    /** Empreinte des valeurs : ni l'ordre des champs ni les espaces ne comptent. */
    private static function empreinte(array $body): string
    {
        $sort = static function (array $value) use (&$sort): array {
            if (!array_is_list($value)) {
                ksort($value, SORT_STRING);
            }
            return array_map(static fn($v) => is_array($v) ? $sort($v) : $v, $value);
        };
        unset($body['evenement_id']);
        return hash('sha256', (string) json_encode($sort($body), JSON_INVALID_UTF8_SUBSTITUTE));
    }

    // ---- Réponses -----------------------------------------------------------------------------------------------------

    private static function ping(array $liaison): array
    {
        return [
            'ok'         => true,
            'api'        => self::VERSION,
            'plugin'     => PLUGIN_CONTROLEDEPART_VERSION,
            'liaison'    => ['type' => $liaison['type'], 'nom' => $liaison['name']],
            'droits'     => PluginControledepartLiaison::DROITS[$liaison['type']] ?? [],
            'niveaux'    => ['neuf' => PluginControledepartConfig::niveau('neuf'), 'sav' => PluginControledepartConfig::niveau('sav')],
            'exceptions' => PluginControledepartConfig::exceptionsCompletes(),
        ];
    }

    private static function liste(): array
    {
        global $DB;

        $table = PluginControledepartAverifier::getTable();
        $items = [];
        foreach ($DB->request(['FROM' => $table, 'ORDER' => ['date_demande', 'id'], 'LIMIT' => self::LISTE_MAX]) as $row) {
            $lot     = (int) $row['plugin_controledepart_lots_id'] > 0 && (int) $row['nb'] > 1;
            $items[] = [
                'type'        => $lot ? 'lot' : 'pc',
                'libelle'     => $lot ? sprintf(__('%1$s, %2$d PC', 'controledepart'), $row['name'], $row['nb']) : trim($row['name'] . ' ' . $row['modele']),
                'origine'     => (string) $row['origine'],
                'client'      => PluginControledepartPassage::client($row),
                'prepare_par' => (string) $row['tech_nom'],
                'depuis'      => self::date($row['date_demande']),
                'url'         => PluginControledepartConfig::fullUrl($lot ? '/front/lot.form.php?id=' . $row['plugin_controledepart_lots_id'] : '/front/passage.form.php?id=' . $row['id']),
            ];
        }
        return ['ok' => true, 'total' => count($items) < self::LISTE_MAX ? count($items) : countElementsInTable($table), 'elements' => $items];
    }

    private static function controle(array $body, array $liaison): array
    {
        global $DB;

        $message = PluginControledepartMessage::controle($body);
        $version = mb_substr(is_string($body['source_version'] ?? null) ? trim($body['source_version']) : '', 0, 64);
        if ($version !== '' && $version !== $liaison['version_vue']) {
            $DB->update(PluginControledepartSchema::PREFIX . 'liaisons', ['version_vue' => $version], ['id' => $liaison['id']]);
        }
        $result = PluginControledepartMoteur::recevoirControle($message);
        $f      = $result['fiche'];
        $level  = $f === null ? 1 : (int) $f['niveau_applique'];
        // Client « Rapport seul » : rien à suivre.
        $f      = $level > 1 ? $f : null;
        return [$result['applique'] ? 201 : 200, [
            'ok'       => true,
            'applique' => $result['applique'],
            'fiche_id' => $f === null ? null : (int) $f['id'],
            'statut'   => $f['statut'] ?? null,
            'origine'  => $result['origine'],
            'niveau'   => $level,
            'lot_id'   => $f === null || (int) $f['plugin_controledepart_lots_id'] === 0 ? null : (int) $f['plugin_controledepart_lots_id'],
            'url'      => $f === null ? null : PluginControledepartConfig::fullUrl('/front/passage.form.php?id=' . $f['id']),
        ]];
    }

    private static function evenement(array $body): array
    {
        $message = PluginControledepartMessage::deploiement($body);
        $result  = PluginControledepartMoteur::recevoirDeploiement($message['code'], $message['date']);
        return [200, [
            'ok'       => true,
            'applique' => $result['applique'],
            'fiche_id' => $result['fiche'] === null ? null : (int) $result['fiche']['id'],
            'statut'   => $result['fiche']['statut'] ?? null,
        ]];
    }

    private static function sortie(array $body, string $id): array
    {
        return [201, ['ok' => true, 'applique' => true] + PluginControledepartMoteur::recevoirSortie(PluginControledepartMessage::sortie($body), $id)];
    }
}
