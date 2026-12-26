<?php

if (!defined('GLPI_ROOT')) {
    die("Sorry. You can't access this file directly");
}

/**
 * Responsables : les membres actifs des groupes et les utilisateurs choisis dans les réglages, et les remplaçants jusqu'à leur
 * date de fin.
 * Le même droit sert à valider, refuser et forcer. Vérifié à chaque action, côté serveur.
 */
class PluginControledepartResponsable
{
    /** @return int[] utilisateurs responsables aujourd'hui */
    public static function liste(): array
    {
        return self::simuler(PluginControledepartConfig::getList('groupes'), self::remplacants(), PluginControledepartConfig::getList('utilisateurs'));
    }

    public static function est(?int $users_id = null): bool
    {
        $users_id ??= (int) Session::getLoginUserID();
        return $users_id > 0 && in_array($users_id, self::liste(), true);
    }

    /** La personne connectée a-t-elle un collègue responsable ? Sinon, demander l'avis d'un collègue ne mène à rien. */
    public static function aCollegue(): bool
    {
        return array_diff(self::liste(), [(int) Session::getLoginUserID()]) !== [];
    }

    /** Un niveau demande une validation, et plus personne ne peut la donner : compte désactivé, groupe vidé. */
    public static function manque(): bool
    {
        return max(PluginControledepartConfig::highestLevel()) >= 3 && self::liste() === [];
    }

    /** @return array<int,string> utilisateur => date de fin (incluse) */
    public static function remplacants(): array
    {
        global $DB;

        $list = [];
        foreach ($DB->request(['FROM' => PluginControledepartSchema::PREFIX . 'remplacants', 'ORDER' => 'date_fin']) as $row) {
            $list[(int) $row['users_id']] = (string) $row['date_fin'];
        }
        return $list;
    }

    /**
     * Qui serait responsable avec ces groupes, ces remplaçants et ces utilisateurs ? Comptes désactivés, supprimés ou hors dates écartés.
     *
     * @param int[]             $groups
     * @param array<int,string> $people remplaçant => date de fin
     * @param int[]             $users
     * @return int[]
     */
    public static function simuler(array $groups, array $people, array $users = []): array
    {
        global $DB;

        $today = date('Y-m-d');
        $ids   = [...array_keys(array_filter($people, static fn(string $end): bool => $end >= $today)), ...$users];
        if ($groups !== []) {
            foreach ($DB->request(['SELECT' => 'users_id', 'FROM' => 'glpi_groups_users', 'WHERE' => ['groups_id' => $groups]]) as $row) {
                $ids[] = (int) $row['users_id'];
            }
        }
        if ($ids === []) {
            return [];
        }
        $now  = date('Y-m-d H:i:s');
        $list = [];
        foreach ($DB->request([
            'SELECT' => 'id',
            'FROM'   => 'glpi_users',
            'WHERE'  => [
                'id'         => array_unique($ids),
                'is_active'  => 1,
                'is_deleted' => 0,
                ['OR' => [['begin_date' => null], ['begin_date' => ['<=', $now]]]],
                ['OR' => [['end_date' => null], ['end_date' => ['>=', $now]]]],
            ],
            'ORDER'  => 'id',
        ]) as $row) {
            $list[] = (int) $row['id'];
        }
        return $list;
    }

    /** @param array<int,string> $people */
    public static function enregistrerRemplacants(array $people): void
    {
        global $DB;

        $table = PluginControledepartSchema::PREFIX . 'remplacants';
        $DB->beginTransaction();
        $DB->delete($table, ['id' => ['>', 0]]);
        foreach ($people as $users_id => $end) {
            $DB->insert($table, ['users_id' => $users_id, 'date_fin' => $end]);
        }
        $DB->commit();
    }

    /** Refuse la suite à qui n'est pas responsable, avec une phrase qui dit pourquoi. */
    public static function exiger(): void
    {
        if (!self::est()) {
            throw new PluginControledepartRefus(__('Seul un responsable peut faire cette action. Les responsables sont choisis dans la configuration de Contrôle départ.', 'controledepart'));
        }
    }

    /** Réglages qui citent un groupe : une fois celui-ci supprimé, son remplaçant prend sa place. @return int[] */
    private static function sansGroupe(string $reglage, Group $group): array
    {
        $groups = PluginControledepartConfig::getList($reglage);
        if (!in_array($group->getID(), $groups, true)) {
            return $groups;
        }
        $new = (int) ($group->input['_replace_by'] ?? 0);
        return array_values(array_unique(array_diff([...$groups, ...($new > 0 ? [$new] : [])], [$group->getID()])));
    }

    /** Supprimer le groupe des derniers responsables bloquerait tous les départs du niveau 4 sans prévenir personne. */
    public static function avantPurgeGroupe(Group $group): void
    {
        if (max(PluginControledepartConfig::highestLevel()) < 3 || !in_array($group->getID(), PluginControledepartConfig::getList('groupes'), true)
            || self::manque() || self::simuler(self::sansGroupe('groupes', $group), self::remplacants(), PluginControledepartConfig::getList('utilisateurs')) !== []) {
            return;
        }
        Session::addMessageAfterRedirect(
            htmlescape(__('Ce groupe est celui des responsables de Contrôle départ : sans lui, plus personne ne peut valider un PC. Choisir d\'abord un autre groupe, ou un utilisateur, dans la configuration de Contrôle départ.', 'controledepart')),
            true,
            ERROR
        );
        $group->input = false;
    }

    public static function apresPurgeGroupe(Group $group): void
    {
        foreach (['groupes', 'tickets_groupes'] as $reglage) {
            PluginControledepartConfig::set([$reglage => json_encode(self::sansGroupe($reglage, $group))]);
        }
    }

    public static function apresPurgeUtilisateur(User $user): void
    {
        global $DB;
        foreach (['remplacants', 'correspondances'] as $table) {
            $DB->delete(PluginControledepartSchema::PREFIX . $table, ['users_id' => $user->getID()]);
        }
        $users = PluginControledepartConfig::getList('utilisateurs');
        if (in_array($user->getID(), $users, true)) {
            PluginControledepartConfig::set(['utilisateurs' => json_encode(array_values(array_diff($users, [$user->getID()])))]);
        }
    }
}
