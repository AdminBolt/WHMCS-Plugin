<?php

namespace AdminBolt\ServiceMover;

use ModulesGarden\AdminBolt\Helpers\HostingPlanSetting;
use RuntimeException;
use WHMCS\Database\Capsule;

/**
 * Writes a move to the WHMCS database, and undoes the last one. Each is one
 * transaction: any error leaves the database as it was. Of a service only the
 * product and the custom field values change; amounts, dates and statuses are
 * never written.
 */
class Mover
{
    public const RUNS_TABLE = 'mod_adminboltmover_runs';

    /**
     * Carries out the plan with this fingerprint. When the WHMCS or the panel
     * changed since the preview, the plan comes out different and nothing is
     * written.
     *
     * @return array{run: int, services: int}
     */
    public static function run(int $serverId, array $input, array $panel, array $choices, string $fingerprint, int $adminId): array
    {
        return Capsule::connection()->transaction(function () use ($serverId, $input, $panel, $choices, $fingerprint, $adminId): array {
            // The first statement: a second run waits here, and then sees what the first one wrote.
            Capsule::table('tblservers')->where('id', $serverId)->lockForUpdate()->get();
            Capsule::table('tblhosting')->where('server', $serverId)->lockForUpdate()->get();

            $plan = (new Planner($serverId, $input, $panel))->plan($choices);

            if($plan['errors'] || !hash_equals(Planner::fingerprint($plan), $fingerprint))
            {
                throw new PlanChanged('Something changed since the preview. Nothing was written. Check the new preview and confirm again.');
            }

            $services = array_values(array_filter($plan['services'], fn(array $service) => $service['move']));

            if(!$services)
            {
                throw new RuntimeException('No service can be moved. Nothing was written.');
            }

            return self::write($plan, $services, $adminId);
        });
    }

    private static function write(array $plan, array $services, int $adminId): array
    {
        $serverId = $plan['server']['id'];
        $journal = [
            'server' => $plan['server']['before'],
            'group' => null,
            'copies' => [],
            'created_fields' => [],
            'removed_values' => [],
            'field_moves' => [],
            'services' => [],
            'adminbolt_accounts' => self::adminBoltAccounts($serverId),
            'last_service' => (int) Capsule::table('tblhosting')->max('id'),
        ];

        if($plan['server']['after'])
        {
            Capsule::table('tblservers')->where('id', $serverId)->update($plan['server']['after']);
        }

        $targets = [];
        $fields = [];

        foreach($plan['products'] as $productId => $product)
        {
            if($product['mode'] === 'copy')
            {
                [$groupId, $created] = self::adminBoltGroup($serverId, $plan['server']['name']);
                $journal['group'] ??= $created ? $groupId : null;

                $copy = ProductCopier::copy($productId, $product['kind'] === 'hosting' ? [
                    'configoption1' => HostingPlanSetting::forName($product['plan']),
                    'configoption2' => $product['ssh'] ? 'on' : '',
                ] : [], $groupId);

                $targets[$productId] = $journal['copies'][$productId] = $copy['id'];
                $fields[$productId] = $copy['fields'];
            }
            elseif($product['mode'] === 'existing')
            {
                $targets[$productId] = $product['target'];
                $targetFields = Planner::fieldsByName($product['target']);

                foreach(Planner::fieldsByName($productId) as $name => $fieldId)
                {
                    if(isset($targetFields[$name]))
                    {
                        $fields[$productId][$fieldId] = $targetFields[$name];
                    }
                }
            }
        }

        ProductCopier::copyUpgradePaths($journal['copies'], $targets);
        ProductCopier::addToLists($journal['copies']);

        foreach($targets as $productId => $targetId)
        {
            $moved = array_values(array_filter($services, fn(array $service) => $service['product'] === $productId));
            $idField = self::ensureIdField($targetId, $plan['products'][$productId]['kind'], $journal);

            // A value the old product had in its own ID field stays there: the run writes a new one.
            self::moveServices($serverId, $productId, $targetId, array_column($moved, 'id'), array_diff($fields[$productId] ?? [], [$idField]), $journal);

            foreach($moved as $service)
            {
                self::clearValues([$idField], [$service['id']], $journal);
                Capsule::table('tblcustomfieldsvalues')->insert(['fieldid' => $idField, 'relid' => $service['id'], 'value' => (string) $service['match']]);
                $journal['services'][$service['id']] = ['old' => $productId, 'new' => $targetId, 'field' => $idField, 'account' => $service['match']];
            }
        }

        // Only the last run can be undone, so the server passwords of older runs are not kept.
        Capsule::table(self::RUNS_TABLE)->where('journal', '<>', '')->update(['journal' => '']);

        $runId = (int) Capsule::table(self::RUNS_TABLE)->insertGetId([
            'server_id' => $serverId,
            'server_name' => $plan['server']['name'],
            'admin_id' => $adminId,
            'status' => 'done',
            'services' => count($services),
            'created_at' => date('Y-m-d H:i:s'),
            'journal' => json_encode($journal, JSON_THROW_ON_ERROR),
        ]);

        return ['run' => $runId, 'services' => count($services)];
    }

    /**
     * A server group with this server and AdminBolt servers only, so that an
     * order of a copy cannot be placed on a cPanel server.
     *
     * @return array{0: int, 1: bool} the group and whether it was created now
     */
    private static function adminBoltGroup(int $serverId, string $serverName): array
    {
        $types = array_column(Db::rows(Capsule::table('tblservers')), 'type', 'id');
        $members = [];

        foreach(Db::rows(Capsule::table('tblservergroupsrel')->orderBy('groupid')) as $row)
        {
            $members[(int) $row['groupid']][(int) $row['serverid']] = $types[(int) $row['serverid']] ?? '';
        }

        foreach($members as $groupId => $groupTypes)
        {
            if(isset($groupTypes[$serverId]) && array_unique(array_values($groupTypes)) === ['AdminBolt'] && Db::row('tblservergroups', $groupId))
            {
                return [$groupId, false];
            }
        }

        $groupId = (int) Capsule::table('tblservergroups')->insertGetId(['name' => 'AdminBolt: ' . $serverName, 'filltype' => 1]);
        Capsule::table('tblservergroupsrel')->insert(['groupid' => $groupId, 'serverid' => $serverId]);

        return [$groupId, true];
    }

    /** The product's Hosting Account ID or Reseller ID field, created when missing. */
    private static function ensureIdField(int $productId, string $kind, array &$journal): int
    {
        $field = Planner::ID_FIELDS[$kind];
        $existing = Capsule::table('tblcustomfields')
            ->where('type', 'product')
            ->where('relid', $productId)
            ->where('fieldname', 'like', $field['name'] . '|%')
            ->orderBy('id')
            ->first();

        if($existing)
        {
            return (int) $existing->id;
        }

        $fieldId = (int) Capsule::table('tblcustomfields')->insertGetId([
            'type' => 'product',
            'relid' => $productId,
            'fieldname' => $field['name'] . '|' . $field['label'],
            'fieldtype' => 'text',
            'description' => '',
            'fieldoptions' => '',
            'regexpr' => '',
            'adminonly' => 'on',
            'required' => '',
            'showorder' => '',
            'showinvoice' => '',
            'sortorder' => 0,
        ]);
        $journal['created_fields'][] = $fieldId;

        return $fieldId;
    }

    /** @param array<int, int> $fields new custom field by old one */
    private static function moveServices(int $serverId, int $productId, int $targetId, array $serviceIds, array $fields, array &$journal): void
    {
        foreach(array_chunk($serviceIds, 500) as $ids)
        {
            $changed = Capsule::table('tblhosting')
                ->whereIn('id', $ids)
                ->where('server', $serverId)
                ->where('packageid', $productId)
                ->update(['packageid' => $targetId]);

            if($changed !== count($ids))
            {
                throw new RuntimeException("Product #$productId: $changed of " . count($ids) . ' services were changed.');
            }

            self::clearValues(array_values($fields), $ids, $journal);

            foreach($fields as $oldField => $newField)
            {
                Capsule::table('tblcustomfieldsvalues')->where('fieldid', $oldField)->whereIn('relid', $ids)->update(['fieldid' => $newField]);
            }
        }

        foreach($serviceIds ? $fields : [] as $oldField => $newField)
        {
            $journal['field_moves'][] = ['from' => $oldField, 'to' => $newField, 'product' => $productId];
        }
    }

    /** Removes values left on the target's fields, and keeps them for the undo. */
    private static function clearValues(array $fieldIds, array $serviceIds, array &$journal): void
    {
        $query = fn() => Capsule::table('tblcustomfieldsvalues')->whereIn('fieldid', $fieldIds)->whereIn('relid', $serviceIds);

        foreach(Db::rows($query()) as $row)
        {
            $journal['removed_values'][] = $row;
        }

        $query()->delete();
    }

    /** The last run when it can be undone, else null. */
    public static function lastRun(): ?array
    {
        $run = Capsule::table(self::RUNS_TABLE)->orderBy('id', 'desc')->first();

        return $run && $run->status === 'done' ? (array) $run : null;
    }

    /** @return int the number of services put back */
    public static function undo(int $runId): int
    {
        return Capsule::connection()->transaction(function () use ($runId): int {
            Capsule::table(self::RUNS_TABLE)->where('id', $runId)->lockForUpdate()->get();
            $run = self::lastRun();

            if(!$run || (int) $run['id'] !== $runId)
            {
                throw new RuntimeException('Only the last run can be undone, and only once. Nothing was changed.');
            }

            $serverId = (int) $run['server_id'];
            Capsule::table('tblservers')->where('id', $serverId)->lockForUpdate()->get();
            Capsule::table('tblhosting')->where('server', $serverId)->lockForUpdate()->get();

            $journal = json_decode((string) $run['journal'], true, 512, JSON_THROW_ON_ERROR);
            $conflicts = self::undoConflicts($serverId, $journal);

            if($conflicts)
            {
                throw new RuntimeException('The run cannot be undone, because WHMCS changed since then. Nothing was changed. ' . implode(' ', $conflicts));
            }

            self::restore($serverId, $journal);

            Capsule::table(self::RUNS_TABLE)->where('id', $runId)->update([
                'status' => 'undone',
                'undone_at' => date('Y-m-d H:i:s'),
                'journal' => '',
            ]);

            return count($journal['services']);
        });
    }

    /**
     * @param array<int, array> $services the moved services of a journal
     * @return array<int, int> the ID each of them has now in the field the run wrote, by service ID
     */
    private static function storedAccountIds(array $services): array
    {
        $ids = [];
        $values = Capsule::table('tblcustomfieldsvalues')
            ->whereIn('fieldid', array_values(array_unique(array_column($services, 'field'))))
            ->whereIn('relid', array_keys($services));

        foreach(Db::rows($values) as $value)
        {
            if((int) $value['fieldid'] === $services[$value['relid']]['field'])
            {
                $ids[(int) $value['relid']] = (int) $value['value'];
            }
        }

        return $ids;
    }

    /** What happened after the run that an undo would break. */
    private static function undoConflicts(int $serverId, array $journal): array
    {
        $conflicts = [];
        $server = Db::row('tblservers', $serverId);

        if(!$server || $server['type'] !== 'AdminBolt')
        {
            $conflicts[] = 'The server was deleted or uses another module now.';
        }

        $products = array_column(Db::rows(Capsule::table('tblproducts')), 'servertype', 'id');
        $copies = array_values($journal['copies']);
        $accountIds = self::storedAccountIds($journal['services']);

        foreach(Db::rows(Capsule::table('tblhosting')->whereIn('id', array_keys($journal['services']))) as $service)
        {
            $moved = $journal['services'][$service['id']];
            $accountId = $accountIds[$service['id']] ?? 0;
            // A run made by an older version did not record the ID.
            $accountBefore = $moved['account'] ?? $accountId;

            if((int) $service['packageid'] !== $moved['new'] || (int) $service['server'] !== $serverId)
            {
                $conflicts[] = 'Service #' . $service['id'] . ' has another product or server now; put it back on product #' . $moved['new'] . ' first.';
            }
            elseif(!isset($products[$moved['old']]))
            {
                $conflicts[] = 'The old product #' . $moved['old'] . ' was deleted.';
            }
            // A terminated service has no account left, whatever ID is still stored.
            elseif($service['domainstatus'] !== 'Terminated' && $accountId && $accountId !== $accountBefore)
            {
                $conflicts[] = 'Service #' . $service['id'] . ' got another panel account or reseller after the run (ID ' . $accountId . ' instead of ' . $accountBefore . '); terminate it first, or correct the ID if it is wrong.';
            }
        }

        foreach(Db::rows(Capsule::table('tblhosting')->whereIn('packageid', $copies)) as $service)
        {
            if(!isset($journal['services'][$service['id']]))
            {
                $conflicts[] = 'Service #' . $service['id'] . ' uses the product #' . $service['packageid'] . ', which the run created.';
            }
        }

        if(isset($journal['server']['type']))
        {
            foreach(Db::rows(Capsule::table('tblhosting')->where('server', $serverId)->where('id', '>', $journal['last_service'])) as $service)
            {
                if(($products[$service['packageid']] ?? '') === 'AdminBolt' && !in_array((int) $service['packageid'], $copies, true))
                {
                    $conflicts[] = 'Service #' . $service['id'] . ' was created on the server with the AdminBolt module.';
                }
            }

            // A service that had the module before the run can get its account only after it.
            foreach(self::adminBoltAccounts($serverId) as $serviceId => $accountId)
            {
                if($accountId && $accountId !== ($journal['adminbolt_accounts'][$serviceId] ?? $accountId))
                {
                    $conflicts[] = 'Service #' . $serviceId . ' got its panel account after the run; give it another server or product first.';
                }
            }
        }

        foreach(Db::rows(Capsule::table('tblupgrades')->where('type', 'package')->where('status', 'Pending')) as $upgrade)
        {
            if(in_array((int) $upgrade['newvalue'], $copies, true))
            {
                $conflicts[] = 'A pending upgrade of service #' . $upgrade['relid'] . ' leads to product #' . (int) $upgrade['newvalue'] . ', which the run created.';
            }
            // Once the server is a cPanel server again, the upgrade would put the service on the wrong module.
            elseif(isset($journal['server']['type'], $journal['services'][$upgrade['relid']]) && ($products[(int) $upgrade['newvalue']] ?? '') === 'AdminBolt')
            {
                $conflicts[] = 'A pending upgrade of service #' . $upgrade['relid'] . ' leads to product #' . (int) $upgrade['newvalue'] . ', which uses the AdminBolt module; cancel it first.';
            }
        }

        return array_values(array_unique($conflicts));
    }

    /**
     * The services of the server whose product uses the AdminBolt module.
     *
     * @return array<int, int> the stored account or reseller ID by service ID; 0 without one or when terminated
     */
    private static function adminBoltAccounts(int $serverId): array
    {
        $products = Db::rowsById(Capsule::table('tblproducts')->where('servertype', 'AdminBolt'));
        $services = Db::rowsById(Capsule::table('tblhosting')->where('server', $serverId)->whereIn('packageid', array_keys($products)));
        $ids = Planner::storedIds($products, array_filter($services, fn(array $service) => $service['domainstatus'] !== 'Terminated'));

        return array_map(fn(array $service) => $ids[(int) $service['id']] ?? 0, $services);
    }

    private static function restore(int $serverId, array $journal): void
    {
        foreach($journal['services'] as $serviceId => $moved)
        {
            Capsule::table('tblhosting')->where('id', $serviceId)->update(['packageid' => $moved['old']]);
            Capsule::table('tblcustomfieldsvalues')->where('fieldid', $moved['field'])->where('relid', $serviceId)->delete();
        }

        // By field and not by row, so a value entered after the run goes back with the service too.
        foreach($journal['field_moves'] as $move)
        {
            $serviceIds = array_keys(array_filter($journal['services'], fn(array $moved) => $moved['old'] === $move['product']));

            foreach(array_chunk($serviceIds, 500) as $ids)
            {
                Capsule::table('tblcustomfieldsvalues')->where('fieldid', $move['to'])->whereIn('relid', $ids)->update(['fieldid' => $move['from']]);
            }
        }

        foreach($journal['removed_values'] as $row)
        {
            Capsule::table('tblcustomfieldsvalues')->insert($row);
        }

        // A service that was not in the run may have a value in the field by now.
        foreach($journal['created_fields'] as $fieldId)
        {
            if(!Capsule::table('tblcustomfieldsvalues')->where('fieldid', $fieldId)->first())
            {
                Capsule::table('tblcustomfields')->where('id', $fieldId)->delete();
            }
        }

        ProductCopier::remove(array_values($journal['copies']));

        if($journal['group'] !== null)
        {
            self::removeGroup($journal['group']);
        }

        if($journal['server'])
        {
            Capsule::table('tblservers')->where('id', $serverId)->update($journal['server']);
        }
    }

    /** Removes the server group the run created, unless another product uses it now. */
    private static function removeGroup(int $groupId): void
    {
        if(!Capsule::table('tblproducts')->where('servergroup', $groupId)->first())
        {
            Capsule::table('tblservergroupsrel')->where('groupid', $groupId)->delete();
            Capsule::table('tblservergroups')->where('id', $groupId)->delete();
        }
    }
}

/** The plan is not the one the administrator confirmed. */
class PlanChanged extends RuntimeException
{
}
