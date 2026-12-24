<?php

/**
 * Shared hosting: an empty Hosting Account ID is recovered only from the one
 * panel account with the service's domain and username. Scenario: Create for "shopb"
 * failed (username taken by another customer's "shopb"), so the service has
 * no ID; no command may touch the other customer's account. A match that another
 * service on the same panel already uses is refused. Every command that acts on
 * the account also checks the account's username.
 * Run: php tests/SharedAccountLookupTest.php
 */

require_once __DIR__ . '/bootstrap.php';

use ModulesGarden\AdminBolt\Actions\ChangePackage;
use ModulesGarden\AdminBolt\Actions\ChangePassword;
use ModulesGarden\AdminBolt\Actions\ServiceSingleSignOn;
use ModulesGarden\AdminBolt\Actions\SuspendAccount;
use ModulesGarden\AdminBolt\Actions\TerminateAccount;
use ModulesGarden\AdminBolt\Actions\UnsuspendAccount;
use WHMCS\Database\Capsule;

tests_reset();

$otherCustomer = ['id' => 33, 'username' => 'shopb', 'domain' => 'other-shop.example.test', 'reseller_id' => 8, 'hosting_plan_id' => 2];
$panel = fn(array $accounts) => new TestApi(function(string $method, string $endpoint) use ($accounts) {
    if($method === 'GET' && $endpoint === '/api/hosting-accounts')
    {
        return $accounts;
    }
    if($method === 'GET' && preg_match('#^/api/hosting-accounts/(\d+)$#', $endpoint, $m))
    {
        foreach($accounts as $account)
        {
            if($account['id'] === (int) $m[1])
            {
                return $account;
            }
        }
        return null;
    }
    if($method === 'GET' && $endpoint === '/api/hosting-plans')
    {
        return [['id' => 2, 'name' => 'Basic']];
    }
    return ['sso_url' => 'https://panel.example.test/sso/x'];
});

$service = [
    'producttype' => 'hostingaccount',
    'serviceid' => 52,
    'packageid' => 3,
    'domain' => 'shop-b.example.test',
    'username' => 'shopb',
    'password' => 'Secret-123',
    'configoption1' => 'name:Basic',
    'configoption2' => '',
    'customfields' => ['hostingAccountId' => ''],
];
$fieldExists = fn(string $table, array $wheres, string $operation) => $table === 'tblcustomfields' && $operation === 'first' ? (object) ['id' => 88] : null;

$commands = [
    'Terminate' => TerminateAccount::class,
    'Suspend' => SuspendAccount::class,
    'Unsuspend' => UnsuspendAccount::class,
    'ChangePackage' => ChangePackage::class,
    'ChangePassword' => ChangePassword::class,
    'SSO' => ServiceSingleSignOn::class,
];

// 1. Only another customer's account has the username: every command fails, reads the list only, saves nothing.
foreach($commands as $name => $class)
{
    Capsule::reset();
    Capsule::$reader = $fieldExists;
    $api = $panel([$otherCustomer]);
    $error = (string) error_of(fn() => with_api(new $class($service), $api)->execute());
    check(str_contains($error, "no panel account has the domain 'shop-b.example.test' and the username 'shopb'") && str_contains($error, 'nothing was changed'), "$name fails clearly: $error");
    check($api->endpoints() === ['GET /api/hosting-accounts'], "$name does not touch the other account: " . json_encode($api->endpoints()));
    check(Capsule::$writes === [], "$name saves no ID");
}

// 2. Domain matches but the username does not: no recovery.
Capsule::reset();
Capsule::$reader = $fieldExists;
$api = $panel([['id' => 34, 'username' => 'someoneelse', 'domain' => 'shop-b.example.test']]);
$error = (string) error_of(fn() => with_api(new SuspendAccount($service), $api)->execute());
check(str_contains($error, 'no panel account') && $api->endpoints() === ['GET /api/hosting-accounts'] && Capsule::$writes === [], 'domain alone is not enough');

// 3. Two accounts match: no recovery.
Capsule::reset();
Capsule::$reader = $fieldExists;
$api = $panel([['id' => 35, 'username' => 'shopb', 'domain' => 'shop-b.example.test'], ['id' => 36, 'username' => 'SHOPB', 'domain' => 'Shop-B.example.test']]);
$error = (string) error_of(fn() => with_api(new SuspendAccount($service), $api)->execute());
check(str_contains($error, 'more than one panel account') && $api->endpoints() === ['GET /api/hosting-accounts'] && Capsule::$writes === [], 'several matches: refused: ' . $error);

// 4. Exactly one account matches domain and username (case-insensitive): ID recovered, saved and used.
Capsule::reset();
Capsule::$reader = $fieldExists;
$api = $panel([$otherCustomer, ['id' => 37, 'username' => 'ShopB', 'domain' => 'SHOP-B.example.test']]);
$result = with_api(new SuspendAccount($service), $api)->execute();
check($result === 'success' && $api->endpoints() === ['GET /api/hosting-accounts', 'GET /api/hosting-accounts/37', 'POST /api/hosting-accounts/37/suspend'], 'single match recovered and used: ' . json_encode($api->endpoints()));
check(Capsule::$writes === [['insert', 'tblcustomfieldsvalues', [], ['fieldid' => 88, 'relid' => 52, 'value' => '37']]], 'recovered ID saved: ' . json_encode(Capsule::$writes));

// 5. No domain or no username: no lookup at all.
Capsule::reset();
$api = $panel([$otherCustomer]);
$error = (string) error_of(fn() => with_api(new SuspendAccount(array_replace($service, ['domain' => ''])), $api)->execute());
check(str_contains($error, 'no domain and username') && $api->calls === [], 'no domain: no panel call');

// 6. Stored ID of another customer's account (33 typed instead of 23): every command that acts on the
//    account refuses after reading it, so nothing is sent (no login link, no password change).
foreach($commands as $name => $class)
{
    $api = $panel([$otherCustomer]);
    $error = (string) error_of(fn() => with_api(new $class(array_replace($service, ['username' => 'shopc', 'customfields' => ['hostingAccountId' => '33']])), $api)->execute());
    check(str_contains($error, 'Hosting account ID 33 belongs to the panel account "shopb"') && str_contains($error, '"shopc"') && str_contains($error, 'Nothing was changed'), "$name refuses another account: $error");
    check($api->endpoints() === ['GET /api/hosting-accounts/33'], "$name only reads the account");
}

// 7. Stored ID of the service's own account: commands work as before.
$own = array_replace($service, ['customfields' => ['hostingAccountId' => '33']]);
$expected = [
    'Terminate' => ['GET /api/hosting-accounts/33', 'DELETE /api/hosting-accounts/33'],
    'Suspend' => ['GET /api/hosting-accounts/33', 'POST /api/hosting-accounts/33/suspend'],
    'Unsuspend' => ['GET /api/hosting-accounts/33', 'POST /api/hosting-accounts/33/unsuspend'],
    'ChangePackage' => ['GET /api/hosting-accounts/33', 'PUT /api/hosting-accounts/33', 'GET /api/hosting-accounts/33', 'GET /api/hosting-plans'],
    'ChangePassword' => ['GET /api/hosting-accounts/33', 'POST /api/hosting-accounts/33/change-password'],
    'SSO' => ['GET /api/hosting-accounts/33', 'POST /api/hosting-accounts/33/generate-sso-token'],
];
foreach($commands as $name => $class)
{
    $api = $panel([$otherCustomer]);
    $result = with_api(new $class($own), $api)->execute();
    check(($result === 'success' || ($result['success'] ?? false) === true) && $api->endpoints() === $expected[$name], "$name with the stored ID: " . json_encode($api->endpoints()));
}

// 8. Service #110 has no ID, and its domain and username match panel account 11. Who else stores that ID decides:
//    the reader answers like the database, with the services of the servers the module asks about.
$old = array_replace($service, ['serviceid' => 110, 'domain' => 'a.com', 'username' => 'aaa', 'serverid' => 1, 'serverhostname' => 'panel.example.test']);
$account = ['id' => 11, 'username' => 'aaa', 'domain' => 'a.com', 'hosting_plan_id' => 2];
$database = fn(array $services) => function(string $table, array $wheres, string $operation) use ($services, $fieldExists) {
    if($table === 'tblservers' && $operation === 'get')
    {
        return [
            (object) ['id' => 1, 'hostname' => 'panel.example.test'],
            (object) ['id' => 2, 'hostname' => ' Panel.Example.test'],
            (object) ['id' => 3, 'hostname' => 'other-panel.example.test'],
        ];
    }
    if($table === 'tblcustomfieldsvalues' && $operation === 'get')
    {
        check($wheres['tblcustomfields.type'] === 'product' && $wheres['tblcustomfields.fieldname'] === 'hostingAccountId|%', 'only the Hosting Account ID field is read: ' . json_encode($wheres));

        // Unless a case says otherwise, the ID is in the field of the service's current product.
        return array_map(fn(array $row) => (object) ($row + ['packageid' => 3, 'productid' => 3, 'username' => 'moved']), array_values(array_filter($services, fn(array $row) => in_array($row['server'], $wheres['tblhosting.server'][1]))));
    }
    return $fieldExists($table, $wheres, $operation);
};
$stored = fn(array $row = []) => $row + ['id' => 101, 'server' => 1, 'domainstatus' => 'Active', 'value' => '11'];

// 8a. The live service #101 stores ID 11: every command on #110, Terminate too, names #101, reads the list only and saves nothing.
foreach($commands as $name => $class)
{
    Capsule::reset();
    Capsule::$reader = $database([$stored()]);
    $api = $panel([$account]);
    $error = (string) error_of(fn() => with_api(new $class($old), $api)->execute());
    check(str_contains($error, 'service #101 ') && str_contains($error, 'hosting account ID 11') && str_contains($error, 'Nothing was changed'), "$name names the service that uses the account: $error");
    check($api->endpoints() === ['GET /api/hosting-accounts'], "$name does not touch the live account: " . json_encode($api->endpoints()));
    check(Capsule::$writes === [], "$name saves no ID of a used account");
}

// 8b. Every status but Terminated counts, and so do another server entry of the same panel and a value typed with spaces.
$using = [
    'Suspended' => ['domainstatus' => 'Suspended'],
    'Pending' => ['domainstatus' => 'Pending'],
    'Cancelled' => ['domainstatus' => 'Cancelled'],
    'Fraud' => ['domainstatus' => 'Fraud'],
    'Completed' => ['domainstatus' => 'Completed'],
    'a second server entry with the same hostname' => ['server' => 2],
    'a value with spaces' => ['value' => ' 11 '],
];
foreach($using as $label => $row)
{
    Capsule::reset();
    Capsule::$reader = $database([$stored($row)]);
    $api = $panel([$account]);
    $error = (string) error_of(fn() => with_api(new TerminateAccount($old), $api)->execute());
    check(str_contains($error, 'service #101 ') && $api->endpoints() === ['GET /api/hosting-accounts'] && Capsule::$writes === [], "refused, account used by: $label: $error");
}

// 8c. Nobody else uses the account: recovered, saved and used as before. #101 has account 42 now.
$newAccount = ['id' => 42, 'username' => 'Moved', 'domain' => 'moved.example.test'];
$free = [
    'no other service' => [],
    'a terminated service' => [$stored(['domainstatus' => 'Terminated'])],
    'the same ID on another panel' => [$stored(['server' => 3])],
    'another ID on the same panel' => [$stored(['value' => '111']), $stored(['id' => 102, 'value' => ''])],
    'the service itself' => [$stored(['id' => 110])],
    'an obsolete ID of a previous product' => [$stored(['packageid' => 4]), $stored(['packageid' => 4, 'productid' => 4, 'value' => '42'])],
    'an obsolete ID of a previous product, read last' => [$stored(['packageid' => 4, 'productid' => 4, 'value' => '42']), $stored(['packageid' => 4])],
];
foreach($free as $label => $services)
{
    Capsule::reset();
    Capsule::$reader = $database($services);
    $api = $panel([$account, $newAccount]);
    $error = error_of(fn() => with_api(new TerminateAccount($old), $api)->execute());
    check($error === null && $api->endpoints() === ['GET /api/hosting-accounts', 'GET /api/hosting-accounts/11', 'DELETE /api/hosting-accounts/11'], "recovered and used with $label: $error " . json_encode($api->endpoints()));
    check(Capsule::$writes === [['insert', 'tblcustomfieldsvalues', [], ['fieldid' => 88, 'relid' => 110, 'value' => '11']]], "recovered ID saved with $label: " . json_encode(Capsule::$writes));
}

// 8d. After a product change, the ID in the previous product's field still counts until the current product's
//     field has the ID of an account that is the service's own: one on the panel with the service's username.
$both = fn(string $current, array $row = []) => [$stored($row + ['packageid' => 4]), $stored($row + ['packageid' => 4, 'productid' => 4, 'value' => $current])];
$moved = [
    'the current ID is of a deleted account' => $both('99'),
    'the current ID is of another customer\'s account' => $both('42', ['username' => 'aaa']),
    'the service has no username' => $both('42', ['username' => '']),
    'the current ID is of an account without a username' => $both('43', ['username' => '']),
    'the current value is not an ID' => $both('x'),
    'no field value for the current product' => [$stored(['packageid' => 4])],
    'an empty value for the current product' => [$stored(['packageid' => 4]), $stored(['packageid' => 4, 'productid' => 4, 'value' => ''])],
    'a current ID on another service only' => [$stored(['packageid' => 4]), $stored(['id' => 102, 'value' => '42'])],
    'the same ID in both fields' => [$stored(['packageid' => 4]), $stored(['packageid' => 4, 'productid' => 4])],
    'the ID in the current field, another in the previous one' => [$stored(['packageid' => 4, 'value' => '42']), $stored(['packageid' => 4, 'productid' => 4])],
];
foreach($moved as $label => $services)
{
    Capsule::reset();
    Capsule::$reader = $database($services);
    $api = $panel([$account, $newAccount, ['id' => 43, 'username' => '']]);
    $error = (string) error_of(fn() => with_api(new TerminateAccount($old), $api)->execute());
    check(str_contains($error, 'service #101 ') && $api->endpoints() === ['GET /api/hosting-accounts'] && Capsule::$writes === [], "refused after a product change, $label: $error");
}

// 8e. The check itself fails: nothing is saved or sent.
Capsule::reset();
Capsule::$reader = function(string $table) {
    throw new Exception('database gone');
};
$api = $panel([$account]);
$error = error_of(fn() => with_api(new TerminateAccount($old), $api)->execute());
check($error === 'database gone' && $api->endpoints() === ['GET /api/hosting-accounts'] && Capsule::$writes === [], 'an unreadable database stops the command: ' . $error);

tests_done();
