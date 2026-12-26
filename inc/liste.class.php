<?php

if (!defined('GLPI_ROOT')) {
    die("Sorry. You can't access this file directly");
}

/**
 * Listes de points à vérifier et motifs de refus. Une liste par usage et par type d'appareil ; sans liste pour un type,
 * celle qui vaut pour tous.
 */
class PluginControledepartListe
{
    public const USAGES = ['sav', 'neuf', 'rendu', 'responsable'];

    public const REPONSES = ['ok', 'defaut', 'non_applicable'];

    /** Au-delà, une liste n'est plus lue : la page de réglages le dit. */
    public const CONSEIL = 7;

    public const MAX_POINTS = 100;

    private const COMMENTAIRE_MAX = 1000;

    /** @return array<string,string> */
    public static function usages(): array
    {
        return [
            'sav'         => __('SAV', 'controledepart'),
            'neuf'        => __('PC neuf saisi à la main', 'controledepart'),
            'rendu'       => __("Rendu en l'état", 'controledepart'),
            'responsable' => __('Petite liste du responsable', 'controledepart'),
        ];
    }

    /** @return array<string,string> '' vaut pour tous les types */
    public static function types(bool $avec_tous = false): array
    {
        $types = [
            'portable'   => __('Portable', 'controledepart'),
            'fixe'       => __('Fixe', 'controledepart'),
            'tout_en_un' => __('Tout-en-un', 'controledepart'),
            'autre'      => __('Autre', 'controledepart'),
        ];
        return $avec_tous ? ['' => __('Tous les types', 'controledepart')] + $types : $types;
    }

    /** Listes et motifs livrés. Une liste déjà là, même vidée, n'est pas refaite. */
    public static function installDefaults(): void
    {
        global $DB;

        $sav = [
            ['panne', "Panne d'origine testée"],
            ['nappes', 'Nappes branchées et vis remises'],
            ['ecran_clavier', 'Écran, clavier, pavé tactile'],
            ['wifi_son', 'Wifi, son, caméra'],
            ['batterie', 'Charge et batterie'],
            ['accessoires', 'Accessoires du client présents'],
        ];
        $fixe = [
            ['panne', "Panne d'origine testée"],
            ['nappes', 'Nappes branchées et vis remises'],
            ['ecran_clavier', 'Écran, clavier'],
            ['wifi_son', 'Wifi, son'],
            ['accessoires', 'Accessoires du client présents'],
        ];
        $neuf = [
            ['numero', 'Numéro de série identique au carton'],
            ['materiel', 'Modèle, mémoire et disque conformes'],
            ['windows', 'Windows activé et pilotes OK'],
            ['applications', 'Applications du client présentes'],
            ['ecran_clavier', 'Écran, clavier, wifi, son, caméra'],
            ['etat', 'État extérieur'],
            ['accessoires', 'Chargeur et accessoires'],
        ];
        $lists = [
            ['sav', '', 'SAV', $sav],
            ['sav', 'fixe', 'SAV, PC fixe', $fixe],
            ['neuf', '', 'PC neuf saisi à la main', $neuf],
            ['rendu', '', "Rendu en l'état", [
                ['remonte', 'Remonté : nappes branchées et vis remises'],
                ['accessoires', 'Accessoires rendus'],
            ]],
            ['responsable', '', 'Petite liste du responsable', [
                ['nappes', 'Nappes branchées et vis remises'],
                ['panne', "Panne d'origine testée"],
                ['ecran_clavier', 'Écran, clavier, pavé tactile, wifi, son, caméra'],
                ['accessoires', 'Accessoires présents'],
                ['numero', 'Numéro de série vérifié'],
            ]],
        ];
        if (countElementsInTable(self::table('listes')) === 0) {
            $now = date('Y-m-d H:i:s');
            foreach ($lists as [$usage, $type, $name, $points]) {
                $DB->insert(self::table('listes'), ['name' => $name, 'usage_liste' => $usage, 'type_appareil' => $type, 'is_active' => 1,
                                                    'date_creation' => $now, 'date_mod' => $now]);
                $id = $DB->insertId();
                foreach ($points as $i => [$code, $label]) {
                    $DB->insert(self::table('points'), ['listes_id' => $id, 'code' => $code, 'libelle' => $label, 'obligatoire' => 1, 'rang' => $i + 1]);
                }
            }
        }
        if (countElementsInTable(self::table('motifs')) === 0) {
            foreach (['Nappe ou câble', 'Vis manquante', 'Écran', 'Clavier ou pavé tactile', 'Wifi, son ou caméra', 'Numéro de série',
                      'Logiciel manquant', 'Autre'] as $i => $name) {
                $DB->insert(self::table('motifs'), ['name' => $name, 'avec_texte' => $name === 'Autre' ? 1 : 0, 'rang' => $i + 1]);
            }
        }
    }

    private static function table(string $name): string
    {
        return PluginControledepartSchema::PREFIX . $name;
    }

    /** Quelle liste pour ce PC ? */
    public static function usagePour(string $origine, string $type_sortie, bool $responsable = false): string
    {
        return match (true) {
            $responsable                        => 'responsable',
            $type_sortie === 'rendu_en_etat'    => 'rendu',
            $origine === 'sav'                  => 'sav',
            default                             => 'neuf',
        };
    }

    /**
     * Points actifs d'une liste, dans l'ordre.
     *
     * @return array<int,array{code:string,libelle:string,obligatoire:bool}>
     */
    public static function points(string $usage, string $type_appareil): array
    {
        global $DB;

        $lists = [];
        foreach ($DB->request(['FROM' => self::table('listes'), 'WHERE' => ['usage_liste' => $usage, 'type_appareil' => ['', $type_appareil], 'is_active' => 1]]) as $row) {
            $lists[$row['type_appareil']] = (int) $row['id'];
        }
        $id = $lists[$type_appareil] ?? $lists[''] ?? 0;
        if ($id === 0) {
            return [];
        }
        $points = [];
        foreach ($DB->request(['FROM' => self::table('points'), 'WHERE' => ['listes_id' => $id, 'is_active' => 1], 'ORDER' => ['rang', 'id']]) as $row) {
            $points[] = ['code' => $row['code'], 'libelle' => $row['libelle'], 'obligatoire' => (bool) $row['obligatoire']];
        }
        return $points;
    }

    /** @return array<string,array<string,array>> [usage][type] => points, pour changer de liste sans recharger la page */
    public static function toutes(): array
    {
        $all = [];
        foreach (self::USAGES as $usage) {
            foreach (PluginControledepartConfig::TYPES as $type) {
                $all[$usage][$type] = self::points($usage, $type);
            }
        }
        return $all;
    }

    /**
     * Réponses d'un écran, comparées à la liste en vigueur : rien d'oublié, un commentaire pour chaque défaut.
     *
     * @param array $posted code => ['reponse' => …, 'commentaire' => …]
     * @return array<int,array<string,mixed>>
     */
    public static function lireReponses(string $usage, string $type_appareil, $posted): array
    {
        $posted  = is_array($posted) ? $posted : [];
        $missing = [];
        $answers = [];
        foreach (self::points($usage, $type_appareil) as $i => $point) {
            $line    = is_array($posted[$point['code']] ?? null) ? $posted[$point['code']] : [];
            $answer  = (string) ($line['reponse'] ?? '');
            $comment = PluginControledepartCode::texte($line['commentaire'] ?? '', self::COMMENTAIRE_MAX + 1);
            if (!in_array($answer, self::REPONSES, true)) {
                $missing[] = $point['libelle'];
                continue;
            }
            if (mb_strlen($comment) > self::COMMENTAIRE_MAX) {
                throw new PluginControledepartRefus(sprintf(__('« %1$s » : le commentaire dépasse %2$d caractères. Le raccourcir.', 'controledepart'), $point['libelle'], self::COMMENTAIRE_MAX));
            }
            if ($answer === 'defaut' && $comment === '') {
                throw new PluginControledepartRefus(sprintf(__('« %s » : dire en quelques mots quel est le défaut.', 'controledepart'), $point['libelle']));
            }
            $answers[] = $point + ['rang' => $i + 1, 'reponse' => $answer, 'commentaire' => $answer === 'defaut' ? $comment : '', 'valeur' => '', 'auto' => false];
        }
        if ($missing !== []) {
            throw new PluginControledepartRefus(sprintf(
                _n('Il manque une réponse : %s.', 'Il manque des réponses : %s.', count($missing), 'controledepart'),
                implode(' ; ', $missing)
            ));
        }
        return $answers;
    }

    /** Un seul défaut sur un point obligatoire rend le PC non conforme. */
    public static function resultat(array $answers): string
    {
        foreach ($answers as $answer) {
            if ($answer['reponse'] === 'defaut' && $answer['obligatoire']) {
                return 'non_conforme';
            }
        }
        return 'conforme';
    }

    // ---- Réglages ---------------------------------------------------------------------------------------------

    /** @return array<int,array<string,mixed>> listes et leurs points, désactivés compris */
    public static function pourReglages(): array
    {
        global $DB;

        $lists = [];
        foreach ($DB->request(['FROM' => self::table('listes'), 'ORDER' => 'id']) as $row) {
            $row['points']            = [];
            $lists[(int) $row['id']] = $row;
        }
        foreach ($DB->request(['FROM' => self::table('points'), 'ORDER' => ['listes_id', 'rang', 'id']]) as $row) {
            if (isset($lists[(int) $row['listes_id']])) {
                $lists[(int) $row['listes_id']]['points'][] = $row;
            }
        }
        foreach ($lists as &$list) {
            $list['nb_actifs'] = count(array_filter($list['points'], static fn(array $p): bool => (bool) $p['is_active']));
        }
        unset($list);
        return array_values($lists);
    }

    /** @return string[] erreurs */
    public static function enregistrer(int $id, array $post): array
    {
        global $DB;

        $list = $DB->request(['FROM' => self::table('listes'), 'WHERE' => ['id' => $id]])->current();
        if ($list === null) {
            return [__("Cette liste n'existe plus. Recharger la page.", 'controledepart')];
        }
        $lines = [];
        $seen  = [];
        foreach (is_array($post['points'] ?? null) ? $post['points'] : [] as $line) {
            $label = PluginControledepartCode::texte(preg_replace('/\s+/u', ' ', (string) ($line['libelle'] ?? '')) ?? '', 256);
            if ($label === '') {
                continue;
            }
            if (mb_strlen($label) > 255) {
                return [sprintf(__('« %s… » : 255 caractères au plus.', 'controledepart'), mb_substr($label, 0, 40))];
            }
            $key = mb_strtoupper($label, 'UTF-8');
            if (isset($seen[$key])) {
                return [sprintf(__('Le point « %s » est deux fois dans la liste. En retirer un.', 'controledepart'), $label)];
            }
            $seen[$key] = true;
            $lines[]    = ['id' => (int) ($line['id'] ?? 0), 'libelle' => $label, 'obligatoire' => empty($line['obligatoire']) ? 0 : 1,
                           'is_active' => empty($line['is_active']) ? 0 : 1, 'ordre' => (int) ($line['rang'] ?? 0)];
        }
        if (count($lines) > self::MAX_POINTS) {
            return [sprintf(__('%d points au plus par liste. En retirer avant d\'enregistrer.', 'controledepart'), self::MAX_POINTS)];
        }
        if (array_filter($lines, static fn(array $l): bool => $l['is_active'] === 1) === []) {
            return [__('Garder au moins un point actif dans la liste.', 'controledepart')];
        }
        usort($lines, static fn(array $a, array $b): int => $a['ordre'] <=> $b['ordre']);

        $known = [];
        foreach ($DB->request(['FROM' => self::table('points'), 'WHERE' => ['listes_id' => $id]]) as $row) {
            $known[(int) $row['id']] = $row;
        }
        $DB->beginTransaction();
        foreach ($lines as $i => $line) {
            $values = ['libelle' => $line['libelle'], 'obligatoire' => $line['obligatoire'], 'is_active' => $line['is_active'], 'rang' => $i + 1];
            if (isset($known[$line['id']])) {
                $DB->update(self::table('points'), $values, ['id' => $line['id']]);
                unset($known[$line['id']]);
            } else {
                $DB->insert(self::table('points'), $values + ['listes_id' => $id, 'code' => self::codeLibre($id, $line['libelle'])]);
            }
        }
        // Une ligne vidée est retirée ; les fiches déjà faites gardent leur libellé.
        if ($known !== []) {
            $DB->delete(self::table('points'), ['id' => array_keys($known)]);
        }
        $DB->update(self::table('listes'), ['date_mod' => date('Y-m-d H:i:s')], ['id' => $id]);
        $DB->commit();
        return [];
    }

    /** Une liste à part pour un type d'appareil, copiée de celle qui vaut pour tous. */
    public static function ajouter(string $usage, string $type): ?string
    {
        global $DB;

        if (!in_array($usage, self::USAGES, true) || !in_array($type, PluginControledepartConfig::TYPES, true)) {
            return __("Choisir un usage et un type d'appareil.", 'controledepart');
        }
        if (countElementsInTable(self::table('listes'), ['usage_liste' => $usage, 'type_appareil' => $type]) > 0) {
            return __('Cette liste existe déjà. La modifier plus haut dans la page.', 'controledepart');
        }
        $now    = date('Y-m-d H:i:s');
        $points = self::points($usage, $type);
        $DB->beginTransaction();
        $DB->insert(self::table('listes'), ['name' => self::usages()[$usage] . ', ' . mb_strtolower(self::types()[$type]), 'usage_liste' => $usage,
                                            'type_appareil' => $type, 'date_creation' => $now, 'date_mod' => $now]);
        $id = $DB->insertId();
        foreach ($points as $i => $point) {
            $DB->insert(self::table('points'), ['listes_id' => $id, 'code' => $point['code'], 'libelle' => $point['libelle'],
                                                'obligatoire' => (int) $point['obligatoire'], 'rang' => $i + 1]);
        }
        $DB->commit();
        return null;
    }

    /** Retire la liste d'un type d'appareil : celle qui vaut pour tous la remplace. */
    public static function retirer(int $id): void
    {
        global $DB;

        $list = $DB->request(['FROM' => self::table('listes'), 'WHERE' => ['id' => $id, 'NOT' => ['type_appareil' => '']]])->current();
        if ($list !== null) {
            $DB->beginTransaction();
            $DB->delete(self::table('points'), ['listes_id' => $id]);
            $DB->delete(self::table('listes'), ['id' => $id]);
            $DB->commit();
        }
    }

    private static function codeLibre(int $listes_id, string $label): string
    {
        $base = trim(preg_replace('/[^a-z0-9]+/', '_', strtolower(Toolbox::slugify($label, ''))) ?? '', '_');
        $base = $base === '' ? 'point' : substr($base, 0, 50);
        $code = $base;
        for ($i = 2; countElementsInTable(self::table('points'), ['listes_id' => $listes_id, 'code' => $code]) > 0; $i++) {
            $code = $base . '_' . $i;
        }
        return $code;
    }

    // ---- Motifs de refus --------------------------------------------------------------------------------------

    /** @return array<int,array<string,mixed>> */
    public static function motifs(bool $actifs = true): array
    {
        global $DB;
        return array_values(iterator_to_array($DB->request([
            'FROM'  => self::table('motifs'),
            'WHERE' => $actifs ? ['is_active' => 1] : [],
            'ORDER' => ['rang', 'id'],
        ])));
    }

    /** @return string[] erreurs */
    public static function enregistrerMotifs(array $post): array
    {
        global $DB;

        $lines = [];
        foreach (is_array($post['motifs'] ?? null) ? $post['motifs'] : [] as $line) {
            $name = PluginControledepartCode::texte($line['name'] ?? '');
            if ($name !== '') {
                $lines[] = ['id' => (int) ($line['id'] ?? 0), 'name' => $name, 'avec_texte' => empty($line['avec_texte']) ? 0 : 1,
                            'is_active' => empty($line['is_active']) ? 0 : 1, 'rang' => (int) ($line['rang'] ?? 0)];
            }
        }
        if (array_filter($lines, static fn(array $l): bool => $l['is_active'] === 1) === []) {
            return [__('Garder au moins un motif de refus.', 'controledepart')];
        }
        usort($lines, static fn(array $a, array $b): int => $a['rang'] <=> $b['rang']);
        $known = array_column(self::motifs(false), null, 'id');
        $DB->beginTransaction();
        foreach ($lines as $i => $line) {
            $values = ['name' => $line['name'], 'avec_texte' => $line['avec_texte'], 'is_active' => $line['is_active'], 'rang' => $i + 1];
            if (isset($known[$line['id']])) {
                $DB->update(self::table('motifs'), $values, ['id' => $line['id']]);
                unset($known[$line['id']]);
            } else {
                $DB->insert(self::table('motifs'), $values);
            }
        }
        if ($known !== []) {
            $DB->delete(self::table('motifs'), ['id' => array_keys($known)]);
        }
        $DB->commit();
        return [];
    }
}
