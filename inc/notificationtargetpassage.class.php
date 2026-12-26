<?php

if (!defined('GLPI_ROOT')) {
    die("Sorry. You can't access this file directly");
}

/**
 * Notifications natives de GLPI. Destinataires proposés : les responsables et le technicien, modifiables comme tous les
 * autres dans Configuration → Notifications. Un bouton de mail ouvre une fiche, il ne valide jamais rien.
 */
class PluginControledepartNotificationTargetPassage extends NotificationTarget
{
    private const RESPONSABLES = 8801;
    private const TECHNICIEN   = 8802;

    private const COMMENT = 'Created by plugin controledepart';

    public function getEvents()
    {
        return [
            'demande'      => __('PC à vérifier', 'controledepart'),
            'refus'        => __('PC refusé', 'controledepart'),
            'relance'      => __('PC toujours en attente (rappel)', 'controledepart'),
            'force'        => __('Départ forcé', 'controledepart'),
            'non_controle' => __('Départ non contrôlé', 'controledepart'),
        ];
    }

    // ---- Envoi ----------------------------------------------------------------------------------------------------

    /**
     * Un seul mail pour toutes ces fiches.
     *
     * @param int[] $ids
     */
    public static function envoyer(string $event, array $ids, array $options = []): void
    {
        $fiche = new PluginControledepartPassage();
        if ($ids === [] || !$fiche->getFromDB((int) reset($ids))) {
            return;
        }
        NotificationEvent::raiseEvent($event, $fiche, $options + ['fiches' => $ids, 'entities_id' => (int) $fiche->fields['entities_id']]);
    }

    // ---- Destinataires ----------------------------------------------------------------------------------------------

    public function addAdditionalTargets($event = '')
    {
        $this->addTarget(self::RESPONSABLES, __('Responsables de Contrôle départ', 'controledepart'));
        $this->addTarget(self::TECHNICIEN, __('Technicien qui a préparé le PC', 'controledepart'));
    }

    public function addSpecificTargets($data, $options)
    {
        switch ((int) $data['items_id']) {
            case self::RESPONSABLES:
                foreach (PluginControledepartResponsable::liste() as $users_id) {
                    // « Départ forcé » prévient les autres responsables, pas celui qui vient de le faire.
                    if (($options['users_id'] ?? 0) !== $users_id || !in_array($this->raiseevent, ['force'], true)) {
                        $this->ajouterUtilisateur($users_id);
                    }
                }
                break;
            case self::TECHNICIEN:
                $this->ajouterUtilisateur((int) ($options['technicien'] ?? $this->obj->fields['users_id_tech'] ?? 0));
                break;
        }
    }

    private function ajouterUtilisateur(int $users_id): void
    {
        $user = new User();
        if ($users_id > 0 && $user->getFromDB($users_id) && $user->fields['is_active'] && !$user->fields['is_deleted']) {
            $this->addToRecipientsList(['users_id' => $users_id, 'language' => $user->fields['language'], 'usertype' => NotificationTarget::GLPI_USER]);
        }
    }

    // ---- Contenu ---------------------------------------------------------------------------------------------------

    public function addDataForTemplate($event, $options = [])
    {
        global $DB;

        $ids  = array_map('intval', $options['fiches'] ?? [$this->obj->getID()]);
        $rows = [];
        foreach ($DB->request(['FROM' => PluginControledepartPassage::getTable(), 'WHERE' => ['id' => $ids], 'ORDER' => 'id']) as $row) {
            $rows[] = $row;
        }
        if ($rows === []) {
            return;
        }
        $lots    = array_unique(array_column($rows, 'plugin_controledepart_lots_id'));
        $lot     = count($rows) > 1 && count($lots) === 1 && (int) $lots[0] > 0
            ? $DB->request(['FROM' => PluginControledepartLot::getTable(), 'WHERE' => ['id' => (int) $lots[0]]])->current()
            : null;
        $clients = array_values(array_unique(array_map(PluginControledepartPassage::client(...), $rows)));
        $people  = array_values(array_unique(array_filter(array_column($rows, 'tech_nom'))));
        $many    = static fn(array $list): string => count($list) > 3 ? implode(', ', array_slice($list, 0, 3)) . ', …' : implode(', ', $list);
        // GLPI garde comme du HTML une valeur qui y ressemble : un modèle tapé ne doit jamais devenir un lien dans un mail.
        $plain   = static fn($text): string => str_replace(['<', '>'], ['‹', '›'], (string) $text);

        // Rappel de plusieurs demandes : la liste « À vérifier ». Sinon, la bonne page directement.
        $path = match (true) {
            count($rows) === 1 => '/front/passage.form.php?id=' . $rows[0]['id'],
            $lot !== null      => '/front/lot.form.php?id=' . $lot['id'],
            $event === 'refus' => '/front/passage.php',
            default            => '/front/averifier.php',
        };
        $this->data['##depart.action##']     = $this->getEvents()[$event] ?? $event;
        $this->data['##depart.objet##']      = $plain($lot !== null
            ? sprintf(__('%1$s, %2$d PC', 'controledepart'), $lot['name'], count($rows))
            : (count($rows) === 1 ? trim($rows[0]['code'] . ' ' . $rows[0]['modele']) : sprintf(__('%d PC', 'controledepart'), count($rows))));
        $this->data['##depart.client##']     = $plain($many($clients));
        $this->data['##depart.technicien##'] = $plain($many($people));
        $this->data['##depart.date##']       = Html::convDateTime(min(array_map(static fn(array $r): string => (string) ($r['date_demande'] ?? $r['date_mod']), $rows)));
        $this->data['##depart.nombre##']     = (string) count($rows);
        $this->data['##depart.auteur##']     = $plain($options['auteur'] ?? '');
        $this->data['##depart.motif##']      = $plain($options['motif'] ?? '');
        $this->data['##depart.precision##']  = $plain($options['precision'] ?? '');
        $this->data['##depart.defaut##']     = $plain($options['defaut'] ?? $rows[0]['code']);
        $this->data['##depart.url##']        = PluginControledepartConfig::fullUrl($path);
        foreach (array_slice($rows, 0, 50) as $row) {
            $this->data['pcs'][] = [
                '##pc.numero##'     => $plain($row['code']),
                '##pc.modele##'     => $plain(trim($row['marque'] . ' ' . $row['modele'])),
                '##pc.client##'     => $plain(PluginControledepartPassage::client($row)),
                '##pc.technicien##' => $plain($row['tech_nom']),
                '##pc.commande##'   => $plain($row['commande']),
                '##pc.ticket##'     => (int) $row['tickets_id'] > 0 ? (string) $row['tickets_id'] : '',
                '##pc.etat##'       => PluginControledepartPassage::statuts()[$row['statut']] ?? (string) $row['statut'],
                '##pc.url##'        => PluginControledepartConfig::fullUrl('/front/passage.form.php?id=' . $row['id']),
            ];
        }

        $this->getTags();
        foreach ($this->tag_descriptions[NotificationTarget::TAG_LANGUAGE] as $tag => $values) {
            $this->data[$tag] ??= $values['label'];
        }
    }

    public function getTags()
    {
        $tags = [
            'depart.action'     => __('Événement', 'controledepart'),
            'depart.objet'      => __('PC ou lot', 'controledepart'),
            'depart.client'     => __('Client', 'controledepart'),
            'depart.technicien' => __('Préparé par', 'controledepart'),
            'depart.date'       => __('Demandé le', 'controledepart'),
            'depart.nombre'     => __('Nombre de PC', 'controledepart'),
            'depart.auteur'     => __('Personne qui a agi', 'controledepart'),
            'depart.motif'      => __('Motif', 'controledepart'),
            'depart.precision'  => __('Précision', 'controledepart'),
            'depart.defaut'     => __('PC en défaut (refus)', 'controledepart'),
            'depart.url'        => __('Adresse de la page', 'controledepart'),
            'pc.numero'         => __('Numéro de série', 'controledepart'),
            'pc.modele'         => __('Marque et modèle', 'controledepart'),
            'pc.client'         => __('Client du PC', 'controledepart'),
            'pc.technicien'     => __('PC préparé par', 'controledepart'),
            'pc.commande'       => __('Bon de commande', 'controledepart'),
            'pc.ticket'         => __('Ticket'),
            'pc.etat'           => __('État', 'controledepart'),
            'pc.url'            => __('Adresse de la fiche', 'controledepart'),
        ];
        foreach ($tags as $tag => $label) {
            $this->addTagToList(['tag' => $tag, 'label' => $label, 'value' => true]);
        }
        $this->addTagToList(['tag' => 'pcs', 'label' => __('PC', 'controledepart'), 'foreach' => true]);
        asort($this->tag_descriptions);
        return $this->tag_descriptions;
    }

    // ---- Modèles livrés ----------------------------------------------------------------------------------------------

    /** @return array<string,array<string,mixed>> événement => modèle de mail */
    public static function modeles(): array
    {
        global $DB;

        $m    = PluginControledepartMailtemplate::class;
        $list = '<p style="margin:0 0 6px;font-size:13px;color:#5b6270">PC concernés</p>'
            . '##FOREACHpcs##<p style="margin:0 0 4px"><strong>##pc.numero##</strong> ##pc.modele##</p>##ENDFOREACHpcs##<p style="margin:0 0 14px"></p>';
        $foot = $m::linkFoot('##depart.url##');
        $text = [
            'demande' => ['Demande de validation', 'Contrôle départ : à vérifier, ##depart.objet##', 'PC à vérifier',
                $m::p('Un contrôle est terminé. Le PC attend un responsable avant de partir.')
                . $m::rows([['Client', '##depart.client##'], ['Préparé par', '##depart.technicien##'], ['Demandé le', '##depart.date##'], ['Nombre de PC', '##depart.nombre##']])
                . $list . $m::button('Ouvrir', '##depart.url##')],
            'refus' => ['Refus', 'Contrôle départ : refusé, ##depart.objet##', 'PC refusé',
                $m::p('Corriger le PC en défaut, puis refaire le contrôle de tous les PC ci-dessous.')
                . $m::rows([['PC en défaut', '##depart.defaut##'], ['Motif', '##depart.motif##'], ['Précision', '##depart.precision##'], ['Refusé par', '##depart.auteur##'], ['Client', '##depart.client##']])
                . $list . $m::button('Ouvrir la fiche', '##depart.url##')],
            'relance' => ['Rappel', 'Contrôle départ : ##depart.nombre## PC en attente', 'PC toujours en attente',
                $m::p('Ces PC attendent un responsable.')
                . $m::rows([['Client', '##depart.client##'], ['Nombre de PC', '##depart.nombre##'], ['Le plus ancien', '##depart.date##']])
                . $list . $m::button('Ouvrir', '##depart.url##')],
            'force' => ['Départ forcé', 'Contrôle départ : départ forcé, ##depart.objet##', 'Départ forcé',
                $m::p('Un responsable a autorisé un départ sans validation.')
                . $m::rows([['Forcé par', '##depart.auteur##'], ['Motif', '##depart.motif##'], ['Précision', '##depart.precision##'], ['Client', '##depart.client##']])
                . $list . $m::button('Ouvrir', '##depart.url##')],
            'non_controle' => ['Départ non contrôlé', 'Contrôle départ : départ non contrôlé, ##depart.objet##', 'Départ non contrôlé',
                $m::p('Ce PC est parti sans validation. Vérifier avec la personne qui l\'a fait partir, et prévenir le client si besoin.')
                . $m::rows([['Client', '##depart.client##'], ['Préparé par', '##depart.technicien##'], ['Enregistré par', '##depart.auteur##'], ['Précision', '##depart.precision##']])
                . $list . $m::button('Ouvrir', '##depart.url##')],
        ];
        $ids = [];
        foreach ($DB->request(['SELECT' => ['id', 'name'], 'FROM' => 'glpi_notificationtemplates', 'WHERE' => ['itemtype' => PluginControledepartPassage::class]]) as $row) {
            $ids[$row['name']] ??= (int) $row['id'];
        }
        $defs = [];
        foreach ($text as $event => [$label, $subject, $title, $inner]) {
            $html         = $m::frame($title, $inner, $foot);
            $name         = 'Contrôle départ : ' . mb_strtolower($label);
            $defs[$event] = ['id' => $ids[$name] ?? 0, 'name' => $name, 'label' => $label, 'subject' => $subject, 'html' => $html, 'text' => $m::text($html), 'previous' => []];
        }
        return $defs;
    }

    /**
     * Modèle utilisé aujourd'hui par chaque mail : celui de la notification de GLPI, seul endroit où il est rangé.
     *
     * @return array<string,array{nom:string,notification:int,actif:bool,lien:int,modele:int}> événement => modèle (0 : aucun, le mail ne part pas)
     */
    public static function choix(): array
    {
        global $DB;

        $list = [];
        foreach ((new self())->getEvents() as $event => $name) {
            $row = $DB->request(['SELECT' => ['id', 'is_active'], 'FROM' => 'glpi_notifications', 'WHERE' => ['itemtype' => PluginControledepartPassage::class, 'event' => $event],
                'ORDER' => ['is_active DESC', 'id'], 'LIMIT' => 1])->current();
            if ($row === null) {
                continue;
            }
            $link = $DB->request(['FROM' => 'glpi_notifications_notificationtemplates', 'WHERE' => ['notifications_id' => (int) $row['id'], 'mode' => Notification_NotificationTemplate::MODE_MAIL], 'ORDER' => 'id', 'LIMIT' => 1])->current();
            $id   = (int) ($link['notificationtemplates_id'] ?? 0);
            $list[$event] = ['nom' => $name, 'notification' => (int) $row['id'], 'actif' => (bool) $row['is_active'], 'lien' => (int) ($link['id'] ?? 0),
                'modele' => countElementsInTable('glpi_notificationtemplates', ['id' => $id]) > 0 ? $id : 0];
        }
        return $list;
    }

    /** @return array<string,string> balises utilisables dans un modèle, quel que soit son type */
    public static function balises(): array
    {
        $list = [];
        foreach ((new self())->getTags()[NotificationTarget::TAG_VALUE] ?? [] as $tag => $data) {
            if (preg_match('/^##FOREACH (FIRST|LAST)/', $tag) !== 1) {
                $list[$tag] = (string) $data['label'];
            }
        }
        ksort($list);
        return $list;
    }

    /** Enregistre les modèles choisis (champs « mail_… »). @return string[] erreurs */
    public static function choisir(array $post): array
    {
        global $CFG_GLPI;

        $changes = [];
        foreach (self::choix() as $event => $mail) {
            $id = is_scalar($post['mail_' . $event] ?? null) ? (int) $post['mail_' . $event] : 0;
            if ($id <= 0 || $id === $mail['modele']) {
                continue;
            }
            if (countElementsInTable('glpi_notificationtemplates', ['id' => $id]) === 0) {
                return [sprintf(__('%s : ce modèle de mail n\'existe plus. En choisir un autre.', 'controledepart'), $mail['nom'])];
            }
            // GLPI n'envoie rien, sans le dire, quand un modèle n'a pas de texte pour la personne.
            if (countElementsInTable('glpi_notificationtemplatetranslations', ['notificationtemplates_id' => $id, 'language' => ['', $CFG_GLPI['language']]]) === 0) {
                return [sprintf(__('%1$s : le modèle « %2$s » n\'a pas encore de texte. Lui ajouter une traduction, ou en choisir un autre.', 'controledepart'), $mail['nom'], Dropdown::getDropdownName('glpi_notificationtemplates', $id))];
            }
            $changes[] = $mail + ['choisi' => $id];
        }
        $refus = __('%s : modèle pas changé. Il faut aussi le droit de modifier les notifications de GLPI.', 'controledepart');
        if ($changes !== [] && !Notification::canUpdate()) {
            return [sprintf($refus, $changes[0]['nom'])];
        }
        foreach ($changes as $mail) {
            $link   = new Notification_NotificationTemplate();
            $wanted = ['notifications_id' => $mail['notification'], 'mode' => Notification_NotificationTemplate::MODE_MAIL, 'notificationtemplates_id' => $mail['choisi']];
            $done   = match (true) {
                // Pas de modèle, ou un modèle disparu dont il reste le lien.
                $mail['modele'] === 0 => ($mail['lien'] === 0 || $link->delete(['id' => $mail['lien']], true)) && $link->add($wanted),
                // Déjà relié à ce mail, à côté du modèle affiché : il reste seul.
                countElementsInTable('glpi_notifications_notificationtemplates', $wanted) > 0 => $link->delete(['id' => $mail['lien']], true),
                default => $link->update(['id' => $mail['lien'], 'notificationtemplates_id' => $mail['choisi']]),
            };
            if (!$done) {
                return [sprintf($refus, $mail['nom'])];
            }
        }
        return [];
    }

    /** Crée ce qui manque, met à jour les modèles jamais modifiés. Le reste est à l'administrateur. */
    public static function install(): void
    {
        $defs = self::modeles();
        foreach ($defs as $event => $def) {
            if (countElementsInTable('glpi_notifications', ['itemtype' => PluginControledepartPassage::class, 'event' => $event]) > 0) {
                continue;
            }
            $templates_id     = $def['id'] ?: PluginControledepartMailtemplate::create($def['name'], PluginControledepartPassage::class, self::COMMENT, $def);
            $notifications_id = (int) (new Notification())->add([
                'name' => $def['name'], 'entities_id' => 0, 'is_recursive' => 1, 'itemtype' => PluginControledepartPassage::class, 'event' => $event,
                'comment' => self::COMMENT, 'is_active' => 1,
            ]);
            (new Notification_NotificationTemplate())->add([
                'notifications_id' => $notifications_id, 'mode' => Notification_NotificationTemplate::MODE_MAIL, 'notificationtemplates_id' => $templates_id,
            ]);
            (new NotificationTarget())->add([
                'notifications_id' => $notifications_id, 'type' => Notification::USER_TYPE, 'items_id' => $event === 'refus' ? self::TECHNICIEN : self::RESPONSABLES,
            ]);
        }
        PluginControledepartMailtemplate::upgrade($defs);
    }

    public static function uninstall(): void
    {
        global $DB;
        foreach ([Notification::class, NotificationTemplate::class] as $class) {
            foreach ($DB->request(['SELECT' => 'id', 'FROM' => $class::getTable(), 'WHERE' => ['itemtype' => PluginControledepartPassage::class]]) as $row) {
                (new $class())->delete(['id' => (int) $row['id']], true);
            }
        }
        $DB->delete('glpi_queuednotifications', ['itemtype' => PluginControledepartPassage::class, 'is_deleted' => 0, 'sent_time' => null]);
    }
}
