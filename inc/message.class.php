<?php

if (!defined('GLPI_ROOT')) {
    die("Sorry. You can't access this file directly");
}

/**
 * Lecture des messages reçus d'un outil relié. Chaque champ est vérifié (type, longueur, valeurs) avant toute écriture ;
 * un refus nomme le champ. Un champ inconnu est ignoré, rien n'est coupé en silence.
 */
class PluginControledepartMessage
{
    public const POINTS_MAX = 100;
    public const CODES_MAX  = 500;

    /** Avance tolérée sur l'heure du serveur, en secondes. */
    public const AVANCE = 600;

    // ---- Champs --------------------------------------------------------------------------------------------------------

    /** Valeur d'un champ (« equipement.marque »), null s'il manque. */
    private static function lire(array $m, string $champ)
    {
        $value = $m;
        $path  = [];
        foreach (explode('.', $champ) as $part) {
            if ($value === null) {
                return null;
            }
            if (!is_array($value) || ($value !== [] && array_is_list($value))) {
                throw PluginControledepartApiErreur::champ(implode('.', $path), __('un objet est attendu.', 'controledepart'));
            }
            $value  = $value[$part] ?? null;
            $path[] = $part;
        }
        return $value;
    }

    /** Les contrôles ont besoin d'un auteur, d'une date… : ce champ ne peut pas être vide. */
    private static function manque(string $champ): PluginControledepartApiErreur
    {
        return PluginControledepartApiErreur::champ($champ, __('ce champ est obligatoire.', 'controledepart'));
    }

    /** Texte sans espace au bord. Null quand il est absent ou vide. */
    private static function texte(array $m, string $champ, int $max, bool $requis = false, string $nom = ''): ?string
    {
        $value = self::lire($m, $champ);
        $nom   = $nom !== '' ? $nom : $champ;
        if ($value !== null && !is_string($value)) {
            throw PluginControledepartApiErreur::champ($nom, __('un texte est attendu.', 'controledepart'));
        }
        $value = trim((string) $value);
        if (mb_strlen($value) > $max) {
            throw PluginControledepartApiErreur::champ($nom, sprintf(__('%d caractères au plus.', 'controledepart'), $max));
        }
        $value = PluginControledepartCode::texte($value, $max);
        if ($value === '' && $requis) {
            throw self::manque($nom);
        }
        return $value === '' ? null : $value;
    }

    private static function booleen(array $m, string $champ, string $nom = ''): bool
    {
        $value = self::lire($m, $champ);
        if ($value !== null && !is_bool($value)) {
            throw PluginControledepartApiErreur::champ($nom !== '' ? $nom : $champ, __('true ou false est attendu.', 'controledepart'));
        }
        return $value === true;
    }

    private static function entier(array $m, string $champ): ?int
    {
        $value = self::lire($m, $champ);
        if ($value !== null && !is_int($value)) {
            throw PluginControledepartApiErreur::champ($champ, __('un nombre entier est attendu.', 'controledepart'));
        }
        return $value;
    }

    /** @param string[] $choix */
    private static function parmi(array $m, string $champ, array $choix, ?string $defaut = null, string $nom = ''): string
    {
        $value = self::lire($m, $champ);
        if ($value === null && $defaut !== null) {
            return $defaut;
        }
        if (!is_string($value) || !in_array($value, $choix, true)) {
            throw PluginControledepartApiErreur::champ($nom !== '' ? $nom : $champ, sprintf(__('une de ces valeurs est attendue : %s.', 'controledepart'), implode(', ', $choix)));
        }
        return $value;
    }

    /** Date ISO 8601 avec fuseau. @return int|null secondes depuis 1970 */
    private static function date(array $m, string $champ, bool $requis = false): ?int
    {
        $value = self::texte($m, $champ, 40, $requis);
        if ($value === null) {
            return null;
        }
        $parts = [];
        $ok    = preg_match('/^(\d{4})-(\d\d)-(\d\d)T(\d\d):(\d\d)(?::(\d\d)(?:[.,]\d+)?)?(?:Z|[+-](\d\d):?(\d\d))$/', $value, $parts) === 1
            && checkdate((int) $parts[2], (int) $parts[3], (int) $parts[1]) && (int) $parts[1] >= 2000 && (int) $parts[1] < 2038
            && (int) $parts[4] < 24 && (int) $parts[5] < 60 && (int) ($parts[6] ?? 0) < 60 && (int) ($parts[7] ?? 0) < 15 && (int) ($parts[8] ?? 0) < 60;
        $time = $ok ? strtotime(str_replace(',', '.', $value)) : false;
        if ($time === false) {
            throw PluginControledepartApiErreur::champ($champ, __('une date avec son fuseau est attendue, par exemple 2026-12-22T17:20:00+01:00.', 'controledepart'));
        }
        if ($time > time() + self::AVANCE) {
            throw PluginControledepartApiErreur::champ($champ, __("cette date est dans le futur. Régler l'heure du poste.", 'controledepart'), 'date_future');
        }
        return $time;
    }

    /** Numéro de série ou numéro interne, nettoyé. */
    private static function numero(array $m, string $champ, bool $interne = false): string
    {
        $raw   = self::lire($m, $champ);
        $error = static fn(string $text): PluginControledepartApiErreur => PluginControledepartApiErreur::champ($champ, $text, 'numero_invalide');
        if ($raw !== null && !is_string($raw)) {
            throw PluginControledepartApiErreur::champ($champ, __('un texte est attendu.', 'controledepart'));
        }
        if (mb_strlen((string) $raw) > PluginControledepartCode::MAX) {
            throw PluginControledepartApiErreur::champ($champ, sprintf(__('%d caractères au plus.', 'controledepart'), PluginControledepartCode::MAX));
        }
        $code = PluginControledepartCode::nettoyer((string) $raw);
        // « ß » devient « SS » : le numéro peut s'allonger en passant en majuscules.
        if (mb_strlen($code) > PluginControledepartCode::MAX) {
            throw PluginControledepartApiErreur::champ($champ, sprintf(__('%d caractères au plus.', 'controledepart'), PluginControledepartCode::MAX));
        }
        if (PluginControledepartCode::estBidon($code)) {
            throw $error(__("ce n'est pas un vrai numéro de série. Relire l'étiquette, ou donner un numéro interne au PC.", 'controledepart'));
        }
        if ($interne && !PluginControledepartCode::estInterne($code)) {
            throw $error(__('un numéro interne a de 6 à 40 lettres majuscules, chiffres ou tirets.', 'controledepart'));
        }
        return $code;
    }

    // ---- Messages --------------------------------------------------------------------------------------------------------

    /** Identifiant de l'envoi, un UUID en minuscules. */
    public static function evenement(array $m): string
    {
        $id = self::lire($m, 'evenement_id');
        if (!is_string($id) || preg_match('/^[0-9a-f]{8}(?:-[0-9a-f]{4}){3}-[0-9a-f]{12}$/iD', $id) !== 1) {
            throw PluginControledepartApiErreur::champ('evenement_id', __('un UUID est attendu.', 'controledepart'));
        }
        return strtolower($id);
    }

    /** Contrôle terminé. @return array<string,mixed> ce que lit PluginControledepartMoteur::recevoirControle() */
    public static function controle(array $m): array
    {
        $intern = self::booleen($m, 'equipement.numero_interne');
        $entity = self::entier($m, 'client.glpi_entite_id');
        $wanted = self::entier($m, 'commande.quantite_prevue');
        if ($wanted !== null && ($wanted < 1 || $wanted > 100000)) {
            throw PluginControledepartApiErreur::champ('commande.quantite_prevue', __('un nombre de 1 à 100000 est attendu.', 'controledepart'));
        }
        $points = self::points($m);
        // Un résultat manquant se déduit des points ; un « dossier » n'a besoin ni de l'un ni des autres.
        $nature = self::parmi($m, 'controle.nature', ['nouveau', 'correction', 'dossier']);
        $result = self::lire($m, 'controle.resultat') === null && ($points !== [] || $nature === 'dossier') ? null
            : self::parmi($m, 'controle.resultat', ['conforme', 'non_conforme']);
        self::texte($m, 'deploiement.id', 64);
        self::date($m, 'deploiement.termine_le');
        $order = PluginControledepartCode::commande(self::texte($m, 'commande.reference', 64) ?? '');
        if (mb_strlen($order) > 64) {
            throw PluginControledepartApiErreur::champ('commande.reference', sprintf(__('%d caractères au plus.', 'controledepart'), 64));
        }

        return [
            'code'           => self::numero($m, 'equipement.numero_serie', $intern),
            'brut'           => (string) self::lire($m, 'equipement.numero_serie'),
            'numero_interne' => $intern,
            'marque'         => (string) self::texte($m, 'equipement.marque', 64),
            'modele'         => (string) self::texte($m, 'equipement.modele', 128),
            'type_appareil'  => self::parmi($m, 'equipement.type', PluginControledepartConfig::TYPES, 'autre'),
            'entite'         => $entity,
            'entite_connue'  => $entity !== null && $entity >= 0 && countElementsInTable('glpi_entities', ['id' => $entity]) > 0,
            'client_code'    => self::texte($m, 'client.code', 64),
            'client_nom'     => self::texte($m, 'client.nom', 255),
            'commande'       => $order,
            'quantite'       => $wanted,
            'lot_termine'    => self::booleen($m, 'commande.lot_termine'),
            'type_sortie'    => self::parmi($m, 'type_sortie', array_keys(PluginControledepartPassage::sorties())),
            'identifiant'    => self::texte($m, 'technicien.identifiant', 128),
            'technicien'     => (string) self::texte($m, 'technicien.nom', 255, true),
            'authentifie'    => self::booleen($m, 'technicien.authentifie'),
            'controle_id'    => (string) self::texte($m, 'controle.id', 64, true),
            'nature'         => $nature,
            'termine'        => (int) self::date($m, 'controle.termine_le', true),
            'emis'           => (int) self::date($m, 'emis_le', true),
            'pc_ouvert'      => self::lire($m, 'controle.pc_ouvert') === null ? null : (int) self::booleen($m, 'controle.pc_ouvert'),
            'points'         => $points,
            // Les points gagnent : le résultat annoncé ne compte que s'il n'y en a aucun.
            'resultat'       => $points !== [] ? PluginControledepartListe::resultat($points) : $result,
        ];
    }

    /** @return array<int,array<string,mixed>> réponses, comme celles d'un contrôle saisi dans GLPI */
    private static function points(array $m): array
    {
        $list = self::lire($m, 'controle.points') ?? [];
        if (!is_array($list) || !array_is_list($list)) {
            throw PluginControledepartApiErreur::champ('controle.points', __('une liste est attendue.', 'controledepart'));
        }
        if (count($list) > self::POINTS_MAX) {
            throw PluginControledepartApiErreur::champ('controle.points', sprintf(__('%d points au plus.', 'controledepart'), self::POINTS_MAX));
        }
        $points = [];
        foreach ($list as $i => $point) {
            $at = 'controle.points[' . $i . ']';
            if (!is_array($point) || ($point !== [] && array_is_list($point))) {
                throw PluginControledepartApiErreur::champ($at, __('un objet est attendu.', 'controledepart'));
            }
            $code = (string) self::texte($point, 'code', 64, true, $at . '.code');
            if (preg_match('/^[A-Za-z0-9_-]+$/', $code) !== 1) {
                throw PluginControledepartApiErreur::champ($at . '.code', __('lettres, chiffres, « _ » et « - » seulement.', 'controledepart'));
            }
            $points[] = [
                'rang'        => $i + 1,
                'code'        => $code,
                'libelle'     => (string) self::texte($point, 'libelle', 255, true, $at . '.libelle'),
                'obligatoire' => isset($point['obligatoire']) ? self::booleen($point, 'obligatoire', $at . '.obligatoire') : throw self::manque($at . '.obligatoire'),
                'reponse'     => self::parmi($point, 'reponse', ['ok', 'defaut', 'non_applicable'], null, $at . '.reponse'),
                'valeur'      => (string) self::texte($point, 'valeur', 255, false, $at . '.valeur'),
                'commentaire' => (string) self::texte($point, 'commentaire', 1000, false, $at . '.commentaire'),
                'auto'        => self::booleen($point, 'auto', $at . '.auto'),
            ];
        }
        return $points;
    }

    /** Début d'un déploiement. @return array{code:string,date:int} */
    public static function deploiement(array $m): array
    {
        self::parmi($m, 'type', ['deploiement_demarre']);
        return ['code' => self::numero($m, 'numero_serie'), 'date' => (int) self::date($m, 'date', true)];
    }

    /** Départ enregistré au kiosque. @return array<string,mixed> */
    public static function sortie(array $m): array
    {
        $without = self::booleen($m, 'sans_pc');
        $list    = self::lire($m, 'codes') ?? [];
        if (!is_array($list) || !array_is_list($list)) {
            throw PluginControledepartApiErreur::champ('codes', __('une liste est attendue.', 'controledepart'));
        }
        if (count($list) > self::CODES_MAX) {
            throw PluginControledepartApiErreur::champ('codes', sprintf(__('%d codes au plus.', 'controledepart'), self::CODES_MAX));
        }
        $codes = [];
        foreach ($list as $i => $code) {
            if (!is_string($code) || trim($code) === '') {
                throw PluginControledepartApiErreur::champ("codes[$i]", __('un code est attendu.', 'controledepart'));
            }
            if (mb_strlen($code) > 255) {
                throw PluginControledepartApiErreur::champ("codes[$i]", sprintf(__('%d caractères au plus.', 'controledepart'), 255));
            }
            $codes[PluginControledepartCode::nettoyer($code)] = trim($code);
        }
        if ($codes === [] && !$without) {
            throw PluginControledepartApiErreur::champ('codes', __('scanner au moins un code, ou indiquer « sans_pc ».', 'controledepart'));
        }
        $forced = null;
        if (self::lire($m, 'forcage') !== null) {
            $forced = [
                'par'       => (string) self::texte($m, 'forcage.par', 255),
                'motif'     => (string) self::texte($m, 'forcage.motif', 255),
                'precision' => (string) self::texte($m, 'forcage.precision', 1000),
                'date'      => self::date($m, 'forcage.date'),
                'cause'     => (string) self::texte($m, 'forcage.cause', 64),
            ];
        }
        return [
            'mode'         => self::parmi($m, 'mode', ['transporteur', 'technicien']),
            'codes'        => array_values($codes),
            'colis'        => (string) self::texte($m, 'colis', 255),
            'transporteur' => (string) self::texte($m, 'transporteur', 255),
            'operateur'    => (string) self::texte($m, 'operateur', 255),
            'poste'        => (string) self::texte($m, 'poste', 255),
            'date'         => (int) self::date($m, 'date', true),
            'forcage'      => $forced,
        ];
    }
}
