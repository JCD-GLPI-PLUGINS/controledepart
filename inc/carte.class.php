<?php

use Glpi\Application\View\TemplateRenderer;

if (!defined('GLPI_ROOT')) {
    die("Sorry. You can't access this file directly");
}

/**
 * Carte « Contrôle départ » posée dans les fenêtres de RP et de Gestion : la liste à remplir pour chaque PC, l'état de
 * ceux qui l'ont déjà, et la zone de signature ouverte ou fermée.
 *
 * Elle se met à jour seule (front/carte.php), sans recharger la fenêtre. Elle ne décide de rien : le serveur revérifie tout
 * au moment de l'envoi.
 */
class PluginControledepartCarte
{
    /** Fenêtres où le client signe. Dans les autres, la carte ne ferme rien. */
    private const SIGNATURE = ['rapport', 'bon'];

    /** Numéros lus dans une fenêtre, au plus : même limite que la liste des matériels de RP. */
    private const MAX = 100;

    /** Remplir la liste : le droit du plugin, ou celui de produire le rapport d'atelier dans RP. */
    public static function peutSaisir(): bool
    {
        return PluginControledepartPassage::canCreate()
            || (Plugin::isPluginActive('rp') && is_callable(['PluginRpAccess', 'canProduce']) && PluginRpAccess::canProduce('rapport_tech'));
    }

    /** Le client vient-il de signer cela sur la tablette, à la demande de ce compte ? Sa signature ne se perd pas. */
    public static function dejaSigne(int $tickets_id, string $contexte, array $options): bool
    {
        return Plugin::isPluginActive('gestion') && is_callable(['PluginGestionDepart', 'signeeSurTablette'])
            && PluginGestionDepart::signeeSurTablette($tickets_id, array_column($options['bons'] ?? [], 'surveys_id'), $contexte === 'rapport');
    }

    /** Bons d'une fenêtre, relus dans Gestion avec leur texte : la page n'en donne que les identifiants. */
    public static function bons(array $ids): array
    {
        return $ids !== [] && Plugin::isPluginActive('gestion') && is_callable(['PluginGestionDepart', 'pourCarte'])
            ? PluginGestionDepart::pourCarte($ids) : [];
    }

    /** Ce que la fenêtre va faire signer, comme l'attend la façade. */
    public static function sujet(int $tickets_id, string $contexte, array $options): array
    {
        return ['tickets_id' => $tickets_id, 'bons' => $options['bons'] ?? [], 'autres' => $options['autres'] ?? [],
                'rapport' => $contexte !== 'bon', 'atelier' => $contexte === 'atelier' || !empty($options['atelier'])];
    }

    /**
     * Ce que la carte montre, d'après « Rapports contrôlés » : elle-même, seulement les bons d'un rapport d'intervention qui n'a
     * pas à attendre, ou rien (vide).
     */
    private static function montre(string $contexte, array $options): string
    {
        return match (true) {
            $contexte === 'atelier' => PluginControledepartConfig::rapportAtelier() ? $contexte : '',
            $contexte !== 'rapport' || PluginControledepartConfig::rapportIntervention(!empty($options['atelier'])) => $contexte,
            default                 => ($options['bons'] ?? []) !== [] ? 'bon' : '',
        };
    }

    // ---- Affichage ---------------------------------------------------------------------------------------------------

    public static function afficher(int $tickets_id, string $contexte, array $options): string
    {
        if (self::montre($contexte, $options) === '') {
            return '';
        }
        $data = self::donnees($tickets_id, $contexte, $options);
        if ($data === null) {
            // Un PC neuf n'est relié à son bon que par le texte du PDF, lu une fois la fenêtre ouverte : la carte attend, cachée.
            $active = ($options['bons'] ?? []) !== []
                && countElementsInTable(PluginControledepartPassage::getTable(), ['statut' => PluginControledepartPassage::ACTIFS, 'niveau_applique' => ['>=', 2]]) > 0;
            if (!$active) {
                return '';
            }
            $data = self::commun($tickets_id, $contexte, $options) + ['cachee' => true];
        }
        return TemplateRenderer::getInstance()->render('@controledepart/carte.html.twig', $data);
    }

    /** Une fenêtre qui ne recueille pas de signature ne fait partir aucun PC : rien à y fermer. */
    private static function signe(string $contexte, array $options): bool
    {
        return in_array($contexte, self::SIGNATURE, true) && ($options['signature'] ?? true) !== false;
    }

    /** @return array<string,mixed> carte sans aucun PC */
    private static function commun(int $tickets_id, string $contexte, array $options): array
    {
        return [
            'web'           => PluginControledepartConfig::webDir(),
            'rev'           => PLUGIN_CONTROLEDEPART_ASSETS_REV,
            'uniq'          => mt_rand(10000, 99999),
            'types'         => PluginControledepartListe::types(),
            'sorties'       => PluginControledepartPassage::sorties(),
            'exclus'        => array_values(array_diff(PluginControledepartConfig::TYPES, PluginControledepartConfig::getList('types_concernes'))),
            'contexte'      => $contexte,
            'tickets_id'    => $tickets_id,
            'bons'          => array_map(static fn(array $n): array => ['numero' => (string) ($n['numero'] ?? ''), 'surveys_id' => (int) ($n['surveys_id'] ?? 0)], (array) ($options['bons'] ?? [])),
            'atelier'       => $contexte === 'atelier' || !empty($options['atelier']),
            'signature'     => self::signe($contexte, $options),
            'saisir'        => self::peutSaisir() && ($tickets_id === 0 || (new Ticket())->can($tickets_id, READ)),
            'niveau'        => 1,
            'boss'          => false,
            'collegue'      => false,
            'manque'        => false,
            'attendu'       => false,
            'sans_materiel' => false,
            'sans_numero'   => self::sansNumero($tickets_id),
            'listes'        => [],
            'pcs'           => [],
            'questions'     => false,
            'ferme'         => false,
            'deja_signe'    => false,
            'avertissement' => false,
            'autre_bon'     => false,
            'message'       => '',
        ];
    }

    /**
     * @param array $options codes, bons, autres (bons du ticket), atelier, refaire (numéros à remplir de nouveau), signature
     *                       (faux : la fenêtre n'en recueille pas)
     * @return array<string,mixed>|null rien à montrer
     */
    public static function donnees(int $tickets_id, string $contexte, array $options): ?array
    {
        $ticket = new Ticket();
        $shown  = self::montre($contexte, $options);
        if ($shown === '' || ($tickets_id > 0 && !$ticket->getFromDB($tickets_id))) {
            return null;
        }
        $data      = self::commun($tickets_id, $contexte, $options);
        $entity    = (int) ($ticket->fields['entities_id'] ?? 0);
        $level     = $tickets_id > 0 ? PluginControledepartConfig::niveau('sav', $entity) : 1;
        $open      = $tickets_id > 0 && PluginControledepartTicket::estOuvert($tickets_id);
        $workshop  = $data['atelier'];
        $signature = $data['signature'];
        $decision  = PluginControledepartPasserelle::peutPartir(self::sujet($tickets_id, $contexte, $options));
        $expected  = $open ? PluginControledepartTicket::reponseAttendue($tickets_id, $entity, $workshop) : 0;

        // Bon seul : les PC qu'il concerne. Sinon, tous ceux du ticket aussi.
        $rows   = $shown === 'bon' ? [] : self::parCode($tickets_id);
        $hidden = false;
        foreach (array_map(PluginControledepartMoteur::fiche(...), $decision['fiches']) as $f) {
            if ((int) $f['tickets_id'] === $tickets_id || Session::haveAccessToEntity((int) $f['entities_id'])) {
                $rows[(string) $f['code']] = self::plusActuelle($rows[(string) $f['code']] ?? null, $f);
            } else {
                $one    = PluginControledepartDecision::pourFiche($f);
                $hidden = $hidden || $one['avertissement'] || (!$one['autorise'] && $f['statut'] !== 'parti');
            }
        }
        $rows    = array_filter($rows, static fn(array $f): bool => $f['statut'] !== 'clos');
        $watched = $level >= 2 || $hidden || array_filter($rows, static fn(array $f): bool
            => (int) $f['niveau_applique'] >= 2 && in_array($f['statut'], PluginControledepartPassage::ACTIFS, true)) !== [];
        if (!$watched || ($rows === [] && !$hidden && $expected === 0 && !($workshop && $open))) {
            return null;
        }

        $bons  = count($data['bons']);
        $again = array_map(PluginControledepartCode::nettoyer(...), (array) ($options['refaire'] ?? []));
        $about = ['ticket' => $tickets_id, 'niveau' => $level, 'ouvert' => $open, 'saisir' => $data['saisir'], 'atelier' => $workshop];
        $pcs   = [];
        foreach ($rows as $code => $f) {
            $pc    = self::pc((string) $code, $f, in_array((string) $code, $again, true), $about);
            $where = $pc['detail'] === '' ? [] : array_keys(array_filter($decision['bons'], static fn(string $why): bool => str_contains($why, PluginControledepartDecision::pourFiche($f)['message'])));
            if ($bons > 0 && in_array($f['statut'], PluginControledepartPassage::ACTIFS, true) && !in_array((int) $f['id'], $decision['fiches'], true)) {
                $pc['bon'] = __('Il reste : son bon ne se signe pas ici.', 'controledepart');
            } elseif ($where !== [] && count($where) < $bons) {
                // Le bon à décocher pour faire signer les autres.
                $pc['bon'] = sprintf(_n('Bon %s.', 'Bons %s.', count($where), 'controledepart'), implode(', ', $where));
            }
            $pc['empreinte'] = md5($pc['empreinte'] . $pc['bon']);
            $pcs[] = $pc;
        }
        // Un numéro sans fiche n'attend un contrôle que si le PC est à l'atelier : une intervention chez le client, non.
        if ($open && $level >= 2 && ($workshop || $expected > 0)) {
            foreach (array_slice((array) ($options['codes'] ?? []), 0, self::MAX) as $code) {
                $code = PluginControledepartCode::nettoyer($code);
                if ($code !== '' && !isset($rows[$code])) {
                    $rows[$code] = true;
                    $pcs[]       = self::pc($code, null, false, $about);
                }
            }
        }
        $asked = array_values(array_filter($pcs, static fn(array $pc): bool => $pc['mode'] === 'questions'));
        // Un PC sans fiche encore : la demande n'est pas partie, la signature attend. Pour les autres, la décision suffit. Période
        // de transition : un PC jamais contrôlé est seulement signalé.
        $wait  = $signature && $level >= 4 && $workshop && !PluginControledepartConfig::enTransition() && array_filter($pcs, static fn(array $pc): bool => $pc['nouveau']) !== [];
        $shut  = $signature && (!$decision['autorise'] || $wait);
        $done  = $shut && self::dejaSigne($tickets_id, $contexte, $options);
        $leads = in_array(true, array_column($asked, 'boss'), true);
        $lists = [];
        foreach (array_unique(array_column($asked, 'boss')) as $boss) {
            $lists[(int) $boss] = PluginControledepartEcran::listesPour('sav', $boss);
        }

        return [
            'niveau'        => $asked === [] ? max($level, $decision['niveau']) : max(array_column($asked, 'niveau')),
            'boss'          => $leads,
            'collegue'      => $leads && PluginControledepartResponsable::aCollegue(),
            'manque'        => PluginControledepartResponsable::manque(),
            'attendu'       => $open && ($workshop || $expected > 0),
            'sans_materiel' => $open && PluginControledepartTicket::sansMateriel($tickets_id),
            'listes'        => $lists,
            'pcs'           => $pcs,
            'questions'     => $asked !== [],
            'ferme'         => $shut && !$done,
            'deja_signe'    => $done,
            'avertissement' => $decision['avertissement'],
            'autre_bon'     => $shut && $decision['motifs'] === ['bl_different'],
            // Chaque PC dit déjà ce qui lui manque : en bas, seulement ce qui n'est à aucun PC.
            'message'       => match (true) {
                $hidden     => __('Un PC lié à ce bon est chez un client que ce compte ne voit pas. Demander à un responsable.', 'controledepart'),
                // La carte demande déjà un numéro de série.
                $pcs === [] => !$decision['concerne'] && $open && ($workshop || $expected > 0) ? '' : $decision['message'],
                default     => self::autresRaisons($decision, $pcs),
            },
        ] + $data;
    }

    /** @return array<string,array<string,mixed>> numéro => sa fiche la plus actuelle sur ce ticket */
    private static function parCode(int $tickets_id): array
    {
        $rows = [];
        foreach (PluginControledepartDecision::fichesDuTicket($tickets_id) as $f) {
            $rows[(string) $f['code']] = self::plusActuelle($rows[(string) $f['code']] ?? null, $f);
        }
        return $rows;
    }

    /** Fiche active, sinon la dernière créée. */
    private static function plusActuelle(?array $known, array $f): array
    {
        return $known === null || ($known['code_actif'] === null && ($f['code_actif'] !== null || (int) $f['id'] > (int) $known['id'])) ? $f : $known;
    }

    /** Ces fenêtres n'ont pas le choix « PC sans numéro » : le message dit où il est, ou à qui le demander. */
    private static function sansNumero(int $tickets_id): string
    {
        return match (true) {
            !PluginControledepartPassage::canCreate()       => __('PC sans numéro : demander à un responsable de créer sa fiche.', 'controledepart'),
            PluginControledepartTicket::aOnglet($tickets_id) => __('PC sans numéro : onglet « Contrôle départ » du ticket, « Nouveau contrôle ».', 'controledepart'),
            default                                         => __('PC sans numéro : menu Gestion › Contrôle départ, « Ajouter ».', 'controledepart'),
        };
    }

    public static function fauxNumero(string $code, int $tickets_id): string
    {
        return sprintf(__('« %s » n\'est pas un vrai numéro de série. Relire l\'étiquette.', 'controledepart'), $code) . ' ' . self::sansNumero($tickets_id);
    }

    /**
     * Faux numéro, ou numéro déjà suivi ailleurs que sur ce ticket : ce qui empêche de le contrôler ici, ou vide. Sans cela, un numéro scanné
     * par erreur prendrait le PC d'un autre client.
     */
    private static function empeche(string $code, int $tickets_id): string
    {
        if (PluginControledepartCode::estBidon($code)) {
            return self::fauxNumero($code, $tickets_id);
        }
        $f = PluginControledepartMoteur::ficheActive($code);
        if ($f === null || (int) $f['tickets_id'] === $tickets_id) {
            return '';
        }
        if ($f['client_connu'] && !Session::haveAccessToEntity((int) $f['entities_id'])) {
            return sprintf(__('%s est déjà suivi chez un client que ce compte ne voit pas. Vérifier le numéro, ou demander à un responsable.', 'controledepart'), $code);
        }
        return PluginControledepartTicket::dejaAilleurs($f, $tickets_id);
    }

    /** Ce qui arrête un bon et que la ligne du PC ne montre pas : le numéro de série d'un autre. */
    private static function autresRaisons(array $decision, array $pcs): string
    {
        $said = implode(' ', array_column($pcs, 'detail'));
        $left = array_filter($decision['bons'], static fn(string $why): bool => !str_contains($said, $why));
        return implode(' ', array_unique($left));
    }

    /**
     * @param array{ticket:int,niveau:int,ouvert:bool,saisir:bool,atelier:bool} $about
     * @return array<string,mixed>
     */
    private static function pc(string $code, ?array $f, bool $again, array $about): array
    {
        $mine     = $f !== null && $f['origine'] === 'sav' && (int) $f['tickets_id'] === $about['ticket'];
        $active   = $f !== null && in_array($f['statut'], PluginControledepartPassage::ACTIFS, true);
        $decision = $f === null ? null : PluginControledepartDecision::pourFiche($f);
        $denied   = $f === null ? self::empeche($code, $about['ticket']) : '';
        $back     = $mine && $about['ouvert'] && PluginControledepartTicket::peutEtreRevenu($f);
        // La liste est faite, il manque le contrôle de Socle : plus rien à répondre ici.
        $todo     = match (true) {
            $f === null => $denied === '',
            $active     => self::aRemplir($f),
            default     => $back && $about['atelier'],
        };
        $can      = $about['saisir'] && $about['niveau'] >= 2 && ($f === null || $mine) && ($active || $about['ouvert']);
        $ask      = $can && ($again || $todo);
        // Une fiche garde son niveau ; un nouveau passage prend celui du client.
        $level    = $active ? (int) $f['niveau_applique'] : $about['niveau'];
        $known    = $f === null ? PluginControledepartPassage::materielConnu($code) : null;
        $type     = $f['type_appareil'] ?? $known['type'] ?? '';
        if ($f !== null && $f['date_controle'] === null && $type === 'autre') {
            $type = '';
        }
        $note = '';
        if ($ask && $f !== null) {
            $note = match (true) {
                PluginControledepartDecision::enDefaut($f) && (int) ($f['liste_ok'] ?? 1) === 0 => $level >= 3
                    ? __('Contrôle enregistré avec un défaut : aucune demande n\'est partie. Corriger le PC, puis répondre de nouveau.', 'controledepart')
                    : __('Contrôle enregistré avec un défaut. Corriger le PC, puis répondre de nouveau.', 'controledepart'),
                $f['statut'] === 'refuse'                         => sprintf(__('Refusé par %1$s : %2$s.', 'controledepart'), $f['refus_par'], $f['refus_motif'] . ($f['refus_precision'] !== '' ? ', ' . $f['refus_precision'] : '')),
                in_array($f['statut'], ['valide', 'force'], true) => __('Déjà validé : refaire le contrôle annule la validation.', 'controledepart'),
                $f['statut'] === 'parti'                          => __('Déjà parti : un nouveau contrôle ouvre une nouvelle fiche.', 'controledepart'),
                default                                           => '',
            };
        }
        $detail = match (true) {
            $denied !== ''      => $denied,
            $decision !== null  => $decision['message'] . ($back ? ' ' . __('Le ticket a été rouvert depuis : si le PC est revenu, refaire le contrôle.', 'controledepart') : ''),
            !$about['saisir']   => __('Contrôle à faire. Ce compte n\'a pas le droit de le saisir.', 'controledepart'),
            default             => '',
        };
        $boss = $level >= 3 && PluginControledepartResponsable::est();
        return [
            'cle'       => self::cle($code),
            'code'      => $code,
            'mode'      => $ask ? 'questions' : 'resume',
            // Pas encore de fiche pour ce passage : aucune demande n'est partie.
            'nouveau'   => $todo && !$active,
            'refait'    => $again,
            'badge'     => $f === null ? '' : PluginControledepartPassage::badge((string) $f['statut'], (bool) $f['auto_valide']),
            'url'       => $f === null || !PluginControledepartPassage::canView() ? '' : PluginControledepartPassage::getFormURLWithID((int) $f['id']),
            'detail'    => $detail,
            'bon'       => '',
            'refaire'   => $can && !$ask && $f !== null,
            'note'      => $note,
            'type'      => in_array($type, PluginControledepartConfig::TYPES, true) ? $type : '',
            'sortie'    => $active && $f['date_controle'] !== null ? $f['type_sortie'] : 'normal',
            // Un numéro d'inventaire n'est pas un numéro de série : la personne le confirme ou scanne le vrai.
            'inventaire' => $f === null && PluginControledepartCode::estInventaire($code),
            'boss'      => $boss,
            'niveau'    => $level,
            'empreinte' => md5(json_encode([$ask, $again, $boss, $level, $f['id'] ?? 0, $f['statut'] ?? '', $f['liste_ok'] ?? null, $f['socle_ok'] ?? null, $detail])),
        ];
    }

    /** Fiche active dont la liste reste à remplir. */
    private static function aRemplir(array $f): bool
    {
        return $f['statut'] === 'refuse' || ($f['statut'] === 'en_preparation' && (int) $f['liste_ok'] !== 1);
    }

    public static function cle(string $code): string
    {
        return 'p' . substr(md5(PluginControledepartCode::nettoyer($code)), 0, 12);
    }

    /** Même carte, réponse à une page déjà ouverte. */
    public static function etat(int $tickets_id, string $contexte, array $options): array
    {
        $data = self::donnees($tickets_id, $contexte, $options);
        if ($data === null) {
            return ['vide' => true, 'ferme' => false];
        }
        $twig = TemplateRenderer::getInstance();
        return [
            'vide'  => false,
            'ferme' => $data['ferme'],
            'pcs'   => array_map(static fn(array $pc): array => [
                'cle'       => $pc['cle'],
                'empreinte' => $pc['empreinte'],
                'html'      => $twig->render('@controledepart/carte_pc.html.twig', ['pc' => $pc] + $data),
            ], $data['pcs']),
            'suite' => $twig->render('@controledepart/carte_suite.html.twig', $data),
        ];
    }

    /** Onglet « Signatures (rapports) » d'un ticket. */
    public static function onglet(int $tickets_id): string
    {
        $ticket = new Ticket();
        if (!PluginControledepartPassage::canView() || !$ticket->getFromDB($tickets_id)) {
            return '';
        }
        $data = PluginControledepartEcran::ticket($ticket);
        return $data['fiches'] === [] && !$data['attendu'] ? '' : TemplateRenderer::getInstance()->render('@controledepart/carte_onglet.html.twig', $data);
    }

    // ---- Enregistrement ----------------------------------------------------------------------------------------------

    /**
     * Enregistre les réponses de la carte, pour tous les PC de la fenêtre à la fois.
     *
     * @param array $materiels lignes de la fenêtre : serial, marque, modele, avant
     * @param array $post      champs reçus
     * @param bool  $tout      vrai : chaque PC doit avoir sa réponse, tout est enregistré ou rien (rapport d'atelier). Faux :
     *                         les PC complets sont enregistrés, un PC sans aucune réponse est laissé, les autres sont refusés
     */
    public static function enregistrer(int $tickets_id, array $materiels, array $post, bool $tout): void
    {
        $ticket = new Ticket();
        if (!$ticket->getFromDB($tickets_id)) {
            throw new PluginControledepartRefus(__('Ce ticket n\'existe plus. Recharger la page.', 'controledepart'));
        }
        $entity = (int) $ticket->fields['entities_id'];
        if (PluginControledepartConfig::niveau('sav', $entity) < 2) {
            return;
        }
        $lines = [];
        foreach (is_array($post['cd_pc'] ?? null) ? $post['cd_pc'] : [] as $line) {
            if (is_array($line) && is_scalar($line['code'] ?? null)) {
                $lines[PluginControledepartCode::nettoyer($line['code'])] = $line;
            }
        }
        $pcs     = [];
        $renamed = PluginControledepartTicket::numerosCorriges($tickets_id);
        foreach ($materiels as $row) {
            $code   = PluginControledepartCode::nettoyer($row['serial'] ?? '');
            $before = PluginControledepartCode::nettoyer($row['avant'] ?? '');
            if ($code !== '' && $code === $before && isset($renamed[$code])) {
                // Ligne telle qu'à l'ouverture, numéro corrigé depuis sur la fiche : c'est le même PC.
                if (isset($lines[$code])) {
                    $lines[$renamed[$code]] ??= $lines[$code];
                    unset($lines[$code]);
                }
                $code = $before = $renamed[$code];
            }
            if ($code !== '') {
                $pcs[$code] ??= ['marque' => (string) ($row['marque'] ?? ''), 'modele' => (string) ($row['modele'] ?? ''), 'avant' => $before];
            }
        }
        // Un PC déjà suivi sur ce ticket peut être recontrôlé même s'il n'est plus dans la liste de la fenêtre.
        foreach (array_keys($lines) as $code) {
            $pcs[$code] ??= ['marque' => '', 'modele' => '', 'avant' => ''];
        }

        $open = PluginControledepartTicket::estOuvert($tickets_id);
        $enregistrer = static function (array $codes) use ($tickets_id, $entity, $open, $pcs, $lines, $post, $tout): void {
            foreach (array_intersect_key($pcs, array_flip($codes)) as $code => $pc) {
                $code = (string) $code;
                self::suivreCorrection($tickets_id, $code, $pc['avant'], $pcs);
                $known = PluginControledepartMoteur::ficheActive($code);
                if (!$open && ($known === null || (int) $known['tickets_id'] !== $tickets_id)) {
                    // Ticket résolu, rapport régénéré : le PC n'est plus là, rien à lui demander.
                    continue;
                }
                $line = $lines[$code] ?? null;
                if ($line === null && (!$tout || !self::attend($tickets_id, $code))) {
                    continue;
                }
                $denied = self::empeche($code, $tickets_id);
                if ($denied !== '' || $line === null) {
                    throw new PluginControledepartRefus($denied !== '' ? $denied : sprintf(__('%s : répondre aux questions de la carte « Contrôle départ ».', 'controledepart'), $code));
                }
                if (empty($line['confirme']) && $known === null && PluginControledepartCode::estInventaire($code)) {
                    throw new PluginControledepartRefus(sprintf(__('%s est un numéro d\'inventaire. Scanner le numéro de série du PC, ou cocher « C\'est bien le numéro de série ».', 'controledepart'), $code));
                }
                if (!in_array(self::texte($line, 'type_appareil'), PluginControledepartConfig::TYPES, true)) {
                    throw new PluginControledepartRefus(sprintf(__("%s : choisir le type d'appareil.", 'controledepart'), $code));
                }
                try {
                    PluginControledepartMoteur::controler([
                        'code'          => $code,
                        'origine'       => 'sav',
                        'tickets_id'    => $tickets_id,
                        'entities_id'   => $entity,
                        'type_appareil' => self::texte($line, 'type_appareil'),
                        'type_sortie'   => self::texte($line, 'type_sortie'),
                        'pc_ouvert'     => self::texte($line, 'pc_ouvert'),
                        'reponses'      => is_array($line['reponses'] ?? null) ? $line['reponses'] : [],
                        'source'        => 'rapport',
                        'refait'        => !empty($line['refait']),
                        'collegue'      => !empty($post['cd_collegue']),
                    ] + array_filter(['marque' => $pc['marque'], 'modele' => $pc['modele']]));
                } catch (PluginControledepartRefus $e) {
                    if (count($pcs) === 1 || $e instanceof PluginControledepartOccupe || str_contains($e->getMessage(), $code)) {
                        throw $e;
                    }
                    // Plusieurs PC : la phrase dit lequel.
                    throw new PluginControledepartRefus("$code : " . $e->getMessage(), 0, $e);
                }
            }
        };
        if ($tout) {
            PluginControledepartMoteur::executer(static fn() => $enregistrer(array_keys($pcs)));
            return;
        }
        $empty  = array_filter($lines, self::sansReponse(...));
        $denied = [];
        foreach (array_keys(count($empty) < count($lines) ? array_diff_key($pcs, $empty) : $pcs) as $code) {
            try {
                PluginControledepartMoteur::executer(static fn() => $enregistrer([$code]));
            } catch (PluginControledepartRefus $e) {
                $denied[] = $e->getMessage();
            }
        }
        if ($denied !== []) {
            throw new PluginControledepartRefus(implode(' ', array_unique($denied)));
        }
    }

    /** Rien n'a été répondu pour ce PC : ni ouvert ou non, ni un point, ni un envoi chez le constructeur. */
    private static function sansReponse(array $line): bool
    {
        $answers = array_filter(is_array($line['reponses'] ?? null) ? $line['reponses'] : [], static fn($a): bool => is_array($a) && ($a['reponse'] ?? '') !== '');
        return $answers === [] && self::texte($line, 'pc_ouvert') === '' && self::texte($line, 'type_sortie') !== 'envoi_constructeur';
    }

    private static function texte(array $line, string $key): string
    {
        return is_scalar($line[$key] ?? null) ? trim((string) $line[$key]) : '';
    }

    /** Numéro corrigé dans la liste des matériels : la fiche suit, au lieu d'attendre un PC qui n'existe pas. */
    private static function suivreCorrection(int $tickets_id, string $code, string $avant, array $pcs): void
    {
        if ($avant === '' || $avant === $code || isset($pcs[$avant]) || PluginControledepartMoteur::ficheActive($code) !== null) {
            return;
        }
        $old = PluginControledepartMoteur::ficheActive($avant);
        if ($old !== null && $old['origine'] === 'sav' && (int) $old['tickets_id'] === $tickets_id) {
            PluginControledepartMoteur::changerNumero((int) $old['id'], $code);
        }
    }

    /** Ce PC attend-il encore des réponses ? Non s'il a son contrôle sur ce ticket, ou s'il en est parti sans être revenu. */
    private static function attend(int $tickets_id, string $code): bool
    {
        $f = self::parCode($tickets_id)[$code] ?? null;
        return match (true) {
            $f === null || $f['statut'] === 'clos' => true,
            $f['statut'] === 'parti'               => PluginControledepartTicket::peutEtreRevenu($f),
            default                                => self::aRemplir($f),
        };
    }

    // ---- Rapport d'atelier -------------------------------------------------------------------------------------------

    /** @return array<int,array{titre:string,resultat:string,points:array}> */
    public static function pourRapport(int $tickets_id): array
    {
        $answers = ['ok' => __('OK', 'controledepart'), 'defaut' => __('Défaut', 'controledepart'), 'non_applicable' => __('Non applicable', 'controledepart')];
        $blocks  = [];
        foreach (PluginControledepartDecision::fichesDuTicket($tickets_id) as $f) {
            if ((int) $f['niveau'] < 2 || !in_array($f['statut'], PluginControledepartPassage::ACTIFS, true)) {
                continue;
            }
            foreach (PluginControledepartPassage::controles((int) $f['id']) as $check) {
                if (!$check['en_vigueur'] || $check['source'] === 'socle') {
                    continue;
                }
                $points = [];
                if ($check['pc_ouvert'] !== null) {
                    $points[] = [__('PC ouvert', 'controledepart'), $check['pc_ouvert'] ? _x('answer', 'Oui', 'controledepart') : _x('answer', 'Non', 'controledepart')];
                }
                foreach ($check['points'] as $point) {
                    $points[] = [(string) $point['libelle'], $answers[$point['reponse']] . ($point['commentaire'] !== '' ? ' : ' . $point['commentaire'] : '')];
                }
                $blocks[] = [
                    'titre'    => (string) $f['code'],
                    'resultat' => match (true) {
                        // Refusé, ou à recontrôler : l'ancien résultat ne vaut plus.
                        self::aRemplir($f)                             => __('À reprendre', 'controledepart'),
                        $check['type_sortie'] === 'envoi_constructeur' => __('Envoi chez le constructeur', 'controledepart'),
                        $check['resultat'] === 'conforme'              => __('Conforme', 'controledepart'),
                        default                                        => __('À reprendre', 'controledepart'),
                    },
                    'points'   => $points,
                ];
                break;
            }
        }
        return $blocks;
    }
}
