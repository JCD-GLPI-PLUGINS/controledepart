<?php

/**
 * Carte « Contrôle départ » d'une fenêtre déjà ouverte : son état (GET, ne change rien), ou une demande (POST).
 *
 * Réponses en JSON. Un refus de règle répond 200 avec `ok` à faux et son message : la page le montre et garde la saisie.
 */

header('Content-Type: application/json; charset=UTF-8');
Html::header_nocache();

$post = $_SERVER['REQUEST_METHOD'] === 'POST';
$in   = $post ? $_POST : $_GET;
$end  = static function (array $answer, int $code = 200): never {
    http_response_code($code);
    echo json_encode($answer, JSON_UNESCAPED_UNICODE | JSON_INVALID_UTF8_SUBSTITUTE);
    exit;
};
$denied = static fn(): never => $end(['ok' => false, 'message' => __('Ce compte n\'a pas le droit de faire cette action. Demander à un responsable ou à un administrateur.', 'controledepart')], 403);

if ((int) Session::getLoginUserID() <= 0 || Session::getCurrentInterface() !== 'central') {
    $denied();
}
$ticket     = new Ticket();
$tickets_id = is_scalar($in['ticket'] ?? null) ? (int) $in['ticket'] : 0;
$context = in_array($in['contexte'] ?? '', ['atelier', 'rapport', 'bon'], true) ? $in['contexte'] : 'rapport';
// Un livreur fait signer sans saisir de contrôle : voir l'état d'un ticket ou d'un bon qu'il peut lire lui suffit.
$input   = PluginControledepartCarte::peutSaisir();
$action  = $post ? (string) (is_scalar($in['action'] ?? null) ? $in['action'] : '') : 'etat';
if (!$input && ($context === 'atelier' ? $action !== 'etat' || !PluginControledepartPassage::canView() : !in_array($action, ['etat', 'verifier'], true))) {
    $denied();
}
$strings = static fn($list): array => array_slice(array_values(array_filter(is_array($list) ? $list : [], is_scalar(...))), 0, 100);
$rows    = array_values(array_filter(is_array($in['materiels'] ?? null) ? $in['materiels'] : [], is_array(...)));
$bons    = PluginControledepartCarte::bons(array_map('intval', array_slice($strings($in['bons'] ?? null), 0, 50)));
// Un bon se signe parfois sans avoir accès à son ticket : son état se lit alors par le bon, sans rien pouvoir saisir.
if ($tickets_id > 0 && !$ticket->can($tickets_id, READ)
    && ($context !== 'bon' || !in_array($action, ['etat', 'verifier'], true) || !in_array($tickets_id, $bons['tickets_id'] ?? [], true))) {
    $denied();
}
$options = [
    'codes'   => $rows !== [] ? array_column($rows, 'serial') : $strings($in['codes'] ?? null),
    'atelier' => !empty($in['atelier']),
    'refaire' => $strings($in['refaire'] ?? null),
    'signature' => ($in['signature'] ?? '1') !== '0',
] + $bons;
if ($tickets_id === 0 && ($options['bons'] ?? []) === []) {
    $denied();
}

try {
    $message = '';
    if ($post) {
        switch ($action) {
            case 'demander':
                if ($tickets_id === 0) {
                    $denied();
                }
                PluginControledepartCarte::enregistrer($tickets_id, $rows, $in, false);
                $options['refaire'] = [];
                $message = __('Contrôle enregistré.', 'controledepart');
                break;

            case 'verifier':
                // Rapport d'atelier : tout ce que ferait l'envoi, puis annulé. Signature : la décision seule.
                if ($context === 'atelier') {
                    PluginControledepartMoteur::essayer(static fn() => PluginControledepartCarte::enregistrer($tickets_id, $rows, $in, true));
                } else {
                    $decision = PluginControledepartPasserelle::peutPartir(PluginControledepartCarte::sujet($tickets_id, $context, $options));
                    if (!$decision['autorise'] && !PluginControledepartCarte::dejaSigne($tickets_id, $context, $options)) {
                        throw new PluginControledepartRefus($decision['message']);
                    }
                }
                break;

            case 'sans_materiel':
                if ($tickets_id === 0) {
                    $denied();
                }
                PluginControledepartMoteur::executer(static fn() => PluginControledepartTicket::declarerSansMateriel($tickets_id));
                $message = __('Aucun matériel concerné : réponse enregistrée.', 'controledepart');
                break;

            default:
                $denied();
        }
    }
    // La session a été rouverte depuis un autre onglet : la fenêtre restée ouverte a besoin d'un nouveau jeton.
    $jeton = !$post && !empty($in['jeton']) ? ['csrf' => Session::getNewCSRFToken()] : [];
    $end($jeton + ['ok' => true, 'message' => $message, 'etat' => PluginControledepartCarte::etat($tickets_id, $context, $options)]);
} catch (PluginControledepartRefus $e) {
    $end(['ok' => false, 'message' => $e->getMessage(), 'etat' => PluginControledepartCarte::etat($tickets_id, $context, $options)]);
} catch (Throwable $e) {
    PluginControledepartJournal::panne($e);
    $end(['ok' => false, 'panne' => true, 'message' => __('Contrôle départ ne répond pas. Prévenir un administrateur.', 'controledepart')], 500);
}
