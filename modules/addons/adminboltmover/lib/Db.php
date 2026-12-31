<?php

namespace AdminBolt\ServiceMover;

use WHMCS\Database\Capsule;

/** The few database helpers the mover needs on top of the WHMCS query builder. */
class Db
{
    /** The rows of a query as arrays. */
    public static function rows(object $query): array
    {
        $rows = [];

        foreach($query->get() as $row)
        {
            $rows[] = (array) $row;
        }

        return $rows;
    }

    /** The rows of a query as arrays, by their ID. */
    public static function rowsById(object $query): array
    {
        return array_column(self::rows($query), null, 'id');
    }

    public static function row(string $table, int $id): ?array
    {
        $row = Capsule::table($table)->where('id', $id)->first();

        return $row ? (array) $row : null;
    }

    /** The IDs of a comma-separated WHMCS list (tbladdons.packages, tblpromotions.appliesto). */
    public static function ids(mixed $list): array
    {
        return array_values(array_filter(array_map('trim', explode(',', (string) $list)), fn(string $id) => $id !== ''));
    }

    /** WHMCS stores names HTML-encoded; this is the plain text. */
    public static function plain(mixed $value): string
    {
        return trim(html_entity_decode((string) $value, ENT_QUOTES, 'UTF-8'));
    }

    public static function hasTable(string $table): bool
    {
        return Capsule::schema()->hasTable($table);
    }

    /**
     * Which of the tables cannot take part in a transaction. A write to such
     * a table (MyISAM in an old installation) would stay after a rollback.
     */
    public static function nonTransactional(array $tables): array
    {
        $connection = Capsule::connection();

        if(!in_array($connection->getDriverName(), ['mysql', 'mariadb'], true))
        {
            return [];
        }

        $rows = $connection->select(
            'SELECT TABLE_NAME AS table_label, ENGINE AS engine_label FROM information_schema.TABLES'
            . ' WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME IN (' . implode(', ', array_fill(0, count($tables), '?')) . ')',
            array_values($tables)
        );

        $found = [];

        foreach($rows as $row)
        {
            $row = (array) $row;

            if(strcasecmp((string) $row['engine_label'], 'InnoDB') !== 0)
            {
                $found[] = $row['table_label'];
            }
        }

        return $found;
    }
}
