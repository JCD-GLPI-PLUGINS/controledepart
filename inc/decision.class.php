<?php

if (!defined('GLPI_ROOT')) {
    die("Sorry. You can't access this file directly");
}

/**
 * « Ce PC peut-il partir ? » La réponse se calcule ici et nulle part ailleurs : écrans, tickets, bons de livraison et
 * outils reliés lisent tous `autorise`.
 *
 * Niveau 4 : non autorisé tant que ce n'est pas validé. Niveau 3 : autorisé, avec un avertissement.
 */
class PluginControledepartDecision
{
    /**
     * Décision pour un PC.
     *
     * @param array<string,mixed> $f ligne de la table des fiches
     * @return array{autorise:bool,avertissement:bool,motif:string,message:string,niveau:int}
     */
    public static function pourFiche(array $f): array
    {
        $level  = (int) $f['niveau_applique'];
        $code   = (string) $f['code'];
        $answer = static fn(bool $ok, bool $warn, string $why, string $text): array
            => ['autorise' => $ok, 'avertissement' => $warn, 'motif' => $why, 'message' => $text, 'niveau' => $level];

        switch ($f['statut']) {
            case 'parti':
                return $answer(false, false, 'deja_parti', sprintf(self::envoyeConstructeur($f)
                    ? __('%1$s : parti chez le constructeur le %2$s. Pour le rendre au client, refaire le contrôle. Remplacé par un autre : un responsable ferme cette fiche.', 'controledepart')
                    : __('%1$s : déjà parti le %2$s.', 'controledepart'), $code, Html::convDateTime($f['date_sortie'])));
            case 'valide':
                return $answer(true, false, 'valide', sprintf(__('%1$s : validé par %2$s.', 'controledepart'), $code, $f['valide_par']));
            case 'force':
                return $answer(true, false, 'force', sprintf(__('%1$s : départ forcé par %2$s.', 'controledepart'), $code, $f['valide_par']));
            case 'clos':
                $why  = 'clos';
                $text = sprintf(__('%1$s : fiche fermée (%2$s). Faire un nouveau contrôle.', 'controledepart'), $code, $f['cloture_motif']);
                break;
            default:
                if (self::chezConstructeur($f)) {
                    return $answer(true, false, 'non_concerne', sprintf(__('%s : envoi chez le constructeur, pas de validation. Pour le rendre au client, refaire le contrôle.', 'controledepart'), $code));
                }
                if (!PluginControledepartConfig::typeConcerne((string) $f['type_appareil'])) {
                    return $answer(true, false, 'non_concerne', sprintf(__('%s : ce type de matériel n\'est pas concerné.', 'controledepart'), $code));
                }
                if ($level <= 2) {
                    return $answer(true, false, 'niveau_libre', sprintf(__('%s : départ libre pour ce client.', 'controledepart'), $code));
                }
                $why  = $f['statut'] === 'controle' ? 'a_verifier' : (string) $f['statut'];
                $text = match ($why) {
                    'refuse'     => sprintf(__('%1$s : refusé par %2$s (%3$s). Corriger, puis refaire le contrôle.', 'controledepart'), $code, $f['refus_par'], $f['refus_motif']),
                    'a_verifier' => sprintf(__('%s : en attente d\'un responsable.', 'controledepart'), $code),
                    default      => sprintf(match (true) {
                        self::enDefaut($f) => __('%s : un point en défaut. Le corriger, puis refaire le contrôle.', 'controledepart'),
                        $f['socle_attendu'] && $f['socle_ok'] === null && ($f['origine'] !== 'sav' || (int) $f['liste_ok'] === 1)
                                           => __('%s : contrôle après réinstallation pas encore fait.', 'controledepart'),
                        default            => __('%s : contrôle pas terminé. Le finir, puis le faire valider.', 'controledepart'),
                    }, $code),
                };
        }
        if ($level <= 2) {
            return $answer(true, false, 'niveau_libre', sprintf(__('%s : départ libre pour ce client.', 'controledepart'), $code));
        }
        return $answer($level === 3, $level === 3, $why, $text);
    }

    /** Contrôle fait, mais avec un point qui ne va pas. PC neuf : le dernier contrôle gagne. SAV : les deux comptent. */
    public static function enDefaut(array $f): bool
    {
        $wrong = static fn($result): bool => $result !== null && (int) $result === 0;
        return $f['statut'] === 'en_preparation'
            && ($f['origine'] === 'sav' ? $wrong($f['liste_ok']) || $wrong($f['socle_ok']) : $wrong($f['liste_ok'] ?? $f['socle_ok']));
    }

    /** Contrôlé pour un envoi chez le constructeur : libre de partir, même avec un défaut. Réinstallé depuis : à contrôler. */
    public static function chezConstructeur(array $f): bool
    {
        return $f['type_sortie'] === 'envoi_constructeur' && ($f['statut'] === 'controle' || ($f['statut'] === 'en_preparation' && (string) ($f['liste_ok'] ?? $f['socle_ok']) === '0'));
    }

    /** Envoyé chez le constructeur, ou sur le point de l'être. Ce trajet est libre ; la remise au client, au retour, ne l'est pas. */
    public static function envoyeConstructeur(array $f): bool
    {
        return self::chezConstructeur($f)
            || ($f['statut'] === 'parti' && $f['type_sortie'] === 'envoi_constructeur' && !in_array($f['sortie_mode'], ['signature', 'distance', 'hors_ligne'], true));
    }

    /**
     * Un PC parti puis revenu a deux fiches dans son lot : seule la dernière compte.
     *
     * @param array<int,array<string,mixed>> $rows
     * @return array<int,array<string,mixed>>
     */
    public static function actuelles(array $rows): array
    {
        $last = [];
        foreach ($rows as $f) {
            if ($f['statut'] !== 'clos') {
                $last[(string) $f['code']] = max($last[(string) $f['code']] ?? 0, (int) $f['id']);
            }
        }
        return array_filter($rows, static fn(array $f): bool => $f['statut'] !== 'parti' || (int) $f['id'] === $last[(string) $f['code']]);
    }

    /**
     * Décision pour plusieurs PC : lot, ticket, bon de livraison. Ne compte que les PC restants.
     *
     * @param array<int,array<string,mixed>> $rows
     * @param int|null $attendus PC attendus dans le lot, déjà partis compris ; null : ceux qui sont là
     * @return array{autorise:bool,avertissement:bool,motif:string,message:string,niveau:int,total:int,valides:int,bloquants:array}
     */
    public static function pourPlusieurs(array $rows, ?int $attendus = null): array
    {
        $gone = 0;
        $left = [];
        foreach (self::actuelles($rows) as $f) {
            if ($f['statut'] === 'parti') {
                $gone++;
            } elseif ($f['statut'] !== 'clos') {
                $left[] = $f;
            }
        }
        $total   = max(count($left), ($attendus ?? 0) - $gone);
        $level   = 1;
        $ok      = 0;
        $pending = [];
        foreach ($left as $f) {
            $one   = self::pourFiche($f);
            $level = max($level, $one['niveau']);
            if ($one['autorise'] && !$one['avertissement']) {
                $ok++;
            } else {
                $pending[] = $one + ['fiche' => $f];
            }
        }
        $base = ['niveau' => $level, 'total' => $total, 'valides' => $ok, 'bloquants' => $pending];

        if ($left === []) {
            $last = $rows === [] ? null : end($rows);
            $base['niveau'] = max([1, ...array_map('intval', array_column($rows, 'niveau_applique'))]);
            return ($last !== null && $gone > 0
                ? ['autorise' => false, 'avertissement' => false, 'motif' => 'deja_parti', 'message' => $total === 0 ? __('Tous les PC sont déjà partis.', 'controledepart')
                    : sprintf(_n('Les PC contrôlés sont déjà partis. %d PC est encore attendu.', 'Les PC contrôlés sont déjà partis. %d PC sont encore attendus.', $total, 'controledepart'), $total)]
                : ['autorise' => false, 'avertissement' => false, 'motif' => $last === null ? 'inconnu' : 'clos', 'message' => __('Aucun PC à faire partir.', 'controledepart')]) + $base;
        }
        if ($pending === [] && ($ok >= $total || $level <= 2)) {
            $why = array_values(array_unique(array_map(static fn(array $f): string => self::pourFiche($f)['motif'], $left)));
            return ['autorise' => true, 'avertissement' => false, 'motif' => count($why) === 1 ? $why[0] : 'valide',
                    'message' => count($left) === 1 ? self::pourFiche($left[0])['message'] : sprintf(__('%d PC peuvent partir.', 'controledepart'), count($left))] + $base;
        }
        // Tous dans le même état : ce motif. Sinon, le lot est incomplet.
        $why  = array_values(array_unique(array_column($pending, 'motif')));
        $same = count($why) === 1 && count($pending) === $total;
        // Chaque PC garde la règle de son arrivée : le niveau 4 ne bloque un lot que s'il lui manque un PC, ou si l'un d'eux est bloqué.
        $free = array_filter($pending, static fn(array $p): bool => !$p['autorise']) === [] && ($level <= 3 || count($left) >= $total);
        return [
            'autorise'      => $free,
            'avertissement' => $free,
            'motif'         => $same ? $why[0] : 'incomplet',
            'message'       => count($pending) === 1 && $total === 1
                ? $pending[0]['message']
                : sprintf(_n('%1$d PC validé sur %2$d.', '%1$d PC validés sur %2$d.', $ok, 'controledepart'), $ok, $total)
                    . ($pending === [] ? '' : ' ' . implode(' ', array_slice(array_column($pending, 'message'), 0, 3)) . (count($pending) > 3 ? ' …' : '')),
        ] + $base;
    }

    /** @return array<int,array<string,mixed>> fiches d'un ticket, actives d'abord */
    public static function fichesDuTicket(int $tickets_id): array
    {
        global $DB;
        if ($tickets_id <= 0) {
            return [];
        }
        return iterator_to_array($DB->request([
            'FROM'  => PluginControledepartSchema::PREFIX . 'passages',
            'WHERE' => ['tickets_id' => $tickets_id],
            'ORDER' => [new \Glpi\DBAL\QueryExpression('(`code_actif` IS NULL) ASC'), 'id'],
        ]), false);
    }

    /**
     * Fiches actives non validées d'un ticket.
     *
     * @return array{bloquants:array,avertis:array} chacun : décisions avec leur fiche
     */
    public static function ticket(int $tickets_id): array
    {
        return self::trier(self::fichesDuTicket($tickets_id));
    }

    /**
     * Décision pour un PC et le bon qui l'accompagne : un PC validé ne part pas avec le bon d'un autre.
     *
     * @param string $comparaison conforme, different, non_verifiable, ou vide sans bon
     * @param string $numero      numéro du bon, pour le message
     */
    public static function avecBon(array $f, string $comparaison, string $numero): array
    {
        $one = self::pourFiche($f);
        // Un départ forcé l'est en connaissance de cause. Un envoi chez le constructeur n'a pas de bon du client.
        if ($comparaison !== 'different' || $one['motif'] !== 'valide' || $one['niveau'] < 3) {
            return $one;
        }
        return [
            'autorise'      => $one['niveau'] === 3,
            'avertissement' => $one['niveau'] === 3,
            'motif'         => 'bl_different',
            'message'       => sprintf(__('%1$s : le bon %2$s porte un autre numéro de série. Vérifier le PC et le bon.', 'controledepart'), $f['code'], $numero),
            'niveau'        => $one['niveau'],
        ];
    }

    /**
     * Sépare ce qui bloque (niveau 4) de ce qui aurait été bloqué (niveau 3). PC partis ou fiches fermées : ignorés.
     *
     * @param array<int,string> $comparaisons fiche => comparaison avec le bon $numero
     */
    public static function trier(array $rows, array $comparaisons = [], string $numero = ''): array
    {
        $result = ['bloquants' => [], 'avertis' => []];
        foreach ($rows as $f) {
            if (!in_array($f['statut'], PluginControledepartPassage::ACTIFS, true)) {
                continue;
            }
            $one = self::avecBon($f, $comparaisons[(int) $f['id']] ?? '', $numero) + ['fiche' => $f];
            if (!$one['autorise']) {
                $result['bloquants'][] = $one;
            } elseif ($one['avertissement']) {
                $result['avertis'][] = $one;
            }
        }
        return $result;
    }
}
