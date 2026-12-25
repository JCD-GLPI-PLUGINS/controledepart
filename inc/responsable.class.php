<?php

if (!defined('GLPI_ROOT')) {
    die("Sorry. You can't access this file directly");
}

/**
 * Responsables : les membres actifs des groupes choisis dans les réglages, et les remplaçants jusqu'à leur date de fin.
 * Le même droit sert à valider, refuser et forcer. Vérifié à chaque action, côté serveur.
 */
class PluginControledepartResponsable
{
    /** @return int[] utilisateurs responsables aujourd'hui */
    public static function liste(): array
    {
        return self::simuler(PluginControledepartConfig::getList('groupes'), self::remplacants());
    }

    public static function est(?int $users_id = null): bool
    {
        $users_id ??= (int) Session::getLoginUserID();
        return $users_id > 0 && in_array($users_id, self::liste(), true);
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
     * Qui serait responsable avec ces groupes et ces remplaçants ? Comptes désactivés, supprimés ou hors dates écartés.
     *
     * @param int[]             $groups
     * @param array<int,string> $people
     * @return int[]
     */
    public static function simuler(array $groups, array $people): array
    {
        global $DB;

        $today = date('Y-m-d');
        $ids   = array_keys(array_filter($people, static fn(string $end): bool => $end >= $today));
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
        $DB->delete($table, [1]);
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

    public static function apresPurgeUtilisateur(User $user): void
    {
        global $DB;
        foreach (['remplacants', 'correspondances'] as $table) {
            $DB->delete(PluginControledepartSchema::PREFIX . $table, ['users_id' => $user->getID()]);
        }
    }
}
