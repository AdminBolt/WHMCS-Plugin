<?php

/**
 * The addon that moves services from the cPanel module to the AdminBolt
 * module (AB-4279), on a real database: 4 cPanel products, 14 services on the
 * converted server and one on a server that still runs cPanel.
 * Run: php tests/ServiceMoverTest.php
 */

require_once __DIR__ . '/bootstrap.php';
require_once __DIR__ . '/database.php';

use AdminBolt\ServiceMover\Mover;
use AdminBolt\ServiceMover\Panel;
use AdminBolt\ServiceMover\Planner;
use ModulesGarden\AdminBolt\Actions\ChangePackage;
use ModulesGarden\AdminBolt\Actions\SuspendAccount;
use ModulesGarden\AdminBolt\Actions\UnsuspendAccount;
use ModulesGarden\AdminBolt\Api\AdminBolt;
use ModulesGarden\AdminBolt\Api\ApiException;
use WHMCS\Database\Capsule;

if(!function_exists('localAPI'))
{
    function localAPI(string $command, array $values): array
    {
        return ['result' => 'success', 'password' => $command === 'EncryptPassword' ? 'enc(' . $values['password2'] . ')' : preg_replace('/^enc\((.*)\)$/', '$1', $values['password2'])];
    }

    function generate_token(string $type): string
    {
        return '<input type="hidden" name="token" value="test-token">';
    }

    function check_token(string $namespace): void
    {
        if($namespace !== 'WHMCS.admin.default' || ($_POST['token'] ?? '') !== 'test-token')
        {
            throw new RuntimeException('Invalid Token');
        }
    }

    function logActivity(string $message): void
    {
        $GLOBALS['activityLog'][] = $message;
    }
}

require_once __DIR__ . '/../modules/addons/adminboltmover/adminboltmover.php';

const MOVER_TABLES = [
    'tbladmins' => 'roleid disabled',
    'tbladdonmodules' => 'module setting value',
    'tblclients' => 'firstname lastname email',
    'tblservers' => 'name ipaddress hostname type username password accesshash secure port active disabled',
    'tblservergroups' => 'name filltype',
    'tblservergroupsrel' => 'groupid serverid',
    'tblproducts' => 'type gid name slug description hidden welcomeemail stockcontrol qty paytype autosetup servertype servergroup configoption1 configoption2 configoption7 configoption24 tax order retired created_at updated_at',
    'tblpricing' => 'type currency relid msetupfee qsetupfee ssetupfee asetupfee bsetupfee tsetupfee monthly quarterly semiannually annually biennially triennially',
    'tblproductconfiglinks' => 'gid pid',
    'tblproduct_downloads' => 'product_id download_id created_at updated_at',
    'tblproduct_upgrade_products' => 'product_id upgrade_product_id created_at updated_at',
    'tblproducts_slugs' => 'product_id group_id group_slug slug active clicks created_at updated_at',
    'tblcustomfields' => 'type relid fieldname fieldtype description fieldoptions regexpr adminonly required showorder showinvoice sortorder created_at updated_at',
    'tblcustomfieldsvalues' => 'fieldid relid value created_at updated_at',
    'tbldynamic_translations' => 'related_type related_id language translation input_type created_at updated_at',
    'tbladdons' => 'packages name module',
    'tblhostingaddons' => 'hostingid addonid status',
    'tblpromotions' => 'code type value cycles appliesto requires',
    'tblhosting' => 'userid orderid packageid server regdate domain paymentmethod firstpaymentamount amount billingcycle nextduedate nextinvoicedate domainstatus username password promoid',
    'tblhostingconfigoptions' => 'relid configid optionid qty',
    'tblupgrades' => 'type relid originalvalue newvalue status',
    'tblusage_items' => 'rel_type rel_id module metric',
    'mod_adminboltmover_runs' => 'server_id server_name admin_id status services created_at undone_at journal',
];

function mover_insert(string $table, array $rows): void
{
    foreach($rows as $id => $row)
    {
        Capsule::table($table)->insert(['id' => $id] + $row);
    }
}

function mover_database(): SqliteDatabase
{
    $database = SqliteDatabase::make();

    foreach(MOVER_TABLES as $table => $columns)
    {
        $database->pdo->exec("CREATE TABLE \"$table\" (id INTEGER PRIMARY KEY AUTOINCREMENT, \"" . str_replace(' ', '", "', $columns) . '")');
    }

    Capsule::$database = $database;

    mover_insert('tbladmins', [1 => ['roleid' => 1, 'disabled' => 0], 2 => ['roleid' => 2, 'disabled' => 0], 3 => ['roleid' => 1, 'disabled' => 1]]);
    mover_insert('tbladdonmodules', [1 => ['module' => 'adminboltmover', 'setting' => 'access', 'value' => '1,3']]);
    mover_insert('tblclients', [1 => ['firstname' => 'Ann', 'lastname' => 'O&#039;Neil', 'email' => 'ann@example.com'], 2 => ['firstname' => 'Bob', 'lastname' => '<b>Ray</b>', 'email' => 'bob@example.com']]);

    $server = ['ipaddress' => '192.0.2.1', 'hostname' => 'one.example.com', 'type' => 'cpanel', 'username' => 'root', 'password' => 'enc(whm)', 'accesshash' => 'WHMTOKEN', 'secure' => 'on', 'port' => null, 'active' => 1, 'disabled' => 0];
    mover_insert('tblservers', [1 => ['name' => 'One'] + $server, 2 => ['name' => 'Two', 'hostname' => 'two.example.com', 'active' => 0] + $server]);
    mover_insert('tblservergroups', [1 => ['name' => 'cPanel servers', 'filltype' => 1]]);
    mover_insert('tblservergroupsrel', [1 => ['groupid' => 1, 'serverid' => 1], 2 => ['groupid' => 1, 'serverid' => 2]]);

    $product = ['type' => 'hostingaccount', 'gid' => 1, 'slug' => '', 'description' => 'd', 'hidden' => 0, 'welcomeemail' => 5, 'stockcontrol' => 0, 'qty' => 0, 'paytype' => 'recurring', 'autosetup' => 'payment', 'servertype' => 'cpanel', 'servergroup' => 1,
        'configoption1' => '', 'configoption2' => '10', 'configoption7' => '', 'configoption24' => 'x', 'tax' => 1, 'order' => 1, 'retired' => 0, 'created_at' => '2020-01-01 00:00:00', 'updated_at' => '2020-01-01 00:00:00'];
    mover_insert('tblproducts', [
        1 => ['name' => 'Basic', 'configoption1' => 'basic', 'configoption7' => 'on'] + $product,
        2 => ['name' => 'Tom &amp; Pro', 'configoption1' => 'Tom &amp; Pro'] + $product,
        3 => ['name' => 'Reseller', 'type' => 'reselleraccount'] + $product,
        4 => ['name' => 'Business', 'configoption1' => 'gone_plan'] + $product,
        // Not on the server, but Pro can be upgraded to it.
        5 => ['name' => 'Enterprise', 'configoption1' => 'enterprise'] + $product,
        6 => ['name' => 'Existing AdminBolt', 'servertype' => 'AdminBolt', 'configoption1' => 'name:business', 'configoption2' => ''] + $product,
        7 => ['name' => 'Licence', 'type' => 'other', 'servertype' => 'licensing'] + $product,
        8 => ['name' => 'AdminBolt, other plan', 'servertype' => 'AdminBolt', 'configoption1' => 'name:elsewhere'] + $product,
    ]);

    $id = 0;

    foreach([1, 2, 3, 4, 5, 6] as $productId)
    {
        foreach([1, 2] as $currency)
        {
            mover_insert('tblpricing', [++$id => ['type' => 'product', 'currency' => $currency, 'relid' => $productId, 'msetupfee' => '1.00', 'qsetupfee' => '0.00', 'ssetupfee' => '0.00', 'asetupfee' => '2.00', 'bsetupfee' => '0.00', 'tsetupfee' => '0.00',
                'monthly' => $productId . '.99', 'quarterly' => '-1.00', 'semiannually' => '5.0' . $currency, 'annually' => $productId . '0.00', 'biennially' => '-1.00', 'triennially' => '99.0' . $currency]]);
        }
    }

    // An addon price with the ID of a product must not be copied.
    mover_insert('tblpricing', [++$id => ['type' => 'addon', 'currency' => 1, 'relid' => 1, 'monthly' => '7.77']]);
    mover_insert('tblproductconfiglinks', [1 => ['gid' => 10, 'pid' => 1], 2 => ['gid' => 11, 'pid' => 1], 3 => ['gid' => 10, 'pid' => 4]]);
    mover_insert('tblproduct_downloads', [1 => ['product_id' => 1, 'download_id' => 9]]);
    mover_insert('tblproduct_upgrade_products', [
        1 => ['product_id' => 1, 'upgrade_product_id' => 2],
        2 => ['product_id' => 1, 'upgrade_product_id' => 4],
        3 => ['product_id' => 2, 'upgrade_product_id' => 5],
        4 => ['product_id' => 1, 'upgrade_product_id' => 7],
    ]);
    mover_insert('tblproducts_slugs', [
        1 => ['product_id' => 1, 'group_id' => 1, 'group_slug' => 'web', 'slug' => 'basic', 'active' => 1, 'clicks' => 5],
        2 => ['product_id' => 7, 'group_id' => 1, 'group_slug' => 'web', 'slug' => 'basic-adminbolt', 'active' => 1, 'clicks' => 0],
    ]);
    $field = ['type' => 'product', 'fieldtype' => 'text', 'description' => 'Why', 'fieldoptions' => 'a,b', 'regexpr' => '', 'adminonly' => '', 'required' => 'on', 'showorder' => 'on', 'showinvoice' => '', 'sortorder' => 3];
    mover_insert('tblcustomfields', [
        1 => ['relid' => 1, 'fieldname' => 'note|Your note'] + $field,
        2 => ['relid' => 1, 'fieldname' => 'Colour'] + $field,
        3 => ['relid' => 4, 'fieldname' => 'note|Your note'] + $field,
        4 => ['relid' => 4, 'fieldname' => 'vat'] + $field,
        5 => ['relid' => 6, 'fieldname' => 'note|Note'] + $field,
        // Left from an earlier try to switch the product by hand.
        6 => ['relid' => 2, 'fieldname' => 'hostingAccountId|Hosting Account ID'] + $field,
    ]);
    mover_insert('tblcustomfieldsvalues', [
        1 => ['fieldid' => 1, 'relid' => 101, 'value' => 'hello'],
        2 => ['fieldid' => 2, 'relid' => 101, 'value' => 'a'],
        3 => ['fieldid' => 1, 'relid' => 115, 'value' => 'other server'],
        4 => ['fieldid' => 3, 'relid' => 108, 'value' => 'biz'],
        5 => ['fieldid' => 4, 'relid' => 108, 'value' => 'PL1'],
        6 => ['fieldid' => 5, 'relid' => 108, 'value' => 'stale'],
        7 => ['fieldid' => 6, 'relid' => 104, 'value' => '99999'],
    ]);
    mover_insert('tbldynamic_translations', [
        1 => ['related_type' => 'product.{id}.name', 'related_id' => 1, 'language' => 'polish', 'translation' => 'Podstawowy', 'input_type' => 'text'],
        2 => ['related_type' => 'custom_field.{id}.name', 'related_id' => 1, 'language' => 'polish', 'translation' => 'Notatka', 'input_type' => 'text'],
        3 => ['related_type' => 'product_addon.{id}.name', 'related_id' => 1, 'language' => 'polish', 'translation' => 'Dodatek', 'input_type' => 'text'],
    ]);
    mover_insert('tbladdons', [1 => ['packages' => '1,2', 'name' => 'Backup', 'module' => ''], 2 => ['packages' => '4,110', 'name' => 'Priority', 'module' => ''], 3 => ['packages' => '', 'name' => 'IP', 'module' => 'cpanel']]);
    mover_insert('tblhostingaddons', [1 => ['hostingid' => 102, 'addonid' => 3, 'status' => 'Active']]);
    $promotion = ['type' => 'Percentage', 'value' => '10.00', 'cycles' => ''];
    mover_insert('tblpromotions', [
        1 => ['code' => 'TEN', 'appliesto' => '1,A1,D.com', 'requires' => ''] + $promotion,
        2 => ['code' => 'BIZ', 'appliesto' => '4', 'requires' => '2'] + $promotion,
        3 => ['code' => 'ALL', 'appliesto' => '', 'requires' => ''] + $promotion,
    ]);

    $service = ['userid' => 1, 'orderid' => 1, 'server' => 1, 'regdate' => '2025-01-01', 'paymentmethod' => 'banktransfer', 'firstpaymentamount' => '3.21', 'billingcycle' => 'Monthly', 'nextduedate' => '2027-01-15', 'nextinvoicedate' => '2027-01-08', 'domainstatus' => 'Active', 'password' => 'enc(p)', 'promoid' => 1];
    $services = [];

    foreach([
        101 => [1, 'a.com', 'aaa'], 102 => [1, 'b.com', 'bbb'], 103 => [1, 'c.com', 'ccc'], 104 => [2, 'd.com', 'ddd'],
        105 => [2, 'e.com', 'eee'], 106 => [3, 'r1.com', 'resone'], 107 => [3, 'r2.com', 'restwo'], 108 => [4, 'f.com', 'fff'],
        109 => [1, 'missing.com', 'nomatch'], 110 => [1, 'a.com', 'aaa'], 111 => [2, 'wrong-domain.com', 'eee'],
        112 => [2, 'g.com', 'ggg'], 113 => [2, 'g.com', 'ggg'], 114 => [7, 'lic.com', 'lic'], 115 => [1, 'a.com', 'aaa'],
    ] as $serviceId => [$productId, $domain, $username])
    {
        $services[$serviceId] = ['packageid' => $productId, 'domain' => $domain, 'username' => $username, 'amount' => $productId . '.' . $serviceId] + $service;
    }

    $services[102] = ['domainstatus' => 'Suspended', 'userid' => 2, 'username' => 'BBB'] + $services[102];
    $services[110] = ['domainstatus' => 'Terminated'] + $services[110];
    $services[115] = ['server' => 2] + $services[115];
    mover_insert('tblhosting', $services);
    mover_insert('tblhostingconfigoptions', [1 => ['relid' => 101, 'configid' => 50, 'optionid' => 500, 'qty' => 2]]);
    mover_insert('tblupgrades', [1 => ['type' => 'package', 'relid' => 103, 'originalvalue' => '1', 'newvalue' => '2,monthly', 'status' => 'Pending']]);
    mover_insert('tblusage_items', [1 => ['rel_type' => 'Product', 'rel_id' => 2, 'module' => 'cpanel', 'metric' => 'disk']]);

    return $database;
}

function mover_panel_handler(array &$log = []): callable
{
    $accounts = [];

    foreach([11 => ['a.com', 'aaa'], 12 => ['b.com', 'bbb'], 13 => ['c.com', 'ccc'], 14 => ['d.com', 'ddd'], 15 => ['e.com', 'eee'], 18 => ['f.com', 'fff'], 19 => ['g.com', 'ggg']] as $id => [$domain, $username])
    {
        $accounts[$id] = ['id' => $id, 'domain' => $domain, 'username' => $username, 'hosting_plan_id' => 1];
    }

    $resellers = [21 => ['id' => 21, 'username' => 'resone', 'email' => 'ANN@example.com'], 22 => ['id' => 22, 'username' => 'restwo', 'email' => 'someone@example.com']];
    $plans = [
        ['id' => 1, 'name' => 'Basic', 'reseller_id' => null], ['id' => 2, 'name' => 'Tom & Pro', 'reseller_id' => null], ['id' => 3, 'name' => 'enterprise', 'reseller_id' => null],
        ['id' => 4, 'name' => 'business', 'reseller_id' => null], ['id' => 5, 'name' => 'gone_plan', 'reseller_id' => 21], ['id' => 6, 'name' => 'twice', 'reseller_id' => null], ['id' => 7, 'name' => 'twice', 'reseller_id' => null],
    ];

    return function (string $method, string $endpoint, ?array $body) use (&$accounts, $resellers, $plans, &$log): array {
        $log[] = "$method $endpoint";

        if(preg_match('#^/api/hosting-accounts/(\d+)$#', $endpoint, $m))
        {
            if($method === 'PUT')
            {
                $accounts[$m[1]]['hosting_plan_id'] = array_column($plans, 'id', 'name')[$body['hosting_plan']];
            }

            return $accounts[$m[1]];
        }

        if(preg_match('#^/api/resellers/(\d+)$#', $endpoint, $m))
        {
            return $resellers[$m[1]];
        }

        return match($endpoint) {
            '/api/hosting-plans' => $plans,
            '/api/hosting-accounts' => array_values($accounts),
            '/api/resellers' => array_values($resellers),
            default => [],
        };
    };
}

/** Opens the addon page as WHMCS does and returns its HTML. */
function mover_page(array $post = []): string
{
    $_SERVER['REQUEST_METHOD'] = $post ? 'POST' : 'GET';
    $_POST = $post ? $post + ['token' => 'test-token'] : [];
    ob_start();

    try
    {
        adminboltmover_output(['modulelink' => 'addonmodules.php?module=adminboltmover']);
    }
    finally
    {
        $html = ob_get_clean();
    }

    return $html;
}

const MOVER_CONNECTION = ['step' => 'products', 'server' => 1, 'hostname' => 'one.example.com', 'port' => '8443', 'apikey' => 'KEY', 'apisecret' => 'SECRET'];
const MOVER_CHOICES = [
    'step' => 'preview',
    'mode' => [1 => 'copy', 2 => 'copy', 3 => 'copy', 4 => 'existing', 5 => 'copy'],
    'plan' => [1 => 'Basic', 2 => 'Tom%20%26%20Pro', 4 => '', 5 => 'enterprise'],
    'ssh' => [1 => '1'],
    'product' => [4 => '6'],
];

/** The services as billing sees them: everything but the product. */
function mover_billing(): array
{
    return array_map(fn(object $row) => array_diff_key((array) $row, ['packageid' => 0]), [...Capsule::table('tblhosting')->orderBy('id')->get()]);
}

/** What belongs to a product, without the IDs of the rows and of the product. */
function mover_parts(int $productId): array
{
    $rows = fn(string $table, string $column, array $drop) => array_map(
        fn(object $row) => array_diff_key((array) $row, array_flip([...$drop, 'id', $column, 'created_at', 'updated_at'])),
        [...Capsule::table($table)->where($column, $productId)->orderBy('id')->get()]
    );

    return [
        'pricing' => array_values(array_filter($rows('tblpricing', 'relid', []), fn(array $row) => $row['type'] === 'product')),
        'options' => $rows('tblproductconfiglinks', 'pid', []),
        'downloads' => $rows('tblproduct_downloads', 'product_id', []),
        'fields' => array_values(array_filter($rows('tblcustomfields', 'relid', []), fn(array $row) => !str_starts_with($row['fieldname'], 'hostingAccountId|') && !str_starts_with($row['fieldname'], 'resellerId|'))),
    ];
}

function mover_values(int $serviceId): array
{
    $values = [];
    $productId = Capsule::table('tblhosting')->where('id', $serviceId)->first()->packageid;

    foreach(Capsule::table('tblcustomfields')->where('type', 'product')->where('relid', $productId)->get() as $field)
    {
        foreach(Capsule::table('tblcustomfieldsvalues')->where('fieldid', $field->id)->where('relid', $serviceId)->get() as $value)
        {
            $values[explode('|', $field->fieldname)[0]][] = $value->value;
        }
    }

    return array_map(fn(array $all) => count($all) === 1 ? $all[0] : $all, $values);
}

/** The parameters WHMCS gives the module for a service, built from the database. */
function mover_params(int $serviceId): array
{
    $service = Capsule::table('tblhosting')->where('id', $serviceId)->first();
    $product = Capsule::table('tblproducts')->where('id', $service->packageid)->first();

    return [
        'serviceid' => $serviceId, 'packageid' => (int) $product->id, 'producttype' => $product->type, 'moduletype' => $product->servertype,
        'domain' => $service->domain, 'username' => $service->username, 'customfields' => mover_values($serviceId),
        'configoption1' => $product->configoption1, 'configoption2' => $product->configoption2,
    ];
}

function mover_fingerprint(string $html): string
{
    return preg_match('/name="plan" value="([0-9a-f]{64})"/', $html, $m) ? $m[1] : '';
}

/** A new database and panel, a signed-in administrator, and the preview of the standard choices. */
function mover_preview(): array
{
    $database = mover_database();
    $log = [];
    $handler = mover_panel_handler($log);
    Panel::$clientFactory = function (string $url, string $key, string $secret) use ($handler): TestApi {
        $GLOBALS['moverClient'] = [$url, $key, $secret];
        return new TestApi($handler);
    };
    $_SESSION = ['adminid' => 1];
    mover_page(['step' => 'connection', 'server' => 1]);
    $products = mover_page(MOVER_CONNECTION);

    return [$database, $products, mover_page(MOVER_CHOICES), &$log];
}

// --- Who may open the page -------------------------------------------------

mover_database();

foreach(['nobody' => [], 'another role' => ['adminid' => 2], 'a disabled administrator' => ['adminid' => 3], 'an unknown administrator' => ['adminid' => 9], 'a client' => ['uid' => 1]] as $who => $session)
{
    $_SESSION = $session;
    $html = mover_page();
    check(str_contains($html, 'Sign in as a WHMCS administrator') && !str_contains($html, '<form'), "the page is closed for $who");
}

$_SESSION = ['adminid' => 1];
$html = mover_page();
check(str_contains($html, '<form') && str_contains($html, 'One (one.example.com, cPanel module)'), 'an administrator with the role gets the page');
check(error_of(fn() => mover_page(['step' => 'undo', 'token' => 'forged'])) === 'Invalid Token', 'a form without the WHMCS token is refused');
$direct = shell_exec(escapeshellarg(PHP_BINARY) . ' ' . escapeshellarg(realpath(__DIR__ . '/../modules/addons/adminboltmover/adminboltmover.php')));
check($direct === 'This file cannot be accessed directly', 'the file cannot be opened directly');

// --- Choices and preview ---------------------------------------------------

[$database, $products, $preview, $log] = mover_preview();
$original = $database->dump();
check($GLOBALS['moverClient'] === ['https://one.example.com:8443', 'KEY', 'SECRET'], 'the panel is read with the entered key');
check(!str_contains($products . $preview, 'SECRET') && !str_contains(json_encode($_SESSION['adminboltmover']['input']), '"SECRET"'), 'the API secret is not in the page and is encrypted in the session');
check(str_contains($products, '<option value="Basic" selected>'), 'the plan with the name of the package is proposed, ignoring case');
check(str_contains($products, '<option value="Tom%20%26%20Pro" selected>'), 'a package name WHMCS stores HTML-encoded finds its plan');
check(str_contains($products, 'The server has no plan named &quot;gone_plan&quot;.'), 'a missing plan is reported; a reseller\'s plan of that name does not count');
check(str_contains($products, '#5 Enterprise') && !str_contains($products, '#7 Licence'), 'the target of an upgrade path is offered too, a product of another module is not');
check(str_contains($products, '#6 Existing AdminBolt') && !str_contains($products, '#8 AdminBolt, other plan'), 'an existing product is offered only when the server has its plan');
check(preg_match('/8 of 14 services on &quot;One&quot; will be moved/', $preview) === 1, 'the preview counts the services');

foreach([
    'Terminated' => 110, 'No hosting account with this domain and user name on the server' => 109, 'Services #112, #113 match the same account' => 112,
    'Its product uses the module &quot;licensing&quot;' => 114,
] as $reason => $serviceId)
{
    check(preg_match('/<td>#' . $serviceId . '<\/td>(?:(?!<\/tr>).)*Not moved(?:(?!<\/tr>).)*' . preg_quote($reason, '/') . '/s', $preview) === 1, "service #$serviceId is listed as not moved: $reason");
}

foreach(range(101, 114) as $serviceId)
{
    check(str_contains($preview, "<td>#$serviceId</td>"), "the preview lists service #$serviceId");
}

check(!str_contains($preview, '<td>#115</td>'), 'the service on the other server is not in the preview');
check(str_contains($preview, 'Account ID 11<') && str_contains($preview, 'Reseller ID 21<'), 'the preview shows the account ID and the reseller ID');
check(substr_count($preview, 'Check the match: the reseller') === 1, 'only the reseller with another e-mail than its client is marked');
check(str_contains($preview, 'A pending upgrade order leads to product #2') && str_contains($preview, 'The addon &quot;IP&quot; keeps the cPanel module'), 'the preview shows what stays behind on a service');
check(str_contains($preview, 'lacks custom fields, so their values are not moved: vat') && str_contains($preview, 'addons of the old one: Priority') && str_contains($preview, 'promotions of the old one: BIZ') && str_contains($preview, 'has other prices') && str_contains($preview, 'option groups: #10'), 'the preview shows what an existing product lacks');
check(str_contains($preview, 'usage billing metrics') && str_contains($preview, 'New orders of these products can still be placed on it'), 'the preview warns about usage billing and the cPanel server group');
check(str_contains($preview, '&lt;b&gt;Ray&lt;/b&gt;') && !str_contains($preview, '<b>Ray'), 'client names are escaped');
check($database->dump() === $original, 'nothing is written before the confirmation');
check(array_filter($log, fn(string $call) => !str_starts_with($call, 'GET ')) === [], 'the panel is only read');

foreach([
    'a missing plan' => [['plan' => [1 => 'nope'] + MOVER_CHOICES['plan']], 'the server has no plan &quot;nope&quot;'],
    'an ambiguous plan' => [['plan' => [1 => 'twice'] + MOVER_CHOICES['plan']], 'more than one plan on the server has the name'],
    'no choice' => [['mode' => [1 => 'skip'] + MOVER_CHOICES['mode']], 'it has services to move'],
    'an existing product of another type' => [['mode' => [3 => 'existing'] + MOVER_CHOICES['mode'], 'product' => [3 => '6', 4 => '6']], 'choose an AdminBolt product of the same type'],
] as $what => [$change, $message])
{
    $html = mover_page($change + MOVER_CHOICES);
    check(str_contains($html, $message) && mover_fingerprint($html) === '', "$what cannot be confirmed");
}

// --- The run ---------------------------------------------------------------

[$database, , $preview, $log] = mover_preview();
$original = $database->dump();
$billing = mover_billing();
$parts = array_combine([1, 2, 3, 5], array_map('mover_parts', [1, 2, 3, 5]));
$result = mover_page(['step' => 'run', 'plan' => mover_fingerprint($preview)]);
$after = $database->dump();
check(str_contains($result, 'Run #1 moved 8 services'), 'the run reports its services');
$row = fn(string $table, int $id) => (array) Capsule::table($table)->where('id', $id)->first();
$copyOf = array_map(fn(int $serviceId) => (int) $row('tblhosting', $serviceId)['packageid'], [1 => 101, 2 => 104, 3 => 106]);
$copyOf[5] = max($copyOf) + 1;

check(array_diff_key($row('tblservers', 1), $row('tblservers', 2)) === [] && $row('tblservers', 1)['type'] === 'AdminBolt' && $row('tblservers', 1)['username'] === 'KEY' && $row('tblservers', 1)['password'] === 'enc(SECRET)' && $row('tblservers', 1)['accesshash'] === '' && (int) $row('tblservers', 1)['port'] === 8443, 'the server uses the AdminBolt module');
check($after['tblservers'][1] === $original['tblservers'][1], 'the other server is unchanged');
check(mover_billing() == $billing, 'amounts, dates and statuses of all services are unchanged');

foreach([1 => [101, 102, 103], 2 => [104, 105], 3 => [106, 107]] as $productId => $serviceIds)
{
    foreach($serviceIds as $serviceId)
    {
        check((int) $row('tblhosting', $serviceId)['packageid'] === $copyOf[$productId], "service #$serviceId is on the copy of #$productId");
    }
}

check((int) $row('tblhosting', 108)['packageid'] === 6, 'service #108 is on the existing product');

foreach([109 => 1, 110 => 1, 111 => 2, 112 => 2, 113 => 2, 114 => 7, 115 => 1] as $serviceId => $productId)
{
    check((int) $row('tblhosting', $serviceId)['packageid'] === $productId, "service #$serviceId keeps its product");
}

foreach($copyOf as $productId => $copyId)
{
    $old = $row('tblproducts', $productId);
    $copy = $row('tblproducts', $copyId);
    check($copy['name'] === $old['name'] && $copy['servertype'] === 'AdminBolt' && (int) $copy['hidden'] === 1 && $copy['configoption24'] === '', "the copy of #$productId uses the AdminBolt module and is hidden");
    check(array_diff_key(array_diff_assoc($copy, $old), array_flip(['id', 'servertype', 'servergroup', 'hidden', 'configoption1', 'configoption2', 'configoption7', 'configoption24', 'created_at', 'updated_at'])) === [], "the copy of #$productId has the other settings of the original");
    check(mover_parts($copyId) == $parts[$productId], "the copy of #$productId has the same prices, options, downloads and custom fields");
    check(mover_parts($productId) == $parts[$productId], "product #$productId itself is unchanged");
}

check($row('tblproducts', $copyOf[1])['configoption1'] === 'name:Basic' && $row('tblproducts', $copyOf[1])['configoption2'] === 'on' && $row('tblproducts', $copyOf[2])['configoption1'] === 'name:Tom%20%26%20Pro' && $row('tblproducts', $copyOf[2])['configoption2'] === '', 'the copies have the plan and SSH setting');
$upgrades = fn(int $id) => array_map(fn(object $path) => (int) $path->upgrade_product_id, [...Capsule::table('tblproduct_upgrade_products')->where('product_id', $id)->orderBy('id')->get()]);
check($upgrades($copyOf[1]) === [$copyOf[2], 6, 7] && $upgrades($copyOf[2]) === [$copyOf[5]] && $upgrades(1) === [2, 4, 7], 'the upgrade paths of the copies lead to the AdminBolt products');
check($row('tbladdons', 1)['packages'] === "1,2,$copyOf[1],$copyOf[2]" && $row('tbladdons', 2)['packages'] === '4,110', 'the addons are offered for the copies');
check($row('tblpromotions', 1)['appliesto'] === "1,A1,D.com,$copyOf[1]" && $row('tblpromotions', 2)['requires'] === "2,$copyOf[2]" && $row('tblpromotions', 3)['appliesto'] === '', 'the promotions apply to the copies');
check($after['tblhostingconfigoptions'] === $original['tblhostingconfigoptions'], 'the configurable option values are unchanged');
check(mover_values(101) == ['note' => 'hello', 'Colour' => 'a', 'hostingAccountId' => '11'], 'the custom field values moved with the service');
check(mover_values(104) == ['hostingAccountId' => '14'], 'an old account ID is replaced by the matched one');
check(mover_values(108) == ['note' => 'biz', 'hostingAccountId' => '18'], 'the values move to the fields of the same name of an existing product');
check(mover_values(106) == ['resellerId' => '21'] && mover_values(115) == ['note' => 'other server'], 'a reseller has its ID, and the other server\'s service its values');
$group = (int) $row('tblproducts', $copyOf[1])['servergroup'];
check($group !== 1 && $group === (int) $row('tblproducts', $copyOf[5])['servergroup'] && count([...Capsule::table('tblservergroupsrel')->where('groupid', $group)->get()]) === 1, 'the copies use one new server group with this server only');
check((int) Capsule::table('tbldynamic_translations')->where('related_id', $copyOf[1])->where('related_type', 'product.{id}.name')->first()?->id > 0, 'the translations are copied');
check(Capsule::table('tblproducts_slugs')->where('product_id', $copyOf[1])->first()->slug === 'basic-adminbolt-2', 'the copy has a free store address');

// The module commands, with what WHMCS would hand them now.
$log = [];
$api = new TestApi(mover_panel_handler($log));

foreach([[SuspendAccount::class, 101], [UnsuspendAccount::class, 101], [ChangePackage::class, 101], [ChangePackage::class, 104], [SuspendAccount::class, 108], [ChangePackage::class, 108], [SuspendAccount::class, 106], [UnsuspendAccount::class, 106]] as [$action, $serviceId])
{
    check(mover_params($serviceId)['moduletype'] === 'AdminBolt' && with_api(new $action(mover_params($serviceId)), $api)->execute() === 'success', basename(str_replace('\\', '/', $action)) . " works on service #$serviceId");
}

check(in_array('POST /api/hosting-accounts/11/suspend', $log, true) && in_array('POST /api/resellers/21/unsuspend', $log, true), 'the commands reach the matched account and reseller');

// --- Confirming twice, and a second run for what was left ------------------

$database->countWrite();
$html = mover_page(['step' => 'run', 'plan' => mover_fingerprint($preview)]);
check(str_contains($html, 'no longer in your session') && $database->dump() === $after, 'the same confirmation sent twice writes nothing');

Capsule::table('tblhosting')->where('id', 109)->update(['username' => 'ggg', 'domain' => 'g.com']);
Capsule::table('tblhosting')->where('id', 112)->update(['domainstatus' => 'Terminated']);
Capsule::table('tblhosting')->where('id', 113)->update(['domainstatus' => 'Cancelled']);
$html = mover_page(['step' => 'products', 'server' => 1, 'hostname' => '', 'port' => '', 'apikey' => '', 'apisecret' => '']);
check($GLOBALS['moverClient'] === ['https://one.example.com:8443', 'KEY', 'SECRET'], 'a later run uses the saved server settings');
$html = mover_page(['mode' => [1 => 'existing', 2 => 'skip', 4 => 'skip', 5 => 'skip'], 'product' => [1 => (string) $copyOf[1]]] + MOVER_CHOICES);
check(str_contains($html, '1 of 14 services') && str_contains($html, 'run #1 of') && str_contains($html, 'Already uses the AdminBolt module'), 'the second run moves the service that has a match now; the active one of two claims it');
$html = mover_page(['step' => 'run', 'plan' => mover_fingerprint($html)]);
check(str_contains($html, 'Run #2 moved 1 services') && (int) $row('tblhosting', 109)['packageid'] === $copyOf[1] && mover_values(109) == ['hostingAccountId' => '19'], 'the second run moves it to the copy of the first run');
check($row('mod_adminboltmover_runs', 1)['journal'] === '' && error_of(fn() => Mover::undo(1)) === 'Only the last run can be undone, and only once. Nothing was changed.', 'only the last run can be undone, and older server passwords are not kept');

// --- An account another service already uses -------------------------------

/** What the preview says about a service: its row without the tags. */
$previewRow = fn(string $html, int $serviceId): string => preg_match('/<tr><td>#' . $serviceId . '<\/td>.*?<\/tr>/s', $html, $m) ? strip_tags($m[0]) : '';
$secondRun = fn(): string => mover_page(['step' => 'products', 'server' => 1, 'hostname' => '', 'port' => '', 'apikey' => '', 'apisecret' => '']) . mover_page(MOVER_CHOICES);
$runFirst = fn() => mover_page(['step' => 'run', 'plan' => mover_fingerprint(mover_page(MOVER_CHOICES))]);

foreach([
    'a second run, with a cancelled service of the same account' => [101, 110, 11, function () use ($runFirst): void {
        Capsule::table('tblhosting')->where('id', 110)->update(['domainstatus' => 'Cancelled']);
        $runFirst();
    }],
    'a second run, when the moved service has another domain by now' => [101, 110, 11, function () use ($runFirst): void {
        Capsule::table('tblhosting')->where('id', 110)->update(['domainstatus' => 'Cancelled']);
        $runFirst();
        Capsule::table('tblhosting')->where('id', 101)->update(['domain' => 'renamed.com']);
    }],
    'a second run, with a cancelled service of the same reseller' => [106, 107, 21, function () use ($runFirst): void {
        Capsule::table('tblhosting')->where('id', 107)->update(['domainstatus' => 'Cancelled', 'username' => 'resone']);
        $runFirst();
    }],
    'a service switched by hand, without a stored ID' => [101, 110, 11, function (): void {
        Capsule::table('tblhosting')->where('id', 110)->update(['domainstatus' => 'Cancelled']);
        Capsule::table('tblhosting')->where('id', 101)->update(['packageid' => 6]);
    }],
    'a service of another module' => [101, 110, 11, function (): void {
        Capsule::table('tblhosting')->where('id', 110)->update(['domainstatus' => 'Cancelled']);
        Capsule::table('tblhosting')->where('id', 101)->update(['packageid' => 7]);
    }],
    'a service on another server entry of the same panel' => [101, 110, 11, function (): void {
        Capsule::table('tblhosting')->where('id', 110)->update(['domainstatus' => 'Cancelled']);
        mover_insert('tblservers', [3 => ['name' => 'Three', 'type' => 'AdminBolt', 'hostname' => 'ONE.example.com', 'active' => 0]]);
        Capsule::table('tblhosting')->where('id', 101)->update(['packageid' => 6, 'server' => 3]);
    }],
] as $what => [$holder, $other, $accountId, $change])
{
    mover_preview();
    $change();
    $holderBefore = (array) $row('tblhosting', $holder);
    $html = Capsule::table('tblservers')->where('id', 1)->first()->type === 'AdminBolt' ? $secondRun() : mover_page(MOVER_CONNECTION) . mover_page(MOVER_CHOICES);
    check(str_contains($previewRow($html, $other), "Not moved-Services #$holder, #$other match the same account"), "$what: service #$other is not offered the account of #$holder");
    $otherProduct = $row('tblhosting', $other)['packageid'];
    mover_page(['step' => 'run', 'plan' => mover_fingerprint($html)]);
    check($row('tblhosting', $other)['packageid'] === $otherProduct && !in_array((string) $accountId, mover_values($other), true) && (array) $row('tblhosting', $holder) === $holderBefore, "$what: the run changes neither of them");
}

// A terminated service has given its account up, also when its ID is still stored.
mover_preview();
$runFirst();
Capsule::table('tblhosting')->where('id', 101)->update(['domainstatus' => 'Terminated']);
Capsule::table('tblhosting')->where('id', 110)->update(['domainstatus' => 'Active']);
check(str_contains($previewRow($secondRun(), 110), 'Account ID 11'), 'the account of a terminated service can go to the service that uses it now');

// --- Undo ------------------------------------------------------------------

/** The tables without the run log and the numbers of re-created rows. */
$comparable = fn(array $dump) => array_diff_key($dump, ['mod_adminboltmover_runs' => 0]);

[$database, , $preview] = mover_preview();
$original = $database->dump();
mover_page(['step' => 'run', 'plan' => mover_fingerprint($preview)]);
$after = $database->dump();
check(str_contains(mover_page(['step' => 'undo', 'run' => '1']), 'Tick &quot;Undo this run&quot;') && $database->dump() === $after, 'the undo asks for a confirmation');
check(str_contains(mover_page(['step' => 'undo', 'run' => '1', 'confirm' => '1']), 'Run #1 was undone: 8 services'), 'the undo reports its services');
check($comparable($database->dump()) === $comparable($original), 'after the undo every table is as it was before the run');
check($row('mod_adminboltmover_runs', 1)['journal'] === '' && error_of(fn() => Mover::undo(1)) !== null, 'an undone run cannot be undone again');

// Billing goes on after the run; the undo keeps what it changed.
[$database, , $preview] = mover_preview();
mover_page(['step' => 'run', 'plan' => mover_fingerprint($preview)]);
Capsule::table('tblhosting')->where('id', 101)->update(['nextduedate' => '2027-02-15', 'domainstatus' => 'Suspended']);
Capsule::table('tblcustomfieldsvalues')->where('id', 1)->update(['value' => 'edited']);
Mover::undo(1);
check($row('tblhosting', 101)['nextduedate'] === '2027-02-15' && $row('tblhosting', 101)['domainstatus'] === 'Suspended' && (int) $row('tblhosting', 101)['packageid'] === 1 && mover_values(101) == ['note' => 'edited', 'Colour' => 'a'], 'the undo keeps later billing changes and custom field values');

/** Terminate and Create after the run: the service has a new panel account, and its ID in the field. */
$createAgain = function (int $serviceId, string $oldId, string $newId): void {
    Capsule::table('tblcustomfieldsvalues')->where('relid', $serviceId)->where('value', $oldId)->update(['value' => $newId]);
};
$upgradeTo = fn(int $productId, string $status = 'Pending') => mover_insert('tblupgrades', [2 => ['type' => 'package', 'relid' => 101, 'newvalue' => $productId . ',monthly', 'status' => $status]]);

foreach([
    'was terminated and still has its old ID stored' => fn() => Capsule::table('tblhosting')->where('id', 101)->update(['domainstatus' => 'Terminated']),
    'was created again and terminated again' => function () use ($createAgain): void {
        $createAgain(101, '11', '42');
        Capsule::table('tblhosting')->where('id', 101)->update(['domainstatus' => 'Terminated']);
    },
    'has an empty ID field' => fn() => $createAgain(101, '11', ''),
    'was created again, but the run did not record the IDs' => function () use ($createAgain, $row): void {
        $createAgain(101, '11', '42');
        $journal = json_decode($row('mod_adminboltmover_runs', 1)['journal'], true);
        $journal['services'] = array_map(fn(array $moved) => array_diff_key($moved, ['account' => 0]), $journal['services']);
        Capsule::table('mod_adminboltmover_runs')->where('id', 1)->update(['journal' => json_encode($journal)]);
    },
    'has a completed upgrade order to an AdminBolt product' => fn() => $upgradeTo(8, 'Completed'),
    'has a pending upgrade to a product of another module' => fn() => $upgradeTo(7),
] as $what => $change)
{
    mover_preview();
    $runFirst();
    $change();
    check(error_of(fn() => Mover::undo(1)) === null && (int) $row('tblhosting', 101)['packageid'] === 1, "the undo goes through when a moved service $what");
}

// A server that had the AdminBolt module before the run keeps it after the undo.
foreach(['a pending upgrade to an AdminBolt product does not stop the undo' => [fn() => $upgradeTo(8), null], 'a new panel account stops the undo' => [fn() => $createAgain(101, '11', '42'), 'Service #101 got another panel account']] as $what => [$change, $message])
{
    mover_preview();
    Capsule::table('tblservers')->where('id', 1)->update(['type' => 'AdminBolt']);
    mover_page(['step' => 'run', 'plan' => mover_fingerprint($secondRun())]);
    $moved = (int) $row('tblhosting', 101)['packageid'] !== 1;
    $change();
    $error = error_of(fn() => Mover::undo(1));
    check($moved && ($message === null ? $error === null : str_contains((string) $error, $message)), "on a server that already used the AdminBolt module, $what");
}

foreach([
    'a moved service has another product' => [fn() => Capsule::table('tblhosting')->where('id', 101)->update(['packageid' => 7]), 'Service #101 has another product'],
    'a moved service was terminated and created again' => [fn() => $createAgain(101, '11', '42'), 'Service #101 got another panel account or reseller after the run (ID 42 instead of 11); terminate it first'],
    'a moved reseller service was terminated and created again' => [fn() => $createAgain(106, '21', '43'), 'Service #106 got another panel account or reseller after the run (ID 43 instead of 21)'],
    'a service moved to an existing product was terminated and created again' => [fn() => $createAgain(108, '18', '44'), 'Service #108 got another panel account or reseller after the run (ID 44 instead of 18)'],
    'a new service uses a copy' => [fn() => mover_insert('tblhosting', [200 => ['packageid' => $row('tblhosting', 101)['packageid'], 'server' => 1]]), 'Service #200 uses the product'],
    'a new service was created on the server' => [fn() => mover_insert('tblhosting', [201 => ['packageid' => 6, 'server' => 1]]), 'Service #201 was created on the server'],
    'an upgrade to a copy is pending' => [fn() => mover_insert('tblupgrades', [2 => ['type' => 'package', 'relid' => 101, 'newvalue' => $row('tblhosting', 104)['packageid'] . ',monthly', 'status' => 'Pending']]), 'A pending upgrade of service #101'],
    'an upgrade of a moved service to another AdminBolt product is pending' => [fn() => $upgradeTo(8), 'A pending upgrade of service #101 leads to product #8, which uses the AdminBolt module; cancel it first'],
    'an old product was deleted' => [fn() => Capsule::table('tblproducts')->where('id', 1)->delete(), 'The old product #1 was deleted'],
    'the server was switched back by hand' => [fn() => Capsule::table('tblservers')->where('id', 1)->update(['type' => 'cpanel']), 'The server was deleted or uses another module'],
] as $what => [$change, $message])
{
    [$database, , $preview] = mover_preview();
    mover_page(['step' => 'run', 'plan' => mover_fingerprint($preview)]);
    $change();
    $dump = $database->dump();
    check(str_contains((string) error_of(fn() => Mover::undo(1)), $message) && $database->dump() === $dump, "the undo is refused, and changes nothing, when $what");
}

// An AdminBolt service that was on the server before the run can get its panel account only after it.
/** Runs the move with these services added, then makes the change. */
$runWith = function (array $services, array $values, ?callable $change = null): SqliteDatabase {
    [$database] = mover_preview();
    mover_insert('tblcustomfields', [20 => ['type' => 'product', 'relid' => 6, 'fieldname' => 'hostingAccountId|Hosting Account ID'], 21 => ['type' => 'product', 'relid' => 9, 'fieldname' => 'resellerId|Reseller ID']]);
    mover_insert('tblproducts', [9 => ['type' => 'reselleraccount', 'name' => 'AdminBolt reseller', 'servertype' => 'AdminBolt']]);
    mover_insert('tblhosting', array_map(fn(array $service) => $service + ['packageid' => 6, 'server' => 1, 'domainstatus' => 'Pending'], $services));
    mover_insert('tblcustomfieldsvalues', $values);
    mover_page(['step' => 'run', 'plan' => mover_fingerprint(mover_page(MOVER_CHOICES))]);
    $change && $change();

    return $database;
};
$account = fn(int $serviceId, int $fieldId = 20) => fn() => mover_insert('tblcustomfieldsvalues', [90 => ['fieldid' => $fieldId, 'relid' => $serviceId, 'value' => '42']]);

foreach([
    'a pending service got its account' => [[90 => []], [], $account(90)],
    'a pending reseller service got its reseller' => [[90 => ['packageid' => 9]], [], $account(90, 21)],
    'a terminated service got a new account' => [[90 => ['domainstatus' => 'Terminated']], [80 => ['fieldid' => 20, 'relid' => 90, 'value' => '41']], function (): void {
        Capsule::table('tblcustomfieldsvalues')->where('id', 80)->update(['value' => '42']);
        Capsule::table('tblhosting')->where('id', 90)->update(['domainstatus' => 'Active']);
    }],
] as $what => [$services, $values, $change])
{
    $database = $runWith($services, $values, $change);
    $dump = $database->dump();
    check(str_contains((string) error_of(fn() => Mover::undo(1)), 'Service #90 got its panel account after the run') && $database->dump() === $dump, "the undo is refused, and changes nothing, when $what");
}

foreach([
    'it had its account before the run' => [[90 => ['domainstatus' => 'Active']], [80 => ['fieldid' => 20, 'relid' => 90, 'value' => '41']], null],
    'it still has no account' => [[90 => []], [], null],
    'it was terminated after it got one' => [[90 => []], [], function () use ($account): void {
        $account(90)();
        Capsule::table('tblhosting')->where('id', 90)->update(['domainstatus' => 'Terminated']);
    }],
] as $what => [$services, $values, $change])
{
    $runWith($services, $values, $change);
    check(error_of(fn() => Mover::undo(1)) === null && $row('tblservers', 1)['type'] === 'cpanel', "an AdminBolt service from before the run does not stop the undo when $what");
}

// --- Errors in the middle --------------------------------------------------

[$database, , $preview] = mover_preview();
$original = $database->dump();
$database->writes = 0;
mover_page(['step' => 'run', 'plan' => mover_fingerprint($preview)]);
$runWrites = $database->writes;
$database->writes = 0;
$after = $database->dump();
Mover::undo(1);
$undoWrites = $database->writes;
check($runWrites > 50 && $undoWrites > 20, "the run and the undo write enough to be interrupted ($runWrites, $undoWrites)");

[$database, , $preview] = mover_preview();
$session = $_SESSION;
$broken = [];

for($n = 1; $n <= $runWrites; $n++)
{
    $_SESSION = $session;
    [$database->writes, $database->failAtWrite] = [0, $n];
    $html = mover_page(['step' => 'run', 'plan' => mover_fingerprint($preview)]);

    if(!str_contains($html, 'Injected database error') || $database->dump() !== $original)
    {
        $broken[] = $n;
    }
}

check($broken === [], "an error at any of the $runWrites writes of a run leaves the database as it was" . ($broken ? ': ' . implode(', ', $broken) : ''));
[$database->writes, $database->failAtWrite] = [0, 0];
$_SESSION = $session;
mover_page(['step' => 'run', 'plan' => mover_fingerprint($preview)]);
$after = $database->dump();

for($n = 1; $n <= $undoWrites; $n++)
{
    [$database->writes, $database->failAtWrite] = [0, $n];

    if(error_of(fn() => Mover::undo(1)) !== 'Injected database error' || $database->dump() !== $after)
    {
        $broken[] = $n;
    }
}

check($broken === [], "an error at any of the $undoWrites writes of an undo leaves the database as it was" . ($broken ? ': ' . implode(', ', $broken) : ''));

// --- Changes between the preview and the confirmation ----------------------

foreach([
    'a service status' => fn() => Capsule::table('tblhosting')->where('id', 101)->update(['domainstatus' => 'Terminated']),
    'a product' => fn() => Capsule::table('tblhosting')->where('id', 101)->update(['packageid' => 2]),
    'the server' => fn() => Capsule::table('tblservers')->where('id', 1)->update(['hostname' => 'moved.example.com']),
] as $what => $change)
{
    [$database, , $preview] = mover_preview();
    $change();
    $dump = $database->dump();
    $html = mover_page(['step' => 'run', 'plan' => mover_fingerprint($preview)]);
    check(str_contains($html, 'Something changed since the preview') && str_contains($html, '<h2>Preview</h2>') && $database->dump() === $dump, "a change of $what after the preview stops the run and shows a new preview");
}

mover_preview();
$html = mover_page(['mode' => [5 => 'skip'] + MOVER_CHOICES['mode']] + MOVER_CHOICES);
check(str_contains($html, 'The upgrade path to &quot;Enterprise&quot; is not copied'), 'the preview names an upgrade path that is left out');
mover_page(['step' => 'run', 'plan' => mover_fingerprint($html)]);
check($upgrades((int) $row('tblhosting', 104)['packageid']) === [] && $upgrades(2) === [5], 'no copy can be upgraded to a product that stays on the cPanel module');

[$database] = mover_preview();
mover_insert('tblservers', [3 => ['name' => 'Three', 'type' => 'AdminBolt', 'active' => 1]]);
mover_page(['step' => 'run', 'plan' => mover_fingerprint(mover_page(MOVER_CHOICES))]);
check((int) $row('tblservers', 1)['active'] === 0 && (int) $row('tblservers', 3)['active'] === 1, 'the AdminBolt module keeps its one default server');
Mover::undo(1);
check((int) $row('tblservers', 1)['active'] === 1, 'the undo makes the server the cPanel default again');

[$database] = mover_preview();
$database->mysqlEngines = ['tblpromotions' => 'MyISAM'];
$html = mover_page(MOVER_CHOICES);
check(str_contains($html, 'do not support transactions') && str_contains($html, 'tblpromotions') && mover_fingerprint($html) === '', 'a table without transactions stops the move before the preview');

// --- The panel refuses -----------------------------------------------------

mover_database();
$_SESSION = ['adminid' => 1];
Panel::$clientFactory = fn() => new TestApi(function (string $method, string $endpoint): array {
    if(!str_starts_with($endpoint, '/api/reseller/'))
    {
        throw new ApiException('API error', 403, ['error' => AdminBolt::WRONG_KEY_TYPE_ERROR]);
    }

    return [];
});
check(str_contains(mover_page(MOVER_CONNECTION), 'This is not an administrator API key'), 'a reseller\'s key is refused');
check(str_contains(mover_page(['hostname' => 'https://x/'] + MOVER_CONNECTION), 'Enter the hostname without'), 'a URL as hostname is refused');
check(str_contains(mover_page(['apisecret' => ''] + MOVER_CONNECTION), 'Enter both'), 'a key without its secret is refused');

Panel::$clientFactory = null;
$_SESSION = $_POST = [];
unset($_SERVER['REQUEST_METHOD']);
tests_done();
