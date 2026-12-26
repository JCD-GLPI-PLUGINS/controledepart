<?php

if (!defined('GLPI_ROOT')) {
    die("Sorry. You can't access this file directly");
}

/**
 * Réglages du plugin, rangés dans les réglages de GLPI (glpi_configs, contexte « plugin:controledepart »), et niveaux
 * de contrôle.
 *
 * Niveaux : 1 rapport seul, 2 liste de points, 3 validation par un responsable, 4 départ bloqué sans validation.
 */
class PluginControledepartConfig extends CommonGLPI
{
    public static string $rightname = 'plugin_controledepart_config';

    public const CONTEXT = 'plugin:controledepart';

    public const TYPES = ['portable', 'fixe', 'tout_en_un', 'autre'];

    private const DEFAULTS = [
        'niveau_neuf'       => 1,
        'niveau_sav'        => 1,
        'groupes'           => '[]',
        'libelle_client'    => 'name',
        'entite_defaut'     => 0,
        'types_concernes'   => '["portable","fixe","tout_en_un","autre"]',
        'lot_min'           => 2,
        'lot_pct'           => 10,
        'lot_tous'          => 0,
        'relance_active'    => 1,
        'relance_heures'    => 2,
        'transition_fin'    => '',
        'numeros_bidons'    => '',
        'tickets_groupes'   => '[]',
        'tickets_categories' => '[]',
        'feuille_active'    => 0,
        'feuille_nom'       => '',
        'feuille_logo'      => 0,
    ];

    /** @var array<string,mixed>|null */
    private static ?array $values = null;

    /** @var array<int,array{neuf:int,sav:int}>|null */
    private static ?array $exceptions = null;

    /** @var array<int,int> entité => entité au-dessus */
    private static array $parents = [];

    public static function getTypeName($nb = 0)
    {
        return __('Contrôle départ', 'controledepart');
    }

    public static function getIcon()
    {
        return 'ti ti-truck-delivery';
    }

    public static function getConfigUrl(string $section = ''): string
    {
        return self::webDir() . '/front/config.form.php' . ($section !== '' ? '?section=' . rawurlencode($section) : '');
    }

    /** Adresse web du plugin (Plugin::getWebDir() n'existe plus depuis GLPI 12). */
    public static function webDir(): string
    {
        global $CFG_GLPI;
        return ($CFG_GLPI['root_doc'] ?? '') . '/plugins/controledepart';
    }

    /** Adresse complète, pour un mail ou un outil extérieur. */
    public static function fullUrl(string $path): string
    {
        global $CFG_GLPI;
        return rtrim((string) ($CFG_GLPI['url_base'] ?? ''), '/') . '/plugins/controledepart' . $path;
    }

    public static function installDefaults(): void
    {
        $current = Config::getConfigurationValues(self::CONTEXT);
        $missing = array_diff_key(self::DEFAULTS, $current);
        if ($missing !== []) {
            Config::setConfigurationValues(self::CONTEXT, $missing);
        }
        self::$values = null;
    }

    public static function get(string $name)
    {
        self::$values ??= Config::getConfigurationValues(self::CONTEXT) + self::DEFAULTS;
        return self::$values[$name] ?? null;
    }

    /** @return array valeurs d'un réglage qui en porte plusieurs */
    public static function getList(string $name): array
    {
        $list = json_decode((string) self::get($name), true);
        return is_array($list) ? array_values($list) : [];
    }

    public static function set(array $values): void
    {
        Config::setConfigurationValues(self::CONTEXT, array_intersect_key($values, self::DEFAULTS));
        self::$values = null;
        self::$exceptions = null;
    }

    /** Relit tout au prochain appel : réglages changés par un autre chemin (essais, tâche longue). */
    public static function reset(): void
    {
        self::$values = null;
        self::$exceptions = null;
        self::$parents = [];
    }

    // ---- Niveaux ----------------------------------------------------------------------------------------------

    /** @return array<int,array{neuf:int,sav:int}> niveaux propres à une entité ; 0 = repris au-dessus */
    public static function exceptions(): array
    {
        global $DB;

        if (self::$exceptions === null) {
            self::$exceptions = [];
            foreach ($DB->request(['FROM' => PluginControledepartSchema::PREFIX . 'exceptions']) as $row) {
                self::$exceptions[(int) $row['entities_id']] = ['neuf' => (int) $row['niveau_neuf'], 'sav' => (int) $row['niveau_sav']];
            }
        }
        return self::$exceptions;
    }

    /**
     * Niveau en vigueur pour une origine et un client. Une exception vaut aussi pour les entités du dessous.
     *
     * @param int|null $entities_id null : client inconnu, le niveau général s'applique
     */
    public static function niveau(string $origine, ?int $entities_id = null): int
    {
        $origine    = $origine === 'sav' ? 'sav' : 'neuf';
        $exceptions = self::exceptions();
        if ($entities_id !== null && $exceptions !== []) {
            // De l'entité vers la racine : la première exception trouvée gagne.
            foreach (self::fromNearest($entities_id) as $id) {
                if (($exceptions[$id][$origine] ?? 0) > 0) {
                    return $exceptions[$id][$origine];
                }
            }
        }
        return min(4, max(1, (int) self::get('niveau_' . $origine)));
    }

    /** Une entité puis ses parents, du plus proche au plus lointain. */
    private static function fromNearest(int $entities_id): array
    {
        global $DB;

        $path = [];
        $id   = $entities_id;
        for ($i = 0; $i < 50 && !in_array($id, $path, true); $i++) {
            $path[] = $id;
            if ($id === 0) {
                break;
            }
            if (!isset(self::$parents[$id])) {
                $row = $DB->request(['SELECT' => 'entities_id', 'FROM' => 'glpi_entities', 'WHERE' => ['id' => $id]])->current();
                self::$parents[$id] = $row === null ? 0 : (int) $row['entities_id'];
            }
            $id = self::$parents[$id];
        }
        return $path;
    }

    /**
     * Toutes les entités dont le niveau n'est pas le niveau général, entités du dessous comprises : un outil relié compare
     * à l'identique.
     *
     * @return array<int,array{glpi_entite_id:int,neuf:int,sav:int}>
     */
    public static function exceptionsCompletes(): array
    {
        global $DB;

        if (self::exceptions() === []) {
            return [];
        }
        // Lues en une fois : niveau() n'interroge plus la base pour chacune.
        foreach ($DB->request(['SELECT' => ['id', 'entities_id'], 'FROM' => 'glpi_entities', 'ORDER' => 'id']) as $row) {
            self::$parents[(int) $row['id']] = (int) $row['entities_id'];
        }
        $general = ['neuf' => self::niveau('neuf'), 'sav' => self::niveau('sav')];
        $list    = [];
        foreach (array_keys(self::$parents + [0 => 0]) as $id) {
            $levels = ['neuf' => self::niveau('neuf', $id), 'sav' => self::niveau('sav', $id)];
            if ($levels !== $general) {
                $list[] = ['glpi_entite_id' => $id] + $levels;
            }
        }
        return $list;
    }

    /** Le plugin a-t-il quelque chose à montrer quelque part ? Au niveau 1 partout, rien n'apparaît. */
    public static function estUtilise(): bool
    {
        if (max((int) self::get('niveau_neuf'), (int) self::get('niveau_sav')) > 1) {
            return true;
        }
        foreach (self::exceptions() as $levels) {
            if (max($levels) > 1) {
                return true;
            }
        }
        return countElementsInTable(PluginControledepartSchema::PREFIX . 'passages') > 0;
    }

    /** Période de transition : jusqu'à cette date, un code inconnu avertit au lieu de bloquer. */
    public static function enTransition(): bool
    {
        $end = (string) self::get('transition_fin');
        return $end !== '' && $end >= date('Y-m-d');
    }

    public static function typeConcerne(string $type): bool
    {
        return in_array($type, self::getList('types_concernes'), true);
    }

    /**
     * « Libellé du client » : nom de l'entité, sa description, ou les deux.
     */
    public static function client(int $entities_id): string
    {
        global $DB;
        static $cache = [];

        $mode = (string) self::get('libelle_client');
        return $cache[$mode][$entities_id] ??= (static function () use ($DB, $entities_id, $mode): string {
            $row = $DB->request(['SELECT' => ['name', 'comment'], 'FROM' => 'glpi_entities', 'WHERE' => ['id' => $entities_id]])->current();
            if ($row === null) {
                return sprintf(__('Client supprimé (n° %d)', 'controledepart'), $entities_id);
            }
            $name    = trim((string) $row['name']);
            $comment = trim(preg_replace('/\s+/u', ' ', strip_tags((string) $row['comment'])) ?? '');
            return match ($mode) {
                'comment' => $comment !== '' ? $comment : $name,
                'both'    => $comment !== '' && $comment !== $name ? "$comment ($name)" : $name,
                default   => $name,
            };
        })();
    }

    public static function apresPurgeEntite(Entity $entity): void
    {
        global $DB;
        $DB->delete(PluginControledepartSchema::PREFIX . 'exceptions', ['entities_id' => $entity->getID()]);
        self::$exceptions = null;
        try {
            PluginControledepartMoteur::clientSupprime($entity->getID(), (string) $entity->fields['name'], (int) ($entity->input['_replace_by'] ?? 0));
        } catch (Throwable $e) {
            PluginControledepartJournal::panne($e);
        }
    }

    // ---- Enregistrement ---------------------------------------------------------------------------------------

    /**
     * Enregistre une section de la page de réglages.
     *
     * @return string[] erreurs ; vide quand tout est enregistré. Une section est enregistrée en entier ou pas du tout.
     */
    public static function saveSection(string $section, array $post): array
    {
        $ints = static fn($list): array => array_values(array_unique(array_filter(array_map('intval', is_array($list) ? $list : []))));

        switch ($section) {
            case 'niveaux':
                $neuf = (int) ($post['niveau_neuf'] ?? 0);
                $sav  = (int) ($post['niveau_sav'] ?? 0);
                if ($neuf < 1 || $neuf > 4 || $sav < 1 || $sav > 4) {
                    return [__('Choisir un niveau de 1 à 4 pour les PC neufs et pour les SAV.', 'controledepart')];
                }
                $exceptions = self::readExceptions($post, $errors);
                if ($errors !== []) {
                    return $errors;
                }
                $highest = max([$neuf, $sav, ...array_map('max', array_values($exceptions) ?: [[0]])]);
                if ($highest >= 3 && PluginControledepartResponsable::liste() === []) {
                    return [__("Le niveau 3 et le niveau 4 demandent au moins un responsable. Choisir d'abord un groupe dans « Responsables », puis revenir ici.", 'controledepart')];
                }
                $end = trim((string) ($post['transition_fin'] ?? ''));
                if (!empty($post['transition_active'])) {
                    $date = DateTime::createFromFormat('!Y-m-d', $end);
                    if ($date === false || $date->format('Y-m-d') !== $end || $end < date('Y-m-d')) {
                        return [__('Période de transition : indiquer une date de fin, aujourd\'hui ou plus tard.', 'controledepart')];
                    }
                } else {
                    $end = '';
                }
                self::set(['niveau_neuf' => $neuf, 'niveau_sav' => $sav, 'transition_fin' => $end]);
                self::writeExceptions($exceptions);
                PluginControledepartMoteur::recalculerNiveaux();
                PluginControledepartMenu::refresh();
                return [];

            case 'responsables':
                $groups = $ints($post['groupes'] ?? []);
                $people = [];
                foreach (is_array($post['remplacants'] ?? null) ? $post['remplacants'] : [] as $line) {
                    $user = (int) ($line['users_id'] ?? 0);
                    if ($user <= 0) {
                        continue;
                    }
                    $end  = trim((string) ($line['date_fin'] ?? ''));
                    $date = DateTime::createFromFormat('!Y-m-d', $end);
                    if ($date === false || $date->format('Y-m-d') !== $end) {
                        return [sprintf(__('%s : indiquer la date de fin du remplacement.', 'controledepart'), getUserName($user))];
                    }
                    $people[$user] = $end;
                }
                if (max(self::highestLevel()) >= 3 && PluginControledepartResponsable::simuler($groups, $people) === []) {
                    return [__("Il ne resterait aucun responsable, alors qu'un niveau demande une validation. Garder un groupe avec au moins un membre actif, ou passer d'abord au niveau 1 ou 2.", 'controledepart')];
                }
                self::set(['groupes' => json_encode($groups)]);
                PluginControledepartResponsable::enregistrerRemplacants($people);
                return [];

            case 'lots':
                $min = (int) ($post['lot_min'] ?? 0);
                $pct = (int) ($post['lot_pct'] ?? -1);
                if ($min < 1 || $min > 100 || $pct < 0 || $pct > 100) {
                    return [__('Lots : indiquer de 1 à 100 PC au minimum, et un pourcentage de 0 à 100.', 'controledepart')];
                }
                self::set(['lot_min' => $min, 'lot_pct' => $pct, 'lot_tous' => empty($post['lot_tous']) ? 0 : 1]);
                return [];

            case 'relance':
                $hours = (int) ($post['relance_heures'] ?? 0);
                if ($hours < 1 || $hours > 72) {
                    return [__('Relance : indiquer un délai de 1 à 72 heures.', 'controledepart')];
                }
                self::set(['relance_active' => empty($post['relance_active']) ? 0 : 1, 'relance_heures' => $hours]);
                return [];

            case 'materiel':
                $types = array_values(array_intersect(self::TYPES, is_array($post['types_concernes'] ?? null) ? $post['types_concernes'] : []));
                if ($types === []) {
                    return [__('Garder au moins un type de matériel concerné.', 'controledepart')];
                }
                $label = (string) ($post['libelle_client'] ?? 'name');
                self::set([
                    'types_concernes'    => json_encode($types),
                    'libelle_client'     => in_array($label, ['name', 'comment', 'both'], true) ? $label : 'name',
                    'entite_defaut'      => max(0, (int) ($post['entite_defaut'] ?? 0)),
                    'numeros_bidons'     => trim((string) ($post['numeros_bidons'] ?? '')),
                    'tickets_groupes'    => json_encode($ints($post['tickets_groupes'] ?? [])),
                    'tickets_categories' => json_encode($ints($post['tickets_categories'] ?? [])),
                ]);
                // Un type ajouté ou retiré change ce qui attend un responsable.
                PluginControledepartMoteur::recalculerNiveaux();
                return [];

            case 'feuille':
                self::set([
                    'feuille_active' => empty($post['feuille_active']) ? 0 : 1,
                    'feuille_nom'    => mb_substr(trim((string) ($post['feuille_nom'] ?? '')), 0, 255),
                ]);
                return PluginControledepartFeuille::enregistrerLogo($post);
        }
        return [__('Section inconnue : recharger la page, puis recommencer.', 'controledepart')];
    }

    /** @return int[] niveaux utilisés quelque part */
    public static function highestLevel(): array
    {
        $levels = [(int) self::get('niveau_neuf'), (int) self::get('niveau_sav')];
        foreach (self::exceptions() as $exception) {
            array_push($levels, $exception['neuf'], $exception['sav']);
        }
        return $levels;
    }

    /** @return array<int,array{neuf:int,sav:int}> */
    private static function readExceptions(array $post, ?array &$errors): array
    {
        $errors = [];
        $list   = [];
        foreach (is_array($post['exceptions'] ?? null) ? $post['exceptions'] : [] as $line) {
            if (!is_array($line) || !isset($line['entities_id']) || $line['entities_id'] === '' || !empty($line['retirer'])) {
                continue;
            }
            $id   = (int) $line['entities_id'];
            $neuf = min(4, max(0, (int) ($line['neuf'] ?? 0)));
            $sav  = min(4, max(0, (int) ($line['sav'] ?? 0)));
            if ($neuf === 0 && $sav === 0) {
                continue;
            }
            if (isset($list[$id])) {
                $errors[] = sprintf(__('%s est deux fois dans les exceptions. Garder une seule ligne.', 'controledepart'), self::client($id));
                continue;
            }
            $list[$id] = ['neuf' => $neuf, 'sav' => $sav];
        }
        return $list;
    }

    /** @param array<int,array{neuf:int,sav:int}> $exceptions */
    public static function writeExceptions(array $exceptions): void
    {
        global $DB;

        $table = PluginControledepartSchema::PREFIX . 'exceptions';
        $DB->beginTransaction();
        $DB->delete($table, ['id' => ['>', 0]]);
        foreach ($exceptions as $entities_id => $levels) {
            $DB->insert($table, ['entities_id' => $entities_id, 'niveau_neuf' => $levels['neuf'], 'niveau_sav' => $levels['sav']]);
        }
        $DB->commit();
        self::$exceptions = null;
    }
}
