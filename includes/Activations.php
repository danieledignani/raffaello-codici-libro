<?php

namespace RaffaelloCodiciLibro;

if (!defined('ABSPATH')) {
    exit;
}

/**
 * Attivazioni: chi ha accesso a quale licenza. La colonna chiave (UNIQUE) le
 * rende atomiche senza transazioni né contatori:
 * - acq:<codice_id>           una sola per codice acquistato (monouso);
 * - st:<codice_id>:<user_id>  una per utente e codice stampato;
 * - man:<licenza_id>:<user_id> una per utente e licenza data dall'admin.
 *
 * Gli acquisti si attivano con il pulsante sul Bookshop, per il sub di Identity di
 * chi lo preme, e si agganciano all'utente WordPress quando ce n'è uno solo con
 * quel sub (subito o al login); oppure con il codice, come quelli stampati.
 */
class Activations
{
    const ATTIVA = 'attiva';
    const REVOCATA = 'revocata';

    const STAMPATO = 'stampato';
    const ACQUISTO = 'acquisto';
    const MANUALE = 'manuale';

    public function register(): void
    {
        add_action('ri_user_logged_in', [$this, 'on_login']);
    }

    /**
     * Login con Raffaello Identity: aggancia gli acquisti in attesa e riallinea
     * LearnDash. Un errore finisce nel log e non blocca l'accesso.
     */
    public function on_login($user): void
    {
        try {
            self::link_user((int) $user->ID);
            LearnDash::sync((int) $user->ID);
        } catch (\Throwable $e) {
            Log::error('Aggancio al login non riuscito (' . get_class($e) . ').', ['user_id' => (int) $user->ID]);
        }
    }

    /** sub di Identity dell'utente; null per gli account WordPress locali. */
    public static function sub_of(int $user_id): ?string
    {
        $sub = (string) get_user_meta($user_id, 'ri_oidc_sub', true);
        return $sub !== '' ? $sub : null;
    }

    /** Utenti WordPress con quel sub (ne legge al massimo due: basta per il conflitto). */
    public static function users_by_sub(string $sub): array
    {
        global $wpdb;
        return array_map('intval', Database::get_col($wpdb->prepare(
            "SELECT user_id FROM {$wpdb->usermeta} WHERE meta_key = 'ri_oidc_sub' AND meta_value = %s LIMIT 2",
            $sub
        )));
    }

    /**
     * Aggancia all'utente le attivazioni in attesa (user_id NULL) del suo sub.
     * Con più utenti sullo stesso sub non aggancia niente. Nessun trasferimento
     * fra utenti: le attivazioni già agganciate non si spostano.
     */
    public static function link_user(int $user_id): int
    {
        global $wpdb;
        $sub = self::sub_of($user_id);
        if ($sub === null) {
            return 0;
        }
        if (count(self::users_by_sub($sub)) > 1) {
            Log::warning('Più utenti WordPress con lo stesso sub: attivazioni in attesa non agganciate.', ['sub' => $sub, 'user_id' => $user_id]);
            return 0;
        }
        $n = Database::query($wpdb->prepare(
            'UPDATE ' . Database::table('attivazioni') . ' SET user_id = %d, data_modifica = %s WHERE user_id IS NULL AND sub = %s',
            $user_id,
            Database::now(),
            $sub
        ));
        if ($n) {
            Log::info('Attivazioni in attesa agganciate all\'utente.', ['user_id' => $user_id, 'sub' => $sub, 'attivazioni' => $n]);
        }
        return $n;
    }

    public static function get(int $id)
    {
        global $wpdb;
        return Database::get_row($wpdb->prepare('SELECT * FROM ' . Database::table('attivazioni') . ' WHERE id = %d', $id));
    }

    public static function by_key(string $chiave)
    {
        global $wpdb;
        return Database::get_row($wpdb->prepare('SELECT * FROM ' . Database::table('attivazioni') . ' WHERE chiave = %s', $chiave));
    }

    /**
     * INSERT IGNORE e lettura della riga con quella chiave. Restituisce
     * [riga, creata]: se l'indice ha rifiutato l'inserimento la riga è quella
     * che esisteva già, anche se l'ha appena scritta una richiesta concorrente.
     */
    public static function create(array $data): array
    {
        $now = Database::now();
        $created = Database::insert_ignore('attivazioni', $data + [
            'stato'          => self::ATTIVA,
            'data_creazione' => $now,
            'data_modifica'  => $now,
        ]) === 1;
        $row = self::by_key($data['chiave']);
        if (!$row) {
            throw new \RuntimeException('Attivazione eliminata nel frattempo');
        }
        return [$row, $created];
    }

    /**
     * Esito per il Bookshop di un codice venduto: quello della sua attivazione, se qualcuno l'ha già
     * usato, altrimenti il codice è libero. Con un'attivazione risincronizza i corsi: un reinvio rifà
     * una sincronizzazione fallita.
     */
    public static function purchase_outcome($code): string
    {
        $row = self::by_key('acq:' . $code->id);
        if (!$row) {
            return 'codice_libero';
        }
        if ($row->user_id !== null) {
            LearnDash::sync((int) $row->user_id);
        }
        return $row->stato === self::REVOCATA ? 'revocata' : 'attivata';
    }

    /**
     * Attiva un codice venduto per il sub di chi ha premuto il pulsante sul Bookshop. Ripetibile. Se
     * il sub non ha ancora un utente WordPress, l'attivazione si aggancia al suo primo accesso.
     */
    public static function activate_purchase($code, string $sub): string
    {
        if (Codes::blocked($code, Licenses::get((int) $code->licenza_id)) !== null) {
            return 'non_attiva';
        }
        if (!Licenses::posts((int) $code->licenza_id)) {
            return 'in_attesa_configurazione';
        }
        list($row) = self::create([
            'chiave'     => 'acq:' . $code->id,
            'licenza_id' => (int) $code->licenza_id,
            'sub'        => $sub,
            'codice_id'  => (int) $code->id,
            'origine'    => self::ACQUISTO,
            'ordine_id'  => (int) $code->ordine_id,
            'scade_il'   => $code->scade_il,
        ]);
        $users = self::users_by_sub($sub);
        // Se è già di un utente conta lui, non il sub: può averla riscattata prima di collegare Identity.
        if ($row->user_id !== null ? !in_array((int) $row->user_id, $users, true) : $row->sub !== $sub) {
            return 'gia_utilizzata';
        }
        if ($row->stato === self::REVOCATA) {
            return 'revocata';
        }
        if (count($users) === 1) {
            self::link_user($users[0]);
            LearnDash::sync($users[0]);
        }
        return 'attivata';
    }

    /**
     * Revoca le attivazioni di un codice (rimborso o annullamento sul Bookshop).
     * Sincronizza gli utenti di tutte le attivazioni del codice, anche di quelle
     * già revocate: un reinvio della revoca rifà una sincronizzazione fallita.
     */
    public static function revoke_code(int $codice_id): void
    {
        global $wpdb;
        $table = Database::table('attivazioni');
        Database::query($wpdb->prepare("UPDATE {$table} SET stato = %s, data_modifica = %s WHERE codice_id = %d AND stato = %s", self::REVOCATA, Database::now(), $codice_id, self::ATTIVA));
        LearnDash::sync_users(Database::get_col($wpdb->prepare("SELECT DISTINCT user_id FROM {$table} WHERE codice_id = %d AND user_id IS NOT NULL", $codice_id)));
    }

    /**
     * Revoca di una singola attivazione dall'admin. Vero se l'ha revocata ora. Sincronizza anche se
     * era già revocata: ripeterla rifà una sincronizzazione fallita.
     */
    public static function revoke(int $id): bool
    {
        $changed = Database::update('attivazioni', ['stato' => self::REVOCATA, 'data_modifica' => Database::now()], ['id' => $id, 'stato' => self::ATTIVA]) === 1;
        // Dopo la revoca: nel frattempo un primo accesso può averla agganciata all'utente e iscritto ai corsi.
        $row = self::get($id);
        if ($row && $row->user_id !== null) {
            LearnDash::sync((int) $row->user_id);
        }
        return $changed;
    }

    /**
     * Riattivazione esplicita dall'admin. Non vale per le attivazioni di un
     * codice revocato definitivamente. Vero se l'ha riattivata ora; sincronizza
     * anche se era già attiva: ripeterla rifà una sincronizzazione fallita.
     */
    public static function reactivate(int $id): bool
    {
        $row = self::get($id);
        if (!$row) {
            return false;
        }
        $code = $row->codice_id !== null ? Database::get_code((int) $row->codice_id) : null;
        if ($code && $code->revocato_il !== null) {
            return false;
        }
        $changed = Database::update('attivazioni', ['stato' => self::ATTIVA, 'data_modifica' => Database::now()], ['id' => $id, 'stato' => self::REVOCATA]) === 1;
        $row = self::get($id);
        if ($row && $row->user_id !== null) {
            LearnDash::sync((int) $row->user_id);
        }
        return $changed;
    }

    /**
     * Elimina un'attivazione dall'admin: l'utente può attivare di nuovo lo stesso codice da solo, a
     * differenza di una revoca. Prima la revoca, che toglie i corsi: se la sincronizzazione fallisce
     * la riga resta, revocata, e si ripete.
     */
    public static function delete(int $id): bool
    {
        global $wpdb;
        self::revoke($id);
        return Database::query($wpdb->prepare('DELETE FROM ' . Database::table('attivazioni') . ' WHERE id = %d AND stato = %s', $id, self::REVOCATA)) === 1;
    }

    /**
     * Attivazione manuale dall'admin, una per licenza e utente: ripetere il form
     * non la duplica e non riattiva una revocata. Esiti: creata, esistente, revocata.
     */
    public static function grant(int $licenza_id, int $user_id, ?string $scade_il): string
    {
        list($row, $created) = self::create([
            'chiave'     => 'man:' . $licenza_id . ':' . $user_id,
            'licenza_id' => $licenza_id,
            'user_id'    => $user_id,
            'sub'        => self::sub_of($user_id),
            'origine'    => self::MANUALE,
            'scade_il'   => $scade_il,
        ]);
        // Anche se c'era già: ripetere il form rifà una sincronizzazione fallita.
        LearnDash::sync($user_id);
        if ($created) {
            return 'creata';
        }
        return $row->stato === self::REVOCATA ? 'revocata' : 'esistente';
    }

    /** Attivazioni non revocate dell'utente (né lui né il codice), con nome e stato della licenza. */
    public static function of_user(int $user_id): array
    {
        global $wpdb;
        return Database::get_results($wpdb->prepare(
            'SELECT a.licenza_id, a.scade_il, l.nome, l.attiva
             FROM ' . Database::table('attivazioni') . ' a
             JOIN ' . Database::table('licenze') . ' l ON l.id = a.licenza_id
             LEFT JOIN ' . Database::table('codici') . ' c ON c.id = a.codice_id
             WHERE a.user_id = %d AND a.stato = %s AND (a.codice_id IS NULL OR c.revocato_il IS NULL)
             ORDER BY l.nome',
            $user_id,
            self::ATTIVA
        ));
    }
}
