<?php

if (!defined('GLPI_ROOT')) {
    die("Sorry. You can't access this file directly");
}

/**
 * Techniciens de Socle et utilisateurs de GLPI. Un identifiant identique est proposé ; seul un administrateur confirme.
 * Sans confirmation, un technicien de Socle n'est qu'un nom : il ne peut rien valider.
 */
class PluginControledepartCorrespondance
{
    private static function table(): string
    {
        return PluginControledepartSchema::PREFIX . 'correspondances';
    }

    /** @return array<int,array<string,mixed>> */
    public static function liste(): array
    {
        global $DB;
        return iterator_to_array($DB->request(['FROM' => self::table(), 'ORDER' => ['confirme', 'identifiant']]), false);
    }

    /** Utilisateur confirmé pour cet identifiant, 0 sinon. Un identifiant encore jamais vu est ajouté à la table. */
    public static function utilisateur(?string $identifiant, string $nom): int
    {
        global $DB;

        // Comparé sans les majuscules, mais avec les accents : « rene » et « René » sont deux personnes.
        $identifiant = mb_strtolower(PluginControledepartCode::texte($identifiant), 'UTF-8');
        if ($identifiant === '') {
            return 0;
        }
        $row = $DB->request(['FROM' => self::table(), 'WHERE' => ['identifiant' => $identifiant]])->current();
        if ($row === null) {
            $users_id = 0;
            foreach ($DB->request(['SELECT' => ['id', 'name'], 'FROM' => 'glpi_users', 'WHERE' => ['name' => $identifiant, 'is_active' => 1, 'is_deleted' => 0]]) as $user) {
                if (mb_strtolower($user['name'], 'UTF-8') === $identifiant) {
                    $users_id = (int) $user['id'];
                }
            }
            $DB->insert(self::table(), ['identifiant' => $identifiant, 'nom' => $nom, 'users_id' => $users_id, 'date_creation' => date('Y-m-d H:i:s')]);
            return 0;
        }
        if ($nom !== '' && $row['nom'] !== $nom) {
            $DB->update(self::table(), ['nom' => $nom], ['id' => $row['id']]);
        }
        return $row['confirme'] ? (int) $row['users_id'] : 0;
    }

    /** @return string[] erreurs */
    public static function enregistrer(array $post): array
    {
        global $DB;

        $known = array_column(self::liste(), null, 'id');
        $DB->beginTransaction();
        foreach (is_array($post['correspondances'] ?? null) ? $post['correspondances'] : [] as $id => $line) {
            if (!isset($known[(int) $id])) {
                continue;
            }
            if (!empty($line['retirer'])) {
                $DB->delete(self::table(), ['id' => (int) $id]);
                continue;
            }
            $users_id = (int) ($line['users_id'] ?? 0);
            $DB->update(self::table(), ['users_id' => $users_id, 'confirme' => (int) ($users_id > 0 && !empty($line['confirme']))], ['id' => (int) $id]);
        }
        $DB->commit();
        return [];
    }
}
