<?php

if (!defined('GLPI_ROOT')) {
    die("Sorry. You can't access this file directly");
}

/** Relance : un seul rappel groupé pour tout ce qui attend depuis trop longtemps, aux heures d'ouverture du client. */
class PluginControledepartRelance extends CommonGLPI
{
    /** Minutes laissées à un outil relié pour corriger, un par un, les PC d'un lot terminé. */
    private const LOT_FERME = 15;

    public static function getTypeName($nb = 0)
    {
        return __('Contrôle départ', 'controledepart');
    }

    public static function installTask(): void
    {
        CronTask::register(self::class, 'relance', 15 * MINUTE_TIMESTAMP, [
            'mode'    => CronTask::MODE_EXTERNAL,
            'comment' => 'Contrôle départ : rappelle aux responsables les PC qui attendent',
        ]);
    }

    /** @return array<string,string> */
    public static function cronInfo($name): array
    {
        return ['description' => __('Rappeler les PC qui attendent un responsable', 'controledepart')];
    }

    public static function cronRelance(CronTask $task): int
    {
        global $DB;

        $hours = max(1, (int) PluginControledepartConfig::get('relance_heures'));
        PluginControledepartMoteur::reprendreTickets();
        PluginControledepartMoteur::envoyerDemandesOubliees(date('Y-m-d H:i:s', time() - $hours * HOUR_TIMESTAMP));
        PluginControledepartMoteur::refermerLots(date('Y-m-d H:i:s', time() - self::LOT_FERME * MINUTE_TIMESTAMP));
        $DB->delete(PluginControledepartSchema::PREFIX . 'appels', ['minute' => ['<', intdiv(time(), 60) - 60]]);

        if (!PluginControledepartConfig::get('relance_active')) {
            return 0;
        }
        $groups = self::aRappeler($hours);
        foreach ($groups as $ids) {
            PluginControledepartNotificationTargetPassage::envoyer('relance', $ids);
            PluginControledepartMoteur::marquerRelance($ids);
            $task->addVolume(count($ids));
        }
        return $groups === [] ? 0 : 1;
    }

    /**
     * Rappels à envoyer : dès qu'un PC a trop attendu, tout ce qui attend chez les mêmes responsables part dans le même
     * mail. Des responsables qui n'ont pas les mêmes clients reçoivent chacun le leur, sans le nom des autres clients.
     *
     * @return array<int,int[]> fiches de chaque mail
     */
    public static function aRappeler(int $hours): array
    {
        $groups = [];
        $late   = [];
        $keys   = [];
        $sees   = [];
        foreach (PluginControledepartResponsable::liste() as $users_id) {
            $sees[$users_id] = array_flip(Profile_User::getUserEntities($users_id, true));
        }
        foreach (self::enAttente($hours) as $row) {
            $entity = $row['entities_id'];
            $keys[$entity] ??= implode(',', array_keys(array_filter($sees, static fn(array $list): bool => isset($list[$entity])))) ?: 'e' . $entity;
            $groups[$keys[$entity]][] = $row['id'];
            if ($row['retard']) {
                $late[$keys[$entity]] = true;
            }
        }
        return array_values(array_intersect_key($groups, $late));
    }

    /**
     * PC demandés, avec ceux qui attendent, ou ont été rappelés, depuis plus de X heures ouvrées.
     *
     * @return array<int,array{id:int,entities_id:int,retard:bool}>
     */
    private static function enAttente(int $hours): array
    {
        global $DB;

        $rows      = [];
        $calendars = [];
        $now       = date('Y-m-d H:i:s');
        foreach ($DB->request([
            'SELECT' => ['id', 'entities_id', 'date_demande', 'date_relance'],
            'FROM'   => PluginControledepartSchema::PREFIX . 'passages',
            'WHERE'  => ['statut' => 'a_verifier', 'niveau_applique' => ['>=', 3], 'NOT' => ['date_demande' => null]],
            'ORDER'  => 'date_demande',
        ]) as $row) {
            $entity   = (int) $row['entities_id'];
            $calendars[$entity] ??= (int) Entity::getUsedConfig('calendars_strategy', $entity, 'calendars_id', 0);
            $since    = max((string) $row['date_demande'], (string) $row['date_relance']);
            $calendar = new Calendar();
            if ($calendars[$entity] > 0 && $calendar->getFromDB($calendars[$entity]) && $calendar->hasAWorkingDay()) {
                // Hors des heures d'ouverture, on attend le matin.
                $late = $calendar->isAWorkingHour(time()) && $calendar->getActiveTimeBetween($since, $now) >= $hours * HOUR_TIMESTAMP;
            } else {
                $late = strtotime($now) - strtotime($since) >= $hours * HOUR_TIMESTAMP;
            }
            $rows[] = ['id' => (int) $row['id'], 'entities_id' => $entity, 'retard' => $late];
        }
        return $rows;
    }
}
