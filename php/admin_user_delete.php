<?php
/**
 * Admin: delete a user from the user editor (3wid_user_edit.php). Admin only (user id 4).
 *
 * There is no self-delete flow for users. This follows the two existing deletion patterns:
 *   - Accounts: tools/cleanup_empty_accounts.php copies the account into google_users_deleted
 *     (same columns, login secrets blanked, plus deleted_at and delete_reason), then removes
 *     it from google_users.
 *   - 3WordIDs: db_3wordid_delete() copies each 3WordID into 3wordid_deleted (chat password
 *     cleared), then removes it from 3wordid, so the three words / plate can be used again.
 *
 * What happens to the deleted user's data:
 *   removed   google_users row (archived first), its 3WordIDs / plates (archived first),
 *             remember-me tokens (auth_remember_tokens), password reset tokens
 *             (password_reset_tokens)
 *   kept      chat messages (3wordid_messages, 3wordid_messages_deleted): deleting a message
 *             never removes it either, and the other person's chat still shows them as coming
 *             from a deleted 3WordID; pending messages; billing_trials (stops a second free
 *             month for the same plate or email); payments
 *
 * Everything runs in one transaction: if the archive copy fails, nothing is deleted.
 * No new SQL is needed (google_users_deleted exists since sql/2026-10-28_users_deleted.sql).
 */

if (!defined('ADMIN_USER_ID')) {
    define('ADMIN_USER_ID', 4);
}

/** Identifier quoting for table/column names read from the schema (never from input). */
function admin_user_delete_q(string $name): string
{
    return '`' . str_replace('`', '', $name) . '`';
}

/** Column names of a table, [] when the table does not exist. Works on MySQL and the SQLite test shim. */
function admin_user_delete_columns($conn, string $table): array
{
    try {
        $res = $conn->query('SHOW COLUMNS FROM ' . admin_user_delete_q($table));
    } catch (Throwable $e) {
        return [];
    }
    if (!$res) {
        return [];
    }
    $cols = [];
    while ($row = $res->fetch_assoc()) {
        $cols[] = (string) ($row['Field'] ?? $row['name'] ?? '');
    }
    return $cols;
}

/**
 * Deletes user $id as described above.
 * Returns ['ok' => bool, 'error' => '' | 'self' | 'not_found' | 'admin' | 'archive' | 'failed',
 *          'wids' => number of 3WordIDs moved to 3wordid_deleted].
 */
function admin_delete_user($conn, int $id): array
{
    $out = ['ok' => false, 'error' => 'failed', 'wids' => 0];
    if ($id < 1) {
        $out['error'] = 'not_found';
        return $out;
    }
    if ($id === ADMIN_USER_ID) {
        $out['error'] = 'self';
        return $out;
    }

    $stmt = $conn->prepare('SELECT * FROM google_users WHERE id = ? LIMIT 1');
    if (!$stmt) {
        return $out;
    }
    $stmt->bind_param('i', $id);
    $stmt->execute();
    $user = $stmt->get_result()->fetch_assoc();
    $stmt->close();
    if (!$user) {
        $out['error'] = 'not_found';
        return $out;
    }
    if ((int) ($user['is_admin'] ?? 0) === 1) {
        $out['error'] = 'admin';
        return $out;
    }

    // The account archive must exist before anything is removed.
    $backup_cols = admin_user_delete_columns($conn, 'google_users_deleted');
    if (!$backup_cols || !in_array('deleted_at', $backup_cols, true)) {
        $out['error'] = 'archive';
        return $out;
    }

    $secret_cols = ['token', 'session_id', 'csrf_token', 'password_hash'];
    $into = [];
    $select = [];
    foreach (admin_user_delete_columns($conn, 'google_users') as $c) {
        if (!in_array($c, $backup_cols, true) || $c === 'deleted_at' || $c === 'delete_reason') {
            continue;
        }
        $into[] = admin_user_delete_q($c);
        $select[] = in_array($c, $secret_cols, true) ? "''" : admin_user_delete_q($c);
    }
    $into[] = '`deleted_at`';
    $select[] = 'NOW()';
    if (in_array('delete_reason', $backup_cols, true)) {
        $into[] = '`delete_reason`';
        $select[] = "'admin delete'";
    }
    $archive_sql = 'INSERT INTO google_users_deleted (' . implode(', ', $into) . ') SELECT '
        . implode(', ', $select) . ' FROM google_users WHERE id = ?';

    $in_tx = false;
    try {
        $conn->begin_transaction();
        $in_tx = true;

        $st = $conn->prepare($archive_sql);
        $st->bind_param('i', $id);
        $st->execute();
        $copied = $st->affected_rows;
        $st->close();
        if ($copied !== 1) {
            throw new RuntimeException('archive copy failed');
        }

        // 3WordIDs / plates: same as deleting one 3WordID (copy to 3wordid_deleted, then remove).
        $wid_ids = [];
        $st = $conn->prepare('SELECT id FROM 3wordid WHERE user_id = ?');
        $st->bind_param('i', $id);
        $st->execute();
        $res = $st->get_result();
        while ($row = $res->fetch_assoc()) {
            $wid_ids[] = (int) $row['id'];
        }
        $st->close();

        if ($wid_ids) {
            $wcols = db_backup_common_columns($conn, '3wordid', '3wordid_deleted');
            $wbackup = $wcols
                ? 'INSERT INTO 3wordid_deleted (' . $wcols . ') SELECT ' . $wcols . ' FROM 3wordid WHERE id = ?'
                : 'INSERT INTO 3wordid_deleted (SELECT * FROM 3wordid WHERE id = ?)';
            $has_chat_pw = in_array('chat_pw_hash', admin_user_delete_columns($conn, '3wordid_deleted'), true)
                && in_array('chat_login', admin_user_delete_columns($conn, '3wordid_deleted'), true);
            foreach ($wid_ids as $wid) {
                $st = $conn->prepare($wbackup);
                $st->bind_param('i', $wid);
                $st->execute();
                $n = $st->affected_rows;
                $st->close();
                if ($n !== 1) {
                    throw new RuntimeException('3WordID archive copy failed for ' . $wid);
                }
                if ($has_chat_pw) {
                    // Login secrets are not kept in the backup (same as db_3wordid_backup()).
                    $st = $conn->prepare('UPDATE 3wordid_deleted SET chat_pw_hash = NULL, chat_login = 0 WHERE id = ?');
                    $st->bind_param('i', $wid);
                    $st->execute();
                    $st->close();
                }
            }
            $st = $conn->prepare('DELETE FROM 3wordid WHERE user_id = ?');
            $st->bind_param('i', $id);
            $st->execute();
            $st->close();
        }

        // Login tokens: remember-me and password reset.
        foreach (['auth_remember_tokens', 'password_reset_tokens'] as $t) {
            if (!in_array('user_id', admin_user_delete_columns($conn, $t), true)) {
                continue;
            }
            $st = $conn->prepare('DELETE FROM ' . admin_user_delete_q($t) . ' WHERE user_id = ?');
            $st->bind_param('i', $id);
            $st->execute();
            $st->close();
        }

        $admin = ADMIN_USER_ID;
        $st = $conn->prepare('DELETE FROM google_users WHERE id = ? AND id <> ?');
        $st->bind_param('ii', $id, $admin);
        $st->execute();
        $deleted = $st->affected_rows;
        $st->close();
        if ($deleted !== 1) {
            throw new RuntimeException('user delete failed');
        }

        $conn->commit();
        $in_tx = false;
    } catch (Throwable $e) {
        if ($in_tx) {
            try { $conn->rollback(); } catch (Throwable $ignored) {}
        }
        error_log('admin_delete_user: user ' . $id . ' not deleted: ' . $e->getMessage());
        return $out;
    }

    error_log('admin deleted user ' . $id . ' (3WordIDs moved to 3wordid_deleted: ' . count($wid_ids) . ')');
    $out['ok'] = true;
    $out['error'] = '';
    $out['wids'] = count($wid_ids);
    return $out;
}
