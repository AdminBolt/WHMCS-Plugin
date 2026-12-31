<?php

namespace AdminBolt\ServiceMover;

use WHMCS\Database\Capsule;

/**
 * Copies a WHMCS product with everything that hangs on it, and removes such a
 * copy again. Runs inside the transaction of Mover.
 */
class ProductCopier
{
    /** Tables with one row per product and linked thing, and their product column. */
    private const LINKS = [
        'tblproductconfiglinks' => 'pid',
        'tblproduct_downloads' => 'product_id',
    ];

    /** Columns that hold a comma-separated list of product IDs. */
    public const LISTS = [
        'tbladdons' => ['packages'],
        'tblpromotions' => ['appliesto', 'requires'],
    ];

    /**
     * The copy has the original's name, because clients see it on invoices,
     * and is hidden, so the order form does not show the product twice.
     *
     * @param array<string, string> $settings configoption values of the AdminBolt module
     * @return array{id: int, fields: array<int, int>} the copy and its custom fields by the original's field ID
     */
    public static function copy(int $productId, array $settings, int $serverGroupId): array
    {
        $product = Db::row('tblproducts', $productId);
        $slug = self::freeSlug($productId, (int) $product['gid']);
        $changes = ['servertype' => 'AdminBolt', 'servergroup' => $serverGroupId, 'hidden' => 1];

        foreach(array_keys($product) as $column)
        {
            if(preg_match('/^configoption\d+$/', $column))
            {
                $changes[$column] = $settings[$column] ?? '';
            }
        }

        if(($product['slug'] ?? '') !== '' && $slug !== null)
        {
            $changes['slug'] = $slug;
        }

        $copyId = self::insertCopy('tblproducts', $product, $changes);

        foreach(Db::rows(Capsule::table('tblpricing')->where('type', 'product')->where('relid', $productId)) as $row)
        {
            self::insertCopy('tblpricing', $row, ['relid' => $copyId]);
        }

        foreach(self::LINKS as $table => $column)
        {
            if(Db::hasTable($table))
            {
                foreach(Db::rows(Capsule::table($table)->where($column, $productId)) as $row)
                {
                    self::insertCopy($table, $row, [$column => $copyId]);
                }
            }
        }

        $fields = [];

        foreach(Db::rows(Capsule::table('tblcustomfields')->where('type', 'product')->where('relid', $productId)->orderBy('id')) as $row)
        {
            $fields[(int) $row['id']] = self::insertCopy('tblcustomfields', $row, ['relid' => $copyId]);
            self::copyTranslations('custom_field', (int) $row['id'], $fields[(int) $row['id']]);
        }

        self::copyTranslations('product', $productId, $copyId);

        if($slug !== null)
        {
            $row = (array) Capsule::table('tblproducts_slugs')->where('product_id', $productId)->where('active', 1)->first();
            self::insertCopy('tblproducts_slugs', $row, ['product_id' => $copyId, 'slug' => $slug, 'clicks' => 0]);
        }

        return ['id' => $copyId, 'fields' => $fields];
    }

    /**
     * Upgrade paths of the copies. A path to a product that is moved too leads
     * to its AdminBolt product, so an upgrade cannot put a service back on the
     * cPanel module; a path to an AdminBolt product stays.
     *
     * @param array<int, int> $copies copy ID by original ID
     * @param array<int, int> $targets AdminBolt product by original ID, copies and existing products
     */
    public static function copyUpgradePaths(array $copies, array $targets): void
    {
        foreach($copies as $productId => $copyId)
        {
            $done = [];

            foreach(Db::rows(Capsule::table('tblproduct_upgrade_products')->where('product_id', $productId)->orderBy('id')) as $row)
            {
                $target = self::upgradeTarget((int) $row['upgrade_product_id'], $targets);

                if($target !== null && !isset($done[$target]))
                {
                    self::insertCopy('tblproduct_upgrade_products', $row, ['product_id' => $copyId, 'upgrade_product_id' => $target]);
                    $done[$target] = true;
                }
            }
        }
    }

    /** Where an upgrade path of a copy leads, or null when its product stays on another module. */
    private static function upgradeTarget(int $productId, array $targets): ?int
    {
        if(isset($targets[$productId]))
        {
            return $targets[$productId];
        }

        $product = Db::row('tblproducts', $productId);

        return $product && $product['servertype'] !== 'cpanel' ? $productId : null;
    }

    /** Adds each copy wherever an addon or a promotion names its original. */
    public static function addToLists(array $copies): void
    {
        self::rewriteLists(function (array $ids) use ($copies): array {
            foreach($copies as $productId => $copyId)
            {
                if(in_array((string) $productId, $ids, true) && !in_array((string) $copyId, $ids, true))
                {
                    $ids[] = (string) $copyId;
                }
            }

            return $ids;
        });
    }

    /** Removes the copies with everything that belongs to them. */
    public static function remove(array $copyIds): void
    {
        if(!$copyIds)
        {
            return;
        }

        $remove = array_map('strval', $copyIds);
        self::rewriteLists(fn(array $ids) => array_values(array_diff($ids, $remove)));

        $fieldIds = array_column(Db::rows(Capsule::table('tblcustomfields')->where('type', 'product')->whereIn('relid', $copyIds)), 'id');

        Capsule::table('tblcustomfieldsvalues')->whereIn('fieldid', $fieldIds)->delete();
        self::deleteTranslations('custom_field', $fieldIds);
        self::deleteTranslations('product', $copyIds);
        Capsule::table('tblcustomfields')->whereIn('id', $fieldIds)->delete();
        Capsule::table('tblpricing')->where('type', 'product')->whereIn('relid', $copyIds)->delete();
        Capsule::table('tblproduct_upgrade_products')->whereIn('product_id', $copyIds)->delete();
        Capsule::table('tblproduct_upgrade_products')->whereIn('upgrade_product_id', $copyIds)->delete();

        foreach(self::LINKS + ['tblproducts_slugs' => 'product_id'] as $table => $column)
        {
            if(Db::hasTable($table))
            {
                Capsule::table($table)->whereIn($column, $copyIds)->delete();
            }
        }

        Capsule::table('tblproducts')->whereIn('id', $copyIds)->delete();
    }

    private static function rewriteLists(callable $change): void
    {
        foreach(self::LISTS as $table => $columns)
        {
            foreach(Db::rows(Capsule::table($table)->orderBy('id')) as $row)
            {
                foreach($columns as $column)
                {
                    $ids = Db::ids($row[$column]);
                    $changed = $change($ids);

                    if($changed === $ids)
                    {
                        continue;
                    }

                    $value = implode(',', $changed);
                    Capsule::table($table)->where('id', $row['id'])->update([$column => $value]);

                    // WHMCS runs MySQL without strict mode, which cuts a value that is too long.
                    if((string) Db::row($table, (int) $row['id'])[$column] !== $value)
                    {
                        throw new \RuntimeException("The product list of $table #{$row['id']} could not be saved in full.");
                    }
                }
            }
        }
    }

    private static function copyTranslations(string $type, int $fromId, int $toId): void
    {
        if(!Db::hasTable('tbldynamic_translations'))
        {
            return;
        }

        foreach(Db::rows(Capsule::table('tbldynamic_translations')->where('related_type', 'like', $type . '.{id}.%')->where('related_id', $fromId)) as $row)
        {
            self::insertCopy('tbldynamic_translations', $row, ['related_id' => $toId]);
        }
    }

    private static function deleteTranslations(string $type, array $ids): void
    {
        if(Db::hasTable('tbldynamic_translations'))
        {
            Capsule::table('tbldynamic_translations')->where('related_type', 'like', $type . '.{id}.%')->whereIn('related_id', $ids)->delete();
        }
    }

    /** A free store address for the copy, or null when the product has none. */
    private static function freeSlug(int $productId, int $groupId): ?string
    {
        $current = Db::hasTable('tblproducts_slugs')
            ? Capsule::table('tblproducts_slugs')->where('product_id', $productId)->where('active', 1)->first()
            : null;

        if(!$current)
        {
            return null;
        }

        $base = $slug = $current->slug . '-adminbolt';

        for($n = 2; Capsule::table('tblproducts_slugs')->where('group_id', $groupId)->where('slug', $slug)->first(); $n++)
        {
            $slug = $base . '-' . $n;
        }

        return $slug;
    }

    private static function insertCopy(string $table, array $row, array $changes): int
    {
        unset($row['id']);

        foreach(['created_at', 'updated_at'] as $column)
        {
            if(array_key_exists($column, $row))
            {
                $row[$column] = date('Y-m-d H:i:s');
            }
        }

        return (int) Capsule::table($table)->insertGetId(array_merge($row, $changes));
    }
}
