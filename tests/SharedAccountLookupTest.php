<?php

/**
 * Shared hosting: an empty Hosting Account ID is recovered only from the one
 * panel account with the service's domain and username. Scenario: Create for "shopb"
 * failed (username taken by another customer's "shopb"), so the service has
 * no ID; no command may touch the other customer's account. A match that another
 * service on the same panel already uses, or can own, is refused. Every command
 * that acts on the account also checks the account's username, and Terminate
 * also checks a stored ID against the other services.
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

        return array_map(fn(array $row) => (object) $row, array_values(array_filter($services, fn(array $row) => in_array($row['server'], $wheres['tblhosting.server'][1]))));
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

// 8c. Nobody else uses the account: recovered, saved and used as before.
$free = [
    'no other service' => [],
    'a terminated service' => [$stored(['domainstatus' => 'Terminated'])],
    'the same ID on another panel' => [$stored(['server' => 3])],
    'another ID on the same panel' => [$stored(['value' => '111']), $stored(['id' => 102, 'value' => ''])],
    'the service itself' => [$stored(['id' => 110])],
];
foreach($free as $label => $services)
{
    Capsule::reset();
    Capsule::$reader = $database($services);
    $api = $panel([$account]);
    $error = error_of(fn() => with_api(new TerminateAccount($old), $api)->execute());
    check($error === null && $api->endpoints() === ['GET /api/hosting-accounts', 'GET /api/hosting-accounts/11', 'DELETE /api/hosting-accounts/11'], "recovered and used with $label: $error " . json_encode($api->endpoints()));
    check(Capsule::$writes === [['insert', 'tblcustomfieldsvalues', [], ['fieldid' => 88, 'relid' => 110, 'value' => '11']]], "recovered ID saved with $label: " . json_encode(Capsule::$writes));
}

// 8d. The check itself fails: nothing is saved or sent.
Capsule::reset();
Capsule::$reader = function(string $table) {
    throw new Exception('database gone');
};
$api = $panel([$account]);
$error = error_of(fn() => with_api(new TerminateAccount($old), $api)->execute());
check($error === 'database gone' && $api->endpoints() === ['GET /api/hosting-accounts'] && Capsule::$writes === [], 'an unreadable database stops the command: ' . $error);

// 9. The services themselves, stored ID or not: the reader answers with those of the servers and statuses the module asks about.
$whmcs = fn(array $services) => function(string $table, array $wheres, string $operation) use ($services, $database) {
    if($table === 'tblhosting' && $operation === 'get')
    {
        return array_map(fn(array $row) => (object) $row, array_values(array_filter(
            $services,
            fn(array $row) => in_array($row['server'], $wheres['server'][1]) && in_array($row['domainstatus'], $wheres['domainstatus'][1])
        )));
    }
    return $database($services)($table, $wheres, $operation);
};
$other = fn(array $row = []) => $row + ['id' => 101, 'server' => 1, 'domainstatus' => 'Active', 'domain' => 'a.com', 'username' => 'aaa', 'value' => ''];
$self = fn(array $row = []) => $other($row + ['id' => 110, 'domainstatus' => 'Cancelled']);

// 9a. Neither service has an ID and #101 is live: every command on #110 names #101, reads the list only and saves nothing.
foreach($commands as $name => $class)
{
    Capsule::reset();
    Capsule::$reader = $whmcs([$other(), $self()]);
    $api = $panel([$account]);
    $error = (string) error_of(fn() => with_api(new $class($old), $api)->execute());
    check(str_contains($error, 'service #101 (Active) has the same domain and username') && str_contains($error, 'Nothing was changed'), "$name names the live service without an ID: $error");
    check($api->endpoints() === ['GET /api/hosting-accounts'], "$name does not touch the account of a live service without an ID: " . json_encode($api->endpoints()));
    check(Capsule::$writes === [], "$name saves no ID a live service can own");
}

$live = [
    'Suspended' => ['domainstatus' => 'Suspended'],
    'a second server entry with the same hostname' => ['server' => 2],
    'other letter case and spaces' => ['domain' => ' A.com ', 'username' => 'AAA '],
];
foreach($live as $label => $row)
{
    Capsule::reset();
    Capsule::$reader = $whmcs([$other($row), $self()]);
    $api = $panel([$account]);
    $error = (string) error_of(fn() => with_api(new TerminateAccount($old), $api)->execute());
    check(str_contains($error, 'service #101 ') && $api->endpoints() === ['GET /api/hosting-accounts'] && Capsule::$writes === [], "refused, live service without an ID: $label: $error");
}

// 9b. The live service without an ID is still recovered when no other live service has its domain and username.
$notLive = [
    'Cancelled' => ['domainstatus' => 'Cancelled'],
    'Terminated' => ['domainstatus' => 'Terminated'],
    'live on another panel' => ['server' => 3],
    'live with another username' => ['username' => 'bbb'],
    'live with another domain' => ['domain' => 'b.com'],
];
foreach($notLive as $label => $row)
{
    Capsule::reset();
    Capsule::$reader = $whmcs([$other($row), $self(['domainstatus' => 'Active'])]);
    $api = $panel([$account]);
    $error = error_of(fn() => with_api(new SuspendAccount($old), $api)->execute());
    check($error === null && $api->endpoints() === ['GET /api/hosting-accounts', 'GET /api/hosting-accounts/11', 'POST /api/hosting-accounts/11/suspend'], "live service recovered, the other one is $label: $error " . json_encode($api->endpoints()));
    check(Capsule::$writes === [['insert', 'tblcustomfieldsvalues', [], ['fieldid' => 88, 'relid' => 110, 'value' => '11']]], "recovered ID saved, the other one is $label: " . json_encode(Capsule::$writes));
}

// 9c. #110 stores ID 11 and so does another service that is not terminated, or a live one without an ID has
//     its domain and username: Terminate names it and only reads the account.
$linked = array_replace($old, ['customfields' => ['hostingAccountId' => '11']]);
$shared = [
    'stored on an Active service' => ['value' => '11', 'domain' => 'moved.example.test'],
    'stored on a Cancelled service' => ['value' => '11', 'domainstatus' => 'Cancelled'],
    'live service without an ID' => [],
];
foreach($shared as $label => $row)
{
    Capsule::reset();
    Capsule::$reader = $whmcs([$other($row), $self(['value' => '11'])]);
    $api = $panel([$account]);
    $error = (string) error_of(fn() => with_api(new TerminateAccount($linked), $api)->execute());
    check(str_contains($error, 'service #101 ') && str_contains($error, 'hosting account ID 11') && str_contains($error, 'Nothing was changed'), "Terminate with a stored ID, $label: $error");
    check($api->endpoints() === ['GET /api/hosting-accounts/11'] && Capsule::$writes === [], "Terminate with a stored ID only reads, $label: " . json_encode($api->endpoints()));
}

// 9d. Nobody else can own the stored account: Terminate works as before.
$notShared = [
    'stored on a terminated service' => ['value' => '11', 'domainstatus' => 'Terminated'],
    'stored on another panel' => ['value' => '11', 'server' => 3],
    'a cancelled service without an ID' => ['domainstatus' => 'Cancelled'],
];
foreach($notShared as $label => $row)
{
    Capsule::reset();
    Capsule::$reader = $whmcs([$other($row), $self(['value' => '11'])]);
    $api = $panel([$account]);
    $error = error_of(fn() => with_api(new TerminateAccount($linked), $api)->execute());
    check($error === null && $api->endpoints() === ['GET /api/hosting-accounts/11', 'DELETE /api/hosting-accounts/11'], "Terminate with a stored ID, $label: $error " . json_encode($api->endpoints()));
}

tests_done();
