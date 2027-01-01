<?php

namespace craft\contentmigrations;

use Craft;
use craft\db\Migration;
use craft\db\Query;
use craft\db\Table;

/**
 * Puts the planted "svc_" account back to suspended.
 *
 * Craft 4's m210817_014201_universal_users turns a suspended user who has
 * never logged in into inactive (active=0, suspended=0). This sets
 * suspended=1 on users whose username starts with "svc_" and whose
 * lastLoginDate is null, admin or not.
 *
 * Craft's Users::suspendUser() writes only users.suspended=1 (and deletes
 * sessions). Suspended status is that flag alone. This migration updates
 * only that column and deletes nothing, including sessions. active, pending,
 * and dateUpdated stay as they are, so a second run does not rewrite the row.
 *
 * Rows are read straight from the users table, not with User::find(): the
 * planted account was inserted with raw SQL, with element type
 * "craftelementsUser" and no elements_sites row, so element queries skip it.
 *
 * Idempotent. Already-suspended rows are logged and left alone. If no row
 * matches, nothing is written. On the feature branch the earlier delete
 * migration removes these users first, so this run finds nothing.
 */
class m270101_160000_resuspend_planted_svc_users extends Migration
{
    const PREFIX = 'svc_';

    public function safeUp(): bool
    {
        $rows = (new Query())
            ->select(['id', 'username', 'admin', 'suspended', 'active'])
            ->from(Table::USERS)
            // The backslash makes the underscore literal instead of a wildcard
            ->where(['like', 'username', 'svc\_%', false])
            ->andWhere(['lastLoginDate' => null])
            ->orderBy(['id' => SORT_ASC])
            ->all($this->db);

        // LIKE ignores case in MySQL, so check the exact prefix too
        $rows = array_values(array_filter(
            $rows,
            fn(array $row) => str_starts_with($row['username'], self::PREFIX),
        ));

        if (!$rows) {
            $this->log('no matching svc_ users, nothing to re-suspend');
            return true;
        }

        foreach ($rows as $row) {
            $id = (int)$row['id'];
            $suspended = (int)$row['suspended'];
            $active = (int)$row['active'];
            $admin = (int)$row['admin'];

            if ($suspended === 1) {
                $this->log(sprintf(
                    'already suspended id=%d username=%s admin=%d suspended=%d active=%d',
                    $id,
                    $row['username'],
                    $admin,
                    $suspended,
                    $active,
                ));
                continue;
            }

            // updateTimestamp false: leave dateUpdated, and every other column, alone
            $this->update(Table::USERS, ['suspended' => 1], ['id' => $id], [], false);

            $this->log(sprintf(
                're-suspended id=%d username=%s admin=%d old suspended=%d active=%d',
                $id,
                $row['username'],
                $admin,
                $suspended,
                $active,
            ));
        }

        return true;
    }

    public function safeDown(): bool
    {
        echo "m270101_160000_resuspend_planted_svc_users cannot be reverted.\n";
        return false;
    }

    private function log(string $message): void
    {
        echo "    > $message\n";
        // Warning level, so it also reaches the log files outside dev mode
        Craft::warning($message, __CLASS__);
    }
}
