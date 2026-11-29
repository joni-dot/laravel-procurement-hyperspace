<?php

namespace App\Tables;

use App\Models\User;
use App\Models\UserTableSetting;

/**
 * The columns a person has hidden in the list tables, saved per account so they come back on every
 * device. A table is named by a key in the code, such as "srm.suppliers"; the page decides what the
 * column names mean, so a saved name the page no longer knows is simply ignored there.
 */
final class ColumnSettings
{
    /** A key: lowercase words joined by dots, such as "srm.suppliers" or "ppr.project_members". */
    public const string TABLE_KEY_PATTERN = '[a-z][a-z0-9_]*(\.[a-z][a-z0-9_]*){1,3}';

    public const int MAX_TABLE_KEY_LENGTH = 60;

    /** A column name as the page uses it. */
    public const string COLUMN_PATTERN = '/^[a-z][a-z0-9_]{0,39}$/';

    public const int MAX_HIDDEN_COLUMNS = 40;

    /** More tables than any person could ever use, so the address can't be used to fill the database. */
    public const int MAX_TABLES_PER_USER = 50;

    /**
     * @return list<string>
     */
    public function hiddenColumns(User $user, string $tableKey): array
    {
        return $this->hiddenColumnsFor($user, [$tableKey])[$tableKey];
    }

    /**
     * The hidden columns of several tables on one page, in one query.
     *
     * @param  list<string>  $tableKeys
     * @return array<string, list<string>>
     */
    public function hiddenColumnsFor(User $user, array $tableKeys): array
    {
        $saved = UserTableSetting::query()
            ->where('user_id', $user->id)
            ->whereIn('table_key', $tableKeys)
            ->pluck('hidden_columns', 'table_key');

        $hidden = [];

        foreach ($tableKeys as $tableKey) {
            $hidden[$tableKey] = array_values($saved[$tableKey] ?? []);
        }

        return $hidden;
    }

    /**
     * @param  list<string>  $hiddenColumns
     */
    public function save(User $user, string $tableKey, array $hiddenColumns): void
    {
        $now = now();

        // One statement (INSERT ... ON CONFLICT), so two quick ticks saving at the same moment can't
        // collide on the unique (user, table) index.
        UserTableSetting::query()->upsert(
            [[
                'user_id' => $user->id,
                'table_key' => $tableKey,
                'hidden_columns' => json_encode(array_values(array_unique($hiddenColumns)), JSON_THROW_ON_ERROR),
                'created_at' => $now,
                'updated_at' => $now,
            ]],
            ['user_id', 'table_key'],
            ['hidden_columns', 'updated_at'],
        );
    }

    public function hasRoomForAnotherTable(User $user, string $tableKey): bool
    {
        return $user->tableSettings()->where('table_key', $tableKey)->exists()
            || $user->tableSettings()->count() < self::MAX_TABLES_PER_USER;
    }
}
