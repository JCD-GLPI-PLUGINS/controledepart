<?php

if (!defined('GLPI_ROOT')) {
    die("Sorry. You can't access this file directly");
}

use Glpi\Application\View\TemplateRenderer;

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
        'utilisateurs'      => '[]',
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
        'rapport_atelier'   => 1,
        'rapport_intervention' => 1,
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

    /** @return array<string,array{nom:string,icone:string}> rubriques des réglages, une par onglet */
    public static function onglets(): array
    {
        return [
            'niveaux'      => ['nom' => __('Niveaux', 'controledepart'), 'icone' => 'ti-adjustments'],
            'responsables' => ['nom' => __('Responsables', 'controledepart'), 'icone' => 'ti-user-check'],
            'listes'       => ['nom' => __('Listes', 'controledepart'), 'icone' => 'ti-list-check'],
            'motifs'       => ['nom' => __('Motifs', 'controledepart'), 'icone' => 'ti-circle-x'],
            'materiel'     => ['nom' => __('Matériel', 'controledepart'), 'icone' => 'ti-device-laptop'],
            'mails'        => ['nom' => __('Mails', 'controledepart'), 'icone' => 'ti-mail'],
            'feuille'      => ['nom' => __('Feuille', 'controledepart'), 'icone' => 'ti-printer'],
            'liaisons'     => ['nom' => __('Liaisons', 'controledepart'), 'icone' => 'ti-plug-connected'],
        ];
    }

    /** Les réglages : l'onglet de Configuration → Générale, ou la page seule pour qui n'a pas droit à cette page. */
    public static function getConfigUrl(string $card = ''): string
    {
        global $CFG_GLPI;
        $url = Session::haveRight('config', READ)
            ? ($CFG_GLPI['root_doc'] ?? '') . '/front/config.form.php?forcetab=' . urlencode(self::class . '$1')
            : self::webDir() . '/front/config.form.php';
        return $url . ($card !== '' ? '#cd-' . $card : '');
    }

    public function getTabNameForItem(CommonGLPI $item, $withtemplate = 0)
    {
        return $item instanceof Config && Session::haveRight(self::$rightname, UPDATE) ? self::createTabEntry(self::getTypeName(), 0, null, self::getIcon()) : '';
    }

    public static function displayTabContentForItem(CommonGLPI $item, $tabnum = 1, $withtemplate = 0)
    {
        if ($item instanceof Config && Session::haveRight(self::$rightname, UPDATE)) {
            self::afficher();
        }
        return true;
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

    /** Identifiants reçus d'un menu : entiers positifs, une fois chacun. */
    private static function identifiants($list): array
    {
        $ids = array_map('intval', array_filter(is_array($list) ? $list : [], is_scalar(...)));
        return array_values(array_unique(array_filter($ids, static fn(int $id): bool => $id > 0)));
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

    /** « Rapports contrôlés » : la liste à remplir est-elle dans le rapport d'atelier de RP ? */
    public static function rapportAtelier(): bool
    {
        return (int) self::get('rapport_atelier') === 1;
    }

    /**
     * « Rapports contrôlés » : le rapport d'intervention attend-il la validation ?
     *
     * Ouvert depuis le rapport d'atelier (« Le client repart avec »), il en est la suite : l'une ou l'autre case suffit. De même
     * pour un compte de l'atelier, qui l'ouvre aussi par le scanner ou le bouton flottant.
     *
     * @param ?bool $demande demande de signature lue plus tard (tablette, page du client) : était-elle d'un compte de l'atelier ?
     *                       null : la personne connectée
     */
    public static function rapportIntervention(bool $atelier = false, ?bool $demande = null): bool
    {
        return (int) self::get('rapport_intervention') === 1 || (self::rapportAtelier() && ($atelier || ($demande ?? self::compteAtelier())));
    }

    /** Compte de l'atelier : dans RP, il a le rapport d'atelier, sans avoir le rapport d'intervention par son propre bouton. */
    public static function compteAtelier(): bool
    {
        return (int) Session::getLoginUserID() > 0 && Plugin::isPluginActive('rp') && is_callable(['PluginRpAccess', 'canUse'])
            && PluginRpAccess::canUse('preparation', CREATE) && !PluginRpAccess::canUse('rapport_tech', CREATE);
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

    // ---- Écran ------------------------------------------------------------------------------------------------

    /**
     * Tous les réglages : ceux qu'un seul « Sauvegarder » enregistre, puis les listes, les motifs et les clés.
     *
     * @param string[] $errors ce qui vient d'être refusé (clé « rubrique:n » ou simple rang) ; la saisie est alors reprise de la page
     * @param string   $key    clé tout juste créée : montrée dans cette réponse et nulle part ailleurs
     * @param string   $card   rubrique à ouvrir, ou l'une de ses cartes (« liste-3 », « cles », « correspondances »)
     */
    public static function afficher(array $errors = [], string $key = '', string $card = ''): void
    {
        $values = [];
        foreach (['niveau_neuf', 'niveau_sav', 'transition_fin', 'lot_min', 'lot_pct', 'lot_tous', 'relance_active', 'relance_heures', 'libelle_client', 'entite_defaut',
                  'numeros_bidons', 'rapport_atelier', 'rapport_intervention', 'feuille_active', 'feuille_nom'] as $name) {
            $values[$name] = self::get($name);
        }
        if ($values['transition_fin'] < date('Y-m-d')) {
            // Finie : la case se décoche, et le prochain enregistrement oublie la date.
            $values['transition_fin'] = '';
        }
        foreach (['groupes', 'utilisateurs', 'types_concernes', 'tickets_groupes', 'tickets_categories'] as $name) {
            $values[$name] = $name === 'types_concernes' ? self::getList($name) : self::identifiants(self::getList($name));
        }
        if ($errors !== []) {
            // La saisie refusée reste à l'écran : ici les champs simples, plus bas les lignes.
            foreach ($values as $name => $value) {
                if (isset($_POST[$name]) && is_array($value)) {
                    // Un menu vidé arrive en texte vide, pas en liste.
                    $list          = is_array($_POST[$name]) ? $_POST[$name] : [];
                    $values[$name] = $name === 'types_concernes' ? array_values(array_intersect(self::TYPES, array_filter($list, is_string(...)))) : self::identifiants($list);
                } elseif (isset($_POST[$name]) && !is_array($_POST[$name])) {
                    $values[$name] = $_POST[$name];
                }
            }
            if (in_array($_POST['section'] ?? '', ['general', 'niveaux'], true)) {
                $values['transition_fin'] = !empty($_POST['transition_active']) && is_string($_POST['transition_fin'] ?? null) ? $_POST['transition_fin'] : '';
            }
        }

        // Lignes tapées dans un tableau que l'enregistrement vient de refuser, dans leur ordre à l'écran ; null sinon.
        $typed = static function (string $section, string $name) use ($errors): ?array {
            if ($errors === [] || !in_array($_POST['section'] ?? '', [$section, 'general'], true) || !is_array($_POST[$name] ?? null)) {
                return null;
            }
            $rows = array_values(array_filter($_POST[$name], is_array(...)));
            $rows = array_map(static fn(array $row): array => array_filter($row, is_scalar(...)), $rows);
            usort($rows, static fn(array $a, array $b): int => (int) ($a['rang'] ?? 0) <=> (int) ($b['rang'] ?? 0));
            return $rows;
        };

        $exceptions = [];
        $lines      = $typed('niveaux', 'exceptions');
        foreach ($lines === null ? self::exceptions() : [] as $id => $levels) {
            $exceptions[$id] = $levels + ['nom' => self::client($id)];
        }
        foreach ($lines ?? [] as $line) {
            $id = (int) ($line['entities_id'] ?? -1);
            if ($id >= 0 && empty($line['retirer']) && (isset(self::exceptions()[$id]) || Session::haveAccessToEntity($id))) {
                $exceptions[$id] = ['neuf' => (int) ($line['neuf'] ?? 0), 'sav' => (int) ($line['sav'] ?? 0), 'nom' => self::client($id)];
            }
        }

        $deputies = [];
        $lines    = $typed('responsables', 'remplacants');
        $people   = $lines === null ? PluginControledepartResponsable::remplacants()
            : array_column(array_map(static fn(array $l): array => $l + ['users_id' => 0, 'date_fin' => ''], $lines), 'date_fin', 'users_id');
        foreach ($people as $id => $end) {
            if ((int) $id > 0) {
                $deputies[(int) $id] = ['nom' => getUserName((int) $id), 'fin' => $end, 'fini' => $end !== '' && $end < date('Y-m-d')];
            }
        }

        $lists = PluginControledepartListe::pourReglages();
        $lines = $typed('listes', 'points');
        foreach ($lines === null ? [] : $lists as $i => $list) {
            if ((int) $list['id'] === (int) ($_POST['listes_id'] ?? 0)) {
                $lists[$i]['points'] = array_map(static fn(array $l): array => ['id' => (int) ($l['id'] ?? 0), 'libelle' => (string) ($l['libelle'] ?? ''),
                    'obligatoire' => empty($l['obligatoire']) ? 0 : 1, 'is_active' => empty($l['is_active']) ? 0 : 1], $lines);
            }
        }

        $lines   = $typed('motifs', 'motifs');
        $reasons = $lines === null ? PluginControledepartListe::motifs(false)
            : array_map(static fn(array $l): array => ['id' => (int) ($l['id'] ?? 0), 'name' => (string) ($l['name'] ?? ''),
                'avec_texte' => empty($l['avec_texte']) ? 0 : 1, 'is_active' => empty($l['is_active']) ? 0 : 1], $lines);

        $mails = PluginControledepartNotificationTargetPassage::choix();
        foreach ($errors === [] ? [] : $mails as $event => $mail) {
            $mails[$event]['modele'] = is_scalar($_POST['mail_' . $event] ?? null) ? (int) $_POST['mail_' . $event] : $mail['modele'];
        }

        // La première rubrique à corriger s'ouvre, sinon celle d'où vient l'enregistrement.
        $tabs   = self::onglets();
        $wrong  = array_values(array_intersect(array_keys($tabs), array_map(static fn($k): string => (string) strtok((string) $k, ':'), array_keys($errors))));
        $active = $wrong[0] ?? match (true) {
            str_starts_with($card, 'liste')                              => 'listes',
            in_array($card, ['cles', 'correspondances'], true)           => 'liaisons',
            default                                                      => isset($tabs[$card]) ? $card : 'niveaux',
        };

        TemplateRenderer::getInstance()->display('@controledepart/config_reglages.html.twig', [
            'web'             => self::webDir(),
            'rev'             => PLUGIN_CONTROLEDEPART_ASSETS_REV,
            'page'            => self::webDir() . '/front/config.form.php',
            'onglets'         => $tabs,
            'actif'           => $active,
            'fautes'          => $wrong,
            'ouvert'          => $wrong[0] ?? $card,
            'erreurs'         => $errors,
            'cle'             => $key,
            'v'               => $values,
            'niveaux'         => PluginControledepartPassage::niveaux(),
            'niveaux_client'  => [0 => __('Comme au-dessus', 'controledepart')] + PluginControledepartPassage::niveaux(),
            'types'           => PluginControledepartListe::types(),
            'rp'              => Plugin::isPluginActive('rp'),
            'responsables'    => array_map(getUserName(...), PluginControledepartResponsable::liste()),
            'exceptions'      => $exceptions,
            'remplacants'     => $deputies,
            'listes'          => $lists,
            'usages'          => PluginControledepartListe::usages(),
            'types_tous'      => PluginControledepartListe::types(true),
            'conseil'         => PluginControledepartListe::CONSEIL,
            'motifs'          => $reasons,
            'outils'          => PluginControledepartLiaison::etats(),
            'cles'            => PluginControledepartLiaison::liste(),
            'types_cle'       => PluginControledepartLiaison::types(),
            'correspondances' => PluginControledepartCorrespondance::liste(),
            'adresse_api'     => self::fullUrl('/api/'),
            'evenements'      => PluginControledepartHistorique::lire(['action' => 'liaison'], 20),
            'logo'            => PluginControledepartFeuille::logo(),
            'mails'           => $mails,
            'balises'         => PluginControledepartNotificationTargetPassage::balises(),
            'creer_modele'    => NotificationTemplate::canCreate() ? NotificationTemplate::getFormURL() : '',
            'modeles_livres'  => PluginControledepartMailtemplate::card(PluginControledepartNotificationTargetPassage::modeles(), 'cd_modeles'),
        ]);
    }

    // ---- Enregistrement ---------------------------------------------------------------------------------------

    /**
     * Enregistre une section des réglages, ou toutes celles du bouton « Sauvegarder » de l'onglet (« general »).
     *
     * @return string[] erreurs ; vide quand tout est enregistré. Une section est enregistrée en entier ou pas du tout.
     */
    public static function saveSection(string $section, array $post): array
    {
        $ints = self::identifiants(...);

        switch ($section) {
            case 'general':
                // Un premier responsable et le niveau 3 se choisissent ensemble ; retirer le dernier et baisser le niveau aussi.
                $people = self::saveSection('responsables', $post);
                $levels = self::saveSection('niveaux', $post);
                if ($people !== [] && $levels === []) {
                    $people = self::saveSection('responsables', $post);
                }
                $parts = ['responsables' => $people, 'niveaux' => $levels];
                foreach (['materiel', 'lots', 'relance', 'mails', 'feuille'] as $part) {
                    $parts[$part] = self::saveSection($part, $post);
                }
                $errors = [];
                foreach ($parts as $part => $list) {
                    $tab = ['lots' => 'materiel', 'relance' => 'mails'][$part] ?? $part;
                    foreach ($list as $text) {
                        $errors[$tab . ':' . count($errors)] = self::onglets()[$tab]['nom'] . ' : ' . $text;
                    }
                }
                if ($errors !== []) {
                    $errors[array_key_last($errors)] .= ' ' . __('Le reste est enregistré.', 'controledepart');
                }
                return $errors;

            case 'mails':
                return PluginControledepartNotificationTargetPassage::choisir($post);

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
                    return [__("Le niveau 3 et le niveau 4 demandent au moins un responsable. Choisir un groupe ou un utilisateur dans « Responsables ».", 'controledepart')];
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
                $users  = $ints($post['utilisateurs'] ?? []);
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
                if (max(self::highestLevel()) >= 3 && PluginControledepartResponsable::simuler($groups, $people, $users) === []) {
                    return [__("Il ne resterait aucun responsable, alors qu'un niveau demande une validation. Garder au moins une personne active, dans un groupe ou à son nom, ou passer d'abord au niveau 1 ou 2.", 'controledepart')];
                }
                self::set(['groupes' => json_encode($groups), 'utilisateurs' => json_encode($users)]);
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
                // Absents de la page quand RP n'est pas actif : ils restent comme ils sont.
                $reports = isset($post['rapport_atelier'], $post['rapport_intervention'])
                    ? ['rapport_atelier' => empty($post['rapport_atelier']) ? 0 : 1, 'rapport_intervention' => empty($post['rapport_intervention']) ? 0 : 1] : [];
                if ($reports !== [] && max($reports) === 0) {
                    return [__('Rapports contrôlés : cocher au moins un des deux rapports.', 'controledepart')];
                }
                $label = (string) ($post['libelle_client'] ?? 'name');
                self::set($reports + [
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
                    'feuille_nom'    => PluginControledepartCode::texte($post['feuille_nom'] ?? ''),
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
