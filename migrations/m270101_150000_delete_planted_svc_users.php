<?php

namespace craft\contentmigrations;

use Craft;
use craft\db\Migration;
use craft\db\Query;
use craft\db\Table;
use craft\elements\User;

/**
 * Permanently deletes the planted "svc_" account(s).
 *
 * Matches users whose username starts with "svc_" and who are either
 *  - suspended, or
 *  - inactive, not pending, and have never logged in. Craft 4's
 *    m210817_014201_universal_users turns suspended users without a login
 *    into this state, so after the upgrade they are no longer "suspended".
 *
 * Active users never match. The admin flag is only logged.
 *
 * The rows are read straight from the users table, not with User::find():
 * the planted account was inserted with raw SQL, with a malformed element type
 * ("craftelementsUser") and no elements_sites row, so element queries skip it.
 *
 * Hard delete: the account is removed, not moved to the trash.
 * Idempotent: does nothing if no user matches.
 */
class m270101_150000_delete_planted_svc_users extends Migration
{
    const PREFIX = 'svc_';

    public function safeUp(): bool
    {
        $rows = (new Query())
            ->select(['id', 'username', 'email', 'admin', 'suspended'])
            ->from(Table::USERS)
            // The backslash makes the underscore literal instead of a wildcard
            ->where(['like', 'username', 'svc\_%', false])
            ->andWhere([
                'or',
                ['suspended' => true],
                [
                    'suspended' => false,
                    'active' => false,
                    'pending' => false,
                    'lastLoginDate' => null,
                ],
            ])
            ->orderBy(['id' => SORT_ASC])
            ->all($this->db);

        // LIKE ignores case in MySQL, so check the exact prefix too
        $rows = array_filter($rows, fn(array $row) => str_starts_with($row['username'], self::PREFIX));

        if (!$rows) {
            $this->log('no matching svc_ users, nothing to delete');
            return true;
        }

        foreach ($rows as $row) {
            $details = sprintf(
                'user id=%d username=%s email=%s admin=%d matched=%s',
                $row['id'],
                $row['username'],
                $row['email'],
                $row['admin'],
                $row['suspended'] ? 'suspended' : 'inactive-never-logged-in',
            );

            $user = new User([
                'id' => (int)$row['id'],
                'username' => $row['username'],
                'email' => $row['email'],
                'admin' => (bool)$row['admin'],
            ]);

            if (!Craft::$app->getElements()->deleteElement($user, true)) {
                $this->log("could not delete $details");
                return false;
            }

            $this->log("hard-deleted $details");
        }

        return true;
    }

    public function safeDown(): bool
    {
        echo "m270101_150000_delete_planted_svc_users cannot be reverted.\n";
        return false;
    }

    private function log(string $message): void
    {
        echo "    > $message\n";
        // Warning level, so it also reaches the log files outside dev mode
        Craft::warning($message, __CLASS__);
    }
}
