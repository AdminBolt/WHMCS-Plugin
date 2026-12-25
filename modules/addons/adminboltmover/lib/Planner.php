<?php

namespace AdminBolt\ServiceMover;

use ModulesGarden\AdminBolt\Helpers\HostingPlanSetting;
use WHMCS\Database\Capsule;

/**
 * Works out what a move would do, without writing anything. The preview shows
 * this plan, and Mover carries it out only when it comes out the same again
 * inside the transaction.
 */
class Planner
{
    /** The module's custom field that ties a service to the panel, by kind of product. */
    public const ID_FIELDS = [
        'hosting' => ['name' => 'hostingAccountId', 'label' => 'Hosting Account ID'],
        'reseller' => ['name' => 'resellerId', 'label' => 'Reseller ID'],
    ];

    private array $server;
    private array $services;

    /** @var array<int, array> every product of the WHMCS, by ID */
    private array $products;

    /**
     * @param array $input hostname, port, username and encrypted password for the server; empty to keep what WHMCS has
     * @param array $panel what Panel::read() returned
     */
    public function __construct(int $serverId, private array $input, private array $panel)
    {
        $server = Db::row('tblservers', $serverId);

        if(!$server || !in_array($server['type'], ['cpanel', 'AdminBolt'], true))
        {
            throw new \RuntimeException('Choose a server that uses the cPanel or the AdminBolt module.');
        }

        $this->server = $server;
        $this->services = Db::rowsById(Capsule::table('tblhosting')->where('server', $serverId)->orderBy('id'));
        $this->products = Db::rowsById(Capsule::table('tblproducts')->orderBy('id'));
    }

    public static function kind(array $product): string
    {
        return $product['type'] === 'reselleraccount' ? 'reseller' : 'hosting';
    }

    /**
     * The products the administrator decides about: the cPanel products of
     * services on this server, and the cPanel products their upgrade paths
     * lead to. "required" are those with a service that can be moved.
     *
     * @return array<int, array{id: int, name: string, kind: string, required: bool, services: int, proposed_plan: ?string, wanted_plan: string, ssh: bool, existing: array<int, string>}>
     */
    public function products(): array
    {
        $matches = $this->matches();
        $counts = [];

        foreach($this->services as $service)
        {
            $product = $this->products[(int) $service['packageid']] ?? null;

            if($product && $product['servertype'] === 'cpanel' && $service['domainstatus'] !== 'Terminated')
            {
                $counts[(int) $product['id']] ??= 0;
                $counts[(int) $product['id']] += isset($matches[(int) $service['id']]['id']) ? 1 : 0;
            }
        }

        $paths = [];

        foreach(Db::rows(Capsule::table('tblproduct_upgrade_products')->orderBy('id')) as $row)
        {
            $paths[(int) $row['product_id']][] = (int) $row['upgrade_product_id'];
        }

        for($queue = array_keys($counts); $queue; )
        {
            foreach($paths[array_shift($queue)] ?? [] as $targetId)
            {
                if(!isset($counts[$targetId]) && ($this->products[$targetId]['servertype'] ?? '') === 'cpanel')
                {
                    $counts[$targetId] = 0;
                    $queue[] = $targetId;
                }
            }
        }

        $result = [];

        foreach($counts as $productId => $count)
        {
            $product = $this->products[$productId];
            $kind = self::kind($product);
            // "WHM Package Name" of the cPanel module.
            $wanted = Db::plain($product['configoption1']) ?: Db::plain($product['name']);

            $result[$productId] = [
                'id' => $productId,
                'name' => Db::plain($product['name']),
                'kind' => $kind,
                'required' => $count > 0,
                'services' => $count,
                'wanted_plan' => $wanted,
                'proposed_plan' => $kind === 'hosting' ? $this->proposePlan($wanted) : null,
                // "Shell Access" of the cPanel module.
                'ssh' => ($product['configoption7'] ?? '') === 'on',
                'existing' => $this->existingProducts($kind),
            ];
        }

        return $result;
    }

    /** The server's plan with this name, ignoring case; null when it has none or more than one. */
    private function proposePlan(string $name): ?string
    {
        foreach($this->panel['plans'] as $plan => $count)
        {
            if($count === 1 && mb_strtolower((string) $plan) === mb_strtolower($name))
            {
                return (string) $plan;
            }
        }

        return null;
    }

    /** @return array<int, string> the AdminBolt products of the kind whose plan this server has */
    private function existingProducts(string $kind): array
    {
        $names = [];

        foreach($this->products as $id => $product)
        {
            if($product['servertype'] === 'AdminBolt' && self::kind($product) === $kind
                && ($kind === 'reseller' || $this->hasPlan(HostingPlanSetting::storedName($product['configoption1']))))
            {
                $names[$id] = Db::plain($product['name']);
            }
        }

        return $names;
    }

    private function hasPlan(?string $name): bool
    {
        return $name !== null && ($this->panel['plans'][$name] ?? 0) === 1;
    }

    /**
     * The whole plan of a move.
     *
     * @param array<int, array{mode: string, plan?: string, ssh?: bool, product?: int}> $choices by cPanel product ID; mode is copy, existing or skip
     */
    public function plan(array $choices): array
    {
        $errors = $this->storageErrors();
        $products = [];

        foreach($this->products() as $productId => $product)
        {
            $choice = $choices[$productId] ?? ['mode' => 'skip'];
            $error = $this->choiceError($product, $choice);

            if($error !== null)
            {
                $errors[] = 'Product "' . $product['name'] . '" (#' . $productId . '): ' . $error;
                $choice = ['mode' => 'skip'];
            }

            $products[$productId] = [
                'id' => $productId,
                'name' => $product['name'],
                'kind' => $product['kind'],
                'mode' => $choice['mode'],
                'plan' => $choice['mode'] === 'copy' && $product['kind'] === 'hosting' ? (string) $choice['plan'] : null,
                'ssh' => $choice['mode'] === 'copy' && $product['kind'] === 'hosting' && !empty($choice['ssh']),
                'target' => $choice['mode'] === 'existing' ? (int) $choice['product'] : null,
            ];
        }

        foreach($products as $productId => $product)
        {
            $products[$productId]['notes'] = $this->productNotes($product, $products);
        }

        $after = $this->serverAfter();

        return [
            'server' => [
                'id' => (int) $this->server['id'],
                'name' => Db::plain($this->server['name']),
                'before' => array_intersect_key($this->server, $after),
                'after' => $after,
            ],
            'products' => $products,
            'services' => $this->servicePlans($products),
            'warnings' => $this->warnings($products),
            'errors' => $errors,
        ];
    }

    /** Identifies a plan, so that only the plan the administrator saw is carried out. */
    public static function fingerprint(array $plan): string
    {
        return hash('sha256', json_encode($plan, JSON_THROW_ON_ERROR | JSON_INVALID_UTF8_SUBSTITUTE));
    }

    private function choiceError(array $product, array $choice): ?string
    {
        switch($choice['mode'])
        {
            case 'copy':
                $plan = (string) ($choice['plan'] ?? '');

                return match(true) {
                    $product['kind'] === 'reseller' || $this->hasPlan($plan) => null,
                    $plan === '' => 'choose the AdminBolt plan of the copy.',
                    ($this->panel['plans'][$plan] ?? 0) > 1 => 'more than one plan on the server has the name "' . $plan . '". Rename one in the panel, or choose another plan.',
                    default => 'the server has no plan "' . $plan . '". Create it in the panel, or choose another plan.',
                };

            case 'existing':
                return isset($product['existing'][(int) ($choice['product'] ?? 0)])
                    ? null
                    : 'choose an AdminBolt product of the same type whose plan exists on the server.';

            default:
                return $product['required'] ? 'choose a copy or an existing AdminBolt product; it has services to move.' : null;
        }
    }

    /** The tables a move writes to must support transactions, or an error could leave half of it behind. */
    private function storageErrors(): array
    {
        $tables = Db::nonTransactional([
            'tblservers', 'tblservergroups', 'tblservergroupsrel', 'tblproducts', 'tblpricing', 'tblproductconfiglinks',
            'tblproduct_downloads', 'tblproduct_upgrade_products', 'tblproducts_slugs', 'tblcustomfields',
            'tblcustomfieldsvalues', 'tbldynamic_translations', 'tbladdons', 'tblpromotions', 'tblhosting', Mover::RUNS_TABLE,
        ]);

        return $tables
            ? ['These database tables do not support transactions, so a move could not be taken back after an error: ' . implode(', ', $tables) . '. Convert them to InnoDB first.']
            : [];
    }

    /** The columns of the server entry that change, with their new values. */
    private function serverAfter(): array
    {
        $after = [];

        if($this->input)
        {
            $after = [
                'hostname' => $this->input['hostname'],
                'port' => (int) $this->input['port'],
                'username' => $this->input['username'],
                'password' => $this->input['password'],
                'secure' => 'on',
            ];
        }

        if($this->server['type'] !== 'AdminBolt')
        {
            $after += ['type' => 'AdminBolt', 'accesshash' => ''];

            // "active" marks the default server of a module, and a module has one.
            if($this->server['active'] && Capsule::table('tblservers')->where('type', 'AdminBolt')->where('active', 1)->first())
            {
                $after['active'] = 0;
            }
        }

        return $after;
    }

    /**
     * The panel account or reseller of each cPanel service that is not
     * terminated, or the reason why there is none. An account that several
     * services use goes to the only active or suspended one of them; when
     * that one is already on another module, no service gets it. Otherwise
     * Terminate on an old service would delete the account of a live one.
     *
     * @return array<int, array{id?: int, reason?: string, email?: string}>
     */
    private function matches(): array
    {
        $services = $this->services + $this->servicesOfSamePanel();
        $storedIds = self::storedIds($this->products, $services);
        $matches = [];
        $claims = [];

        foreach($services as $serviceId => $service)
        {
            if($service['domainstatus'] === 'Terminated')
            {
                continue;
            }

            $product = $this->products[(int) $service['packageid']] ?? null;
            $kind = $product ? self::kind($product) : 'hosting';
            $match = $this->match($kind, trim((string) $service['username']), trim((string) $service['domain']));

            foreach(array_unique(array_filter([$match['id'] ?? 0, $storedIds[$serviceId] ?? 0])) as $accountId)
            {
                $claims[$kind . $accountId][] = $serviceId;
            }

            if($product && $product['servertype'] === 'cpanel' && isset($this->services[$serviceId]))
            {
                $matches[$serviceId] = $match;
            }
        }

        foreach(array_filter($claims, fn(array $ids) => count($ids) > 1) as $serviceIds)
        {
            sort($serviceIds);
            $live = array_filter($serviceIds, fn(int $id) => in_array($services[$id]['domainstatus'], ['Active', 'Suspended'], true));

            foreach($serviceIds as $serviceId)
            {
                if(isset($matches[$serviceId]) && (count($live) !== 1 || !in_array($serviceId, $live, true)))
                {
                    $matches[$serviceId] = ['reason' => 'Services #' . implode(', #', $serviceIds) . ' match the same account'];
                }
            }
        }

        return $matches;
    }

    /** The services of other server entries with the same hostname: they are never moved, but use accounts of the same panel. */
    private function servicesOfSamePanel(): array
    {
        $hostname = trim((string) ($this->input['hostname'] ?? $this->server['hostname']));
        $serverIds = [];

        foreach(Db::rows(Capsule::table('tblservers')) as $server)
        {
            if($server['id'] != $this->server['id'] && strcasecmp(trim((string) $server['hostname']), $hostname) === 0)
            {
                $serverIds[] = $server['id'];
            }
        }

        return Db::rowsById(Capsule::table('tblhosting')->whereIn('server', $serverIds)->orderBy('id'));
    }

    /** @return array<int, int> the account or reseller ID stored on services that use the AdminBolt module, by service ID */
    public static function storedIds(array $products, array $services): array
    {
        $fields = [];

        foreach(Db::rows(Capsule::table('tblcustomfields')->where('type', 'product')->orderBy('id')) as $field)
        {
            $product = $products[(int) $field['relid']] ?? null;

            if($product && $product['servertype'] === 'AdminBolt' && trim(explode('|', (string) $field['fieldname'])[0]) === self::ID_FIELDS[self::kind($product)]['name'])
            {
                $fields[(int) $field['id']] = (int) $product['id'];
            }
        }

        $ids = [];

        foreach(Db::rows(Capsule::table('tblcustomfieldsvalues')->whereIn('fieldid', array_keys($fields))) as $value)
        {
            $service = $services[(int) $value['relid']] ?? null;

            if($service && (int) $service['packageid'] === $fields[(int) $value['fieldid']])
            {
                $ids[(int) $value['relid']] = (int) $value['value'];
            }
        }

        return $ids;
    }

    /** The rule of the module itself: domain and user name for an account, user name for a reseller, and exactly one match. */
    private function match(string $kind, string $username, string $domain): array
    {
        if($username === '' || ($kind === 'hosting' && $domain === ''))
        {
            return ['reason' => $kind === 'hosting' ? 'The service has no domain or no user name' : 'The service has no user name'];
        }

        $found = array_values(array_filter(
            $this->panel[$kind === 'hosting' ? 'accounts' : 'resellers'],
            fn(array $row) => strcasecmp($row['username'], $username) === 0
                && ($kind === 'reseller' || strcasecmp($row['domain'], $domain) === 0)
        ));

        if(count($found) !== 1)
        {
            return ['reason' => ($found ? 'More than one' : 'No') . ($kind === 'hosting' ? ' hosting account with this domain and user name' : ' reseller with this user name') . ' on the server'];
        }

        return ['id' => (int) $found[0]['id'], 'email' => $found[0]['email'] ?? ''];
    }

    /** @return list<array> every service of the server: what happens to it, or why nothing does */
    private function servicePlans(array $products): array
    {
        $matches = $this->matches();
        $clients = Db::rowsById(Capsule::table('tblclients')->whereIn('id', array_values(array_unique(array_column($this->services, 'userid')))));
        $serviceNotes = $this->serviceNotes();
        $plans = [];

        foreach($this->services as $serviceId => $service)
        {
            $productId = (int) $service['packageid'];
            $product = $this->products[$productId] ?? null;
            $match = $matches[$serviceId] ?? [];
            $client = $clients[(int) $service['userid']] ?? [];
            $target = $products[$productId] ?? null;
            $move = isset($match['id']) && $target && $target['mode'] !== 'skip';

            $reason = match(true) {
                $move => '',
                !$product => 'Its product does not exist',
                $product['servertype'] === 'AdminBolt' => 'Already uses the AdminBolt module',
                $product['servertype'] !== 'cpanel' => 'Its product uses the module "' . $product['servertype'] . '"',
                $service['domainstatus'] === 'Terminated' => 'Terminated',
                default => $match['reason'] ?? 'No choice was made for its product',
            };

            $notes = $move ? ($serviceNotes[$serviceId] ?? []) : [];

            if($move && $target['kind'] === 'reseller' && strcasecmp($match['email'], Db::plain($client['email'] ?? '')) !== 0)
            {
                $notes[] = 'Check the match: the reseller\'s e-mail in the panel is "' . $match['email'] . '", the client\'s is "' . Db::plain($client['email'] ?? '') . '"';
            }

            $plans[] = [
                'id' => $serviceId,
                'client' => Db::plain(($client['firstname'] ?? '') . ' ' . ($client['lastname'] ?? '')),
                'domain' => (string) $service['domain'],
                'username' => (string) $service['username'],
                'status' => (string) $service['domainstatus'],
                'product' => $productId,
                'product_name' => $product ? Db::plain($product['name']) : '',
                'kind' => $product ? self::kind($product) : 'hosting',
                'move' => $move,
                'match' => $move ? $match['id'] : null,
                'reason' => $reason,
                'notes' => $notes,
            ];
        }

        return $plans;
    }

    /** @return array<int, list<string>> what is attached to a service and does not move with it */
    private function serviceNotes(): array
    {
        $serviceIds = array_keys($this->services);
        $notes = [];

        foreach(Db::rows(Capsule::table('tblupgrades')->whereIn('relid', $serviceIds)->where('type', 'package')->where('status', 'Pending')) as $upgrade)
        {
            $notes[(int) $upgrade['relid']][] = 'A pending upgrade order leads to product #' . (int) $upgrade['newvalue'] . ' and does not change; complete or cancel it first';
        }

        $cpanelAddons = array_column(Db::rows(Capsule::table('tbladdons')->where('module', 'cpanel')), 'name', 'id');

        foreach(Db::rows(Capsule::table('tblhostingaddons')->whereIn('hostingid', $serviceIds)->whereIn('addonid', array_keys($cpanelAddons))) as $addon)
        {
            $notes[(int) $addon['hostingid']][] = 'The addon "' . Db::plain($cpanelAddons[$addon['addonid']]) . '" keeps the cPanel module';
        }

        return $notes;
    }

    /** What a product's choice leaves behind. */
    private function productNotes(array $product, array $products): array
    {
        if($product['mode'] === 'skip')
        {
            return [];
        }

        $notes = $product['mode'] === 'existing' ? $this->differences($product['id'], $product['target'], $products) : [];

        if($product['mode'] === 'copy')
        {
            foreach(Db::rows(Capsule::table('tblproduct_upgrade_products')->where('product_id', $product['id'])->orderBy('id')) as $row)
            {
                $target = $this->products[(int) $row['upgrade_product_id']] ?? null;

                if($target && $target['servertype'] === 'cpanel' && ($products[(int) $target['id']]['mode'] ?? 'skip') === 'skip')
                {
                    $notes[] = 'The upgrade path to "' . Db::plain($target['name']) . '" is not copied, because that product stays on the cPanel module';
                }
            }

            $notes[] = $product['kind'] === 'reseller'
                ? 'The reseller limits of the copy are empty, so the limits in the panel stay as they are'
                : 'Of the cPanel module settings only the plan and SSH access are carried over';
        }

        if(Db::hasTable('tblusage_items') && Capsule::table('tblusage_items')->where('rel_id', $product['id'])->where('module', 'cpanel')->first())
        {
            $notes[] = 'The usage billing metrics of the cPanel module are not moved';
        }

        return $notes;
    }

    /** What the original has and the chosen existing product lacks. The existing product is not changed. */
    private function differences(int $productId, int $targetId, array $products): array
    {
        $notes = [];
        $missing = fn(array $has, array $wants) => array_diff($wants, $has);
        $prices = function (int $id): array {
            $rows = Db::rows(Capsule::table('tblpricing')->where('type', 'product')->where('relid', $id)->orderBy('currency'));

            return array_map(fn(array $row) => array_diff_key($row, ['id' => 0, 'relid' => 0]), $rows);
        };

        if($prices($productId) != $prices($targetId))
        {
            $notes[] = 'The existing product has other prices; the amounts of the moved services do not change';
        }

        $groups = fn(int $id) => array_column(Db::rows(Capsule::table('tblproductconfiglinks')->where('pid', $id)), 'gid');

        if($missing($groups($targetId), $groups($productId)))
        {
            $notes[] = 'The existing product lacks configurable option groups: #' . implode(', #', $missing($groups($targetId), $groups($productId)));
        }

        $fields = fn(int $id) => array_keys(self::fieldsByName($id));

        if($missing($fields($targetId), $fields($productId)))
        {
            $notes[] = 'The existing product lacks custom fields, so their values are not moved: ' . implode(', ', $missing($fields($targetId), $fields($productId)));
        }

        foreach(['tbladdons' => ['name', 'addons'], 'tblpromotions' => ['code', 'promotions']] as $table => [$label, $what])
        {
            $lacking = [];

            foreach(Db::rows(Capsule::table($table)->orderBy('id')) as $row)
            {
                $column = ProductCopier::LISTS[$table][0];
                $ids = Db::ids($row[$column]);

                if(in_array((string) $productId, $ids, true) && !in_array((string) $targetId, $ids, true))
                {
                    $lacking[] = Db::plain($row[$label]);
                }
            }

            if($lacking)
            {
                $notes[] = 'The existing product is not part of these ' . $what . ' of the old one: ' . implode(', ', $lacking);
            }
        }

        $paths = fn(int $id) => array_map('intval', array_column(Db::rows(Capsule::table('tblproduct_upgrade_products')->where('product_id', $id)), 'upgrade_product_id'));
        $wanted = array_map(fn(int $id) => $products[$id]['target'] ?? $id, $paths($productId));

        if($missing($paths($targetId), $wanted))
        {
            $notes[] = 'The existing product keeps its own upgrade paths, which differ from those of the old one';
        }

        return $notes;
    }

    /** @return array<string, int> the custom fields of a product: ID by name, the part before "|" */
    public static function fieldsByName(int $productId): array
    {
        $fields = [];

        foreach(Db::rows(Capsule::table('tblcustomfields')->where('type', 'product')->where('relid', $productId)->orderBy('id')) as $row)
        {
            $fields[trim(explode('|', (string) $row['fieldname'])[0])] ??= (int) $row['id'];
        }

        return $fields;
    }

    private function warnings(array $products): array
    {
        $warnings = [];

        if($this->server['type'] === 'AdminBolt')
        {
            return $warnings;
        }

        $groupIds = array_column(Db::rows(Capsule::table('tblservergroupsrel')->where('serverid', $this->server['id'])), 'groupid');
        $groups = array_column(Db::rows(Capsule::table('tblservergroups')->whereIn('id', $groupIds)->orderBy('id')), 'name', 'id');

        foreach($groups as $groupId => $name)
        {
            $names = [];

            foreach($this->products as $product)
            {
                if($product['servertype'] === 'cpanel' && (int) $product['servergroup'] === (int) $groupId)
                {
                    $names[] = Db::plain($product['name']);
                }
            }

            if($names)
            {
                $warnings[] = 'The server stays in the server group "' . Db::plain($name) . '" of cPanel products (' . implode(', ', $names) . '). New orders of these products can still be placed on it and would fail. After the move, take the server out of this group or hide these products.';
            }
        }

        if($this->server['active'])
        {
            $warnings[] = 'This server is the default server of the cPanel module. Choose another default for cPanel products without a server group.';
        }

        return $warnings;
    }
}
