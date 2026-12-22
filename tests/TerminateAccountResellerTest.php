<?php

/**
 * TerminateAccount on reseller products, with a recording API client
 * (no WHMCS, no panel). Run: php tests/TerminateAccountResellerTest.php
 */

require_once __DIR__ . '/bootstrap.php';

use ModulesGarden\AdminBolt\Actions\TerminateAccount;
use ModulesGarden\AdminBolt\Api\ApiException;
use WHMCS\Database\Capsule;

tests_reset();

/**
 * A panel before AdminBolt 1.9.7 (no terminate endpoint) with the given
 * hosting accounts. Deleting an account in $failingIds fails, one in
 * $warningIds succeeds with a cleanup warning.
 */
$terminateApi = fn(array $accounts, array $failingIds = [], array $warningIds = []) => new TestApi(
    function(string $method, string $endpoint) use ($accounts, $failingIds, $warningIds) {
        if($method === 'GET')
        {
            return match($endpoint) {
                '/api/hosting-accounts' => $accounts,
                '/api/resellers/7' => ['id' => 7, 'username' => 'resellera'],
                '/api/hosting-accounts/21' => $accounts[3],
                default => null,
            };
        }

        if($method === 'POST' && $endpoint === '/api/resellers/7/terminate')
        {
            throw new ApiException('API error: The route api/resellers/7/terminate could not be found.', 404, ['message' => 'The route api/resellers/7/terminate could not be found.']);
        }

        if($method === 'DELETE' && preg_match('#^/api/hosting-accounts/(\d+)$#', $endpoint, $m))
        {
            $id = (int) $m[1];
            if(in_array($id, $failingIds, true))
            {
                throw new Exception('API error: Cannot delete account with reserved system username');
            }
            if(in_array($id, $warningIds, true))
            {
                return ['status' => 'warning', 'message' => 'The hosting account was deleted. Failed cleanup steps: delete_domain:9.'];
            }
            return ['status' => 'success', 'message' => 'Hosting account deleted successfully'];
        }

        return $method === 'POST' ? [] : null;
    }
);

$accounts = [
    ['id' => 11, 'username' => 'alpha', 'domain' => 'alpha.example.test', 'reseller_id' => 7],
    ['id' => 12, 'username' => 'beta', 'domain' => 'beta.example.test', 'reseller_id' => 7],
    ['id' => 13, 'username' => 'gamma', 'domain' => 'gamma.example.test', 'reseller_id' => '7'],
    ['id' => 21, 'username' => 'other', 'domain' => 'other.example.test', 'reseller_id' => 8],
    ['id' => 31, 'username' => 'admins', 'domain' => 'admins.example.test', 'reseller_id' => null],
];

$resellerParams = ['producttype' => 'reselleraccount', 'username' => 'resellera', 'customfields' => ['resellerId' => '7']];

// Legacy panel (no terminate endpoint), cases 1-6.
// 1. All accounts of the reseller are deleted, then the reseller; other accounts untouched.
$GLOBALS['moduleLog'] = [];
$api = $terminateApi($accounts);
$result = with_api(new TerminateAccount($resellerParams), $api)->execute();
check($result === 'success', 'happy path returns success');
check($api->endpoints() === [
    'GET /api/resellers/7',
    'POST /api/resellers/7/terminate',
    'GET /api/hosting-accounts',
    'DELETE /api/hosting-accounts/11',
    'DELETE /api/hosting-accounts/12',
    'DELETE /api/hosting-accounts/13',
    'DELETE /api/resellers/7',
], 'happy path calls: ' . implode(' | ', $api->endpoints()));
check(count($GLOBALS['moduleLog']) === 1 && str_contains($GLOBALS['moduleLog'][0][2], '#11, #12, #13'), 'summary in Module Log lists deleted accounts');

// 2. Failure on the second account: stop, keep the reseller, name the account.
$GLOBALS['moduleLog'] = [];
$api = $terminateApi($accounts, [12]);
$error = error_of(fn() => with_api(new TerminateAccount($resellerParams), $api)->execute());
check($error !== null, 'failure throws so WHMCS reports an error');
check($api->endpoints() === [
    'GET /api/resellers/7',
    'POST /api/resellers/7/terminate',
    'GET /api/hosting-accounts',
    'DELETE /api/hosting-accounts/11',
    'DELETE /api/hosting-accounts/12',
], 'failure stops before further deletions and the reseller: ' . implode(' | ', $api->endpoints()));
check(str_contains((string) $error, 'Hosting account #12 (beta, beta.example.test)'), 'message names the failing account: ' . $error);
check(str_contains((string) $error, 'reserved system username'), 'message carries the panel reason');
check(str_contains((string) $error, '1 of 3 accounts were deleted'), 'message says how far it got');
check(!str_contains((string) $error, '..'), 'no doubled full stop');

// 3. Retry after the cause is fixed: only the remaining accounts are listed and deleted.
$api = $terminateApi(array_values(array_filter($accounts, fn($a) => $a['id'] !== 11)));
$result = with_api(new TerminateAccount($resellerParams), $api)->execute();
check($result === 'success', 'retry succeeds');
$endpoints = $api->endpoints();
check(end($endpoints) === 'DELETE /api/resellers/7', 'retry deletes the reseller last');

// 4. Reseller without accounts: only the reseller is deleted.
$api = $terminateApi([$accounts[3]]);
with_api(new TerminateAccount($resellerParams), $api)->execute();
check($api->endpoints() === ['GET /api/resellers/7', 'POST /api/resellers/7/terminate', 'GET /api/hosting-accounts', 'DELETE /api/resellers/7'], 'reseller without accounts');

// 5. Account deleted with a cleanup warning: continue, report the warning in the Module Log.
$GLOBALS['moduleLog'] = [];
$api = $terminateApi($accounts, [], [12]);
$result = with_api(new TerminateAccount($resellerParams), $api)->execute();
check($result === 'success', 'warning does not stop termination');
check(str_contains($GLOBALS['moduleLog'][0][2] ?? '', 'unfinished cleanup steps: #12'), 'warning recorded in Module Log');

// 6. Reseller deletion refused by the panel (409): error propagates.
$api = new TestApi(function(string $method, string $endpoint) {
    if($method === 'POST')
    {
        throw new ApiException('API error (HTTP 404)', 404, null);
    }
    if($method === 'DELETE')
    {
        throw new Exception('API error: This reseller has active hosting accounts.');
    }
    return $method === 'GET' ? ['id' => 7, 'username' => 'resellera'] : [];
});
$error = error_of(fn() => with_api(new TerminateAccount($resellerParams), $api)->execute());
check($error === 'API error: This reseller has active hosting accounts.', 'reseller refusal reaches WHMCS');

// Panel 1.9.7 and newer: one call, the panel does the rest in the background.
$queuedApi = fn(array $answer, ?ApiException $refusal = null) => new TestApi(
    function(string $method, string $endpoint) use ($answer, $refusal) {
        if($method === 'GET' && $endpoint === '/api/resellers/7')
        {
            return ['id' => 7, 'username' => 'resellera'];
        }
        if($method === 'POST' && $endpoint === '/api/resellers/7/terminate')
        {
            if($refusal)
            {
                throw $refusal;
            }
            return $answer;
        }
        throw new Exception('unexpected call ' . $method . ' ' . $endpoint);
    }
);

// 8. Queued: one POST, no account deletion from WHMCS, the Module Log says it was queued.
$GLOBALS['moduleLog'] = [];
$api = $queuedApi(['id' => 7, 'termination_state' => 'queued', 'accounts_deleted' => [], 'accounts_failed' => [], 'accounts_pending' => ['alpha', 'beta']]);
$result = with_api(new TerminateAccount($resellerParams), $api)->execute();
check($result === 'success', 'queued termination returns success');
check($api->endpoints() === ['GET /api/resellers/7', 'POST /api/resellers/7/terminate'], 'queued termination calls: ' . implode(' | ', $api->endpoints()));
$logged = $GLOBALS['moduleLog'][0][2] ?? '';
check(str_starts_with($logged, 'Termination of reseller #7 queued'), 'Module Log says queued: ' . $logged);
check(str_contains($logged, 'still to delete: 2 (alpha, beta)'), 'Module Log lists the accounts still to delete: ' . $logged);

// 9. A second Terminate while the panel works: joins, still success, nothing deleted from here.
$GLOBALS['moduleLog'] = [];
$api = $queuedApi(['id' => 7, 'termination_state' => 'running', 'accounts_deleted' => ['alpha'], 'accounts_failed' => [], 'accounts_pending' => ['beta']]);
check(with_api(new TerminateAccount($resellerParams), $api)->execute() === 'success', 'joined termination returns success');
check(str_starts_with($GLOBALS['moduleLog'][0][2] ?? '', 'Termination of reseller #7 already in progress'), 'Module Log says in progress');
check(!in_array('DELETE /api/hosting-accounts/11', $api->endpoints(), true), 'no account deletion from WHMCS while the panel works');

// 10. After a failed run: the new round is queued and the Module Log names the failed account and its reason.
$GLOBALS['moduleLog'] = [];
$api = $queuedApi(['id' => 7, 'termination_state' => 'queued', 'accounts_deleted' => ['alpha'], 'accounts_failed' => [['username' => 'beta', 'reason' => 'Cannot delete account with reserved system username'], ['username' => null, 'reason' => 'This hosting plan has active hosting subscription.']], 'accounts_pending' => []]);
check(with_api(new TerminateAccount($resellerParams), $api)->execute() === 'success', 'a new round after a failure returns success');
$logged = $GLOBALS['moduleLog'][0][2] ?? '';
check(str_contains($logged, 'Not deleted in the last run, tried again now: beta: Cannot delete account with reserved system username; the reseller: This hosting plan has active hosting subscription.'), 'Module Log names the failure: ' . $logged);

// 11. A refusal of the panel (409 busy) is reported with the panel's reason; no fallback.
$api = $queuedApi([], new ApiException('API error: Another operation on this reseller is in progress. Try again in a moment.', 409, ['message' => 'Another operation on this reseller is in progress. Try again in a moment.']));
$error = error_of(fn() => with_api(new TerminateAccount($resellerParams), $api)->execute());
check($error === 'API error (HTTP 409): Another operation on this reseller is in progress. Try again in a moment.', 'busy refusal reaches WHMCS: ' . $error);
check($api->endpoints() === ['GET /api/resellers/7', 'POST /api/resellers/7/terminate'], 'no fallback on a refusal');

// 12. The reseller deleted meanwhile (404 Reseller not found): an error, no fallback.
$api = $queuedApi([], new ApiException('API error: Reseller not found', 404, ['message' => 'Reseller not found']));
$error = error_of(fn() => with_api(new TerminateAccount($resellerParams), $api)->execute());
check($error !== null && str_contains($error, 'Reseller not found'), 'reseller not found reaches WHMCS');
check($api->endpoints() === ['GET /api/resellers/7', 'POST /api/resellers/7/terminate'], 'no fallback for a missing reseller');

// 13. The API client takes the panel's 202 (accepted, done in the background) as a success.
check(\ModulesGarden\AdminBolt\Api\AdminBolt::isSuccessCode(202), '202 is a success');
check(\ModulesGarden\AdminBolt\Api\AdminBolt::isSuccessCode(200) && \ModulesGarden\AdminBolt\Api\AdminBolt::isSuccessCode(201) && \ModulesGarden\AdminBolt\Api\AdminBolt::isSuccessCode(204), '200, 201 and 204 stay successes');
check(!\ModulesGarden\AdminBolt\Api\AdminBolt::isSuccessCode(409) && !\ModulesGarden\AdminBolt\Api\AdminBolt::isSuccessCode(404) && !\ModulesGarden\AdminBolt\Api\AdminBolt::isSuccessCode(302), 'errors and redirects stay errors');

// 14. A panel that answers 405 for the terminate route (older routing) gets the old account-by-account deletion.
$api = new TestApi(function(string $method, string $endpoint) {
    if($method === 'GET')
    {
        return $endpoint === '/api/resellers/7' ? ['id' => 7, 'username' => 'resellera'] : [];
    }
    if($method === 'POST')
    {
        throw new ApiException('API error (HTTP 405)', 405, ['message' => 'The POST method is not supported for route api/resellers/7/terminate.']);
    }
    return [];
});
check(with_api(new TerminateAccount($resellerParams), $api)->execute() === 'success', '405 falls back and succeeds');
check($api->endpoints() === ['GET /api/resellers/7', 'POST /api/resellers/7/terminate', 'GET /api/hosting-accounts', 'DELETE /api/resellers/7'], '405 fallback calls: ' . implode(' | ', $api->endpoints()));

// 15. Accounts deleted with leftovers are named in the Module Log.
$GLOBALS['moduleLog'] = [];
$api = $queuedApi(['id' => 7, 'termination_state' => 'queued', 'accounts_deleted' => ['alpha'], 'accounts_deleted_with_leftovers' => [['username' => 'alpha', 'reason' => 'The hosting account was deleted. Failed cleanup steps: delete_linux_user.']], 'accounts_failed' => [], 'accounts_pending' => []]);
with_api(new TerminateAccount($resellerParams), $api)->execute();
$logged = $GLOBALS['moduleLog'][0][2] ?? '';
check(str_contains($logged, 'Accounts deleted with unfinished cleanup steps: alpha: The hosting account was deleted. Failed cleanup steps: delete_linux_user.'), 'Module Log names the leftovers: ' . $logged);

// 16. The terminate call has a short time limit of its own; other calls the client's default; and a
// client copy with another limit leaves the original as it was.
$api = $queuedApi(['id' => 7, 'termination_state' => 'queued']);
with_api(new TerminateAccount($resellerParams), $api)->execute();
check($api->timeouts === [\ModulesGarden\AdminBolt\Api\AdminBolt::TIMEOUT_SECONDS, TerminateAccount::QUEUE_TIMEOUT_SECONDS], 'time limits per call: ' . json_encode($api->timeouts));
$client = new \ModulesGarden\AdminBolt\Api\AdminBolt('https://panel.example.test', 'k', 's');
check($client->withTimeout(5)->timeoutSeconds() === 5 && $client->timeoutSeconds() === \ModulesGarden\AdminBolt\Api\AdminBolt::TIMEOUT_SECONDS, 'withTimeout() returns a copy');
check(\ModulesGarden\AdminBolt\Api\AdminBolt::TIMEOUT_SECONDS < 300 && \ModulesGarden\AdminBolt\Api\AdminBolt::CONNECT_TIMEOUT_SECONDS <= 30, 'limits stay below the usual WHMCS time limit');

// 17. Recorded, but the panel queues the job later: the Module Log says so.
$GLOBALS['moduleLog'] = [];
with_api(new TerminateAccount($resellerParams), $queuedApi(['id' => 7, 'termination_state' => 'delayed']))->execute();
check(str_starts_with($GLOBALS['moduleLog'][0][2] ?? '', 'Termination of reseller #7 recorded, its background job is queued by the panel within a few minutes'), 'delayed wording: ' . ($GLOBALS['moduleLog'][0][2] ?? ''));

// 18. Service #210 stores reseller ID 7. Who else stores it decides: the reader answers like the database,
//     with the services of the servers the module asks about.
$old = $resellerParams + ['serviceid' => 210, 'serverid' => 1, 'serverhostname' => 'panel.example.test'];
$storedBy = fn(array $services) => function(string $table, array $wheres, string $operation) use ($services) {
    if($table === 'tblservers' && $operation === 'get')
    {
        return [
            (object) ['id' => 1, 'hostname' => 'panel.example.test'],
            (object) ['id' => 2, 'hostname' => ' Panel.Example.test'],
            (object) ['id' => 3, 'hostname' => 'other-panel.example.test'],
        ];
    }
    check($table === 'tblcustomfieldsvalues' && $operation === 'get', "unexpected read: $operation $table");
    check($wheres['tblcustomfields.type'] === 'product' && $wheres['tblcustomfields.fieldname'] === 'resellerId|%', 'only the Reseller ID field is read: ' . json_encode($wheres));

    return array_map(fn(array $row) => (object) $row, array_values(array_filter($services, fn(array $row) => in_array($row['server'], $wheres['tblhosting.server'][1]))));
};
$service = fn(array $row = []) => $row + ['id' => 201, 'server' => 1, 'domainstatus' => 'Active', 'value' => '7'];
$self = $service(['id' => 210, 'domainstatus' => 'Cancelled']);
$panels = [
    'new panel' => fn() => $queuedApi(['id' => 7, 'termination_state' => 'queued']),
    'panel without the terminate endpoint' => fn() => $terminateApi($accounts),
];

// 18a. Another service that is not terminated stores the ID on the same panel: refused by name, only the reseller is read.
$using = [
    'Active' => [],
    'Suspended' => ['domainstatus' => 'Suspended'],
    'Pending' => ['domainstatus' => 'Pending'],
    'Cancelled' => ['domainstatus' => 'Cancelled'],
    'a second server entry with the same hostname' => ['server' => 2],
    'a value with spaces' => ['value' => ' 7 '],
];
foreach($using as $label => $row)
{
    foreach($panels as $panel => $makeApi)
    {
        Capsule::reset();
        Capsule::$reader = $storedBy([$self, $service($row)]);
        $api = $makeApi();
        $error = (string) error_of(fn() => with_api(new TerminateAccount($old), $api)->execute());
        check(str_contains($error, 'service #201 (' . ($row['domainstatus'] ?? 'Active') . ')') && str_contains($error, 'reseller ID 7') && str_contains($error, 'Nothing was changed'), "$panel, reseller used by: $label: $error");
        check($api->endpoints() === ['GET /api/resellers/7'] && Capsule::$writes === [], "$panel, only the reseller is read, used by: $label: " . json_encode($api->endpoints()));
    }
}

// 18b. Nobody else uses the reseller: terminated as before.
$free = [
    'no other service' => [],
    'a terminated service' => [$service(['domainstatus' => 'Terminated'])],
    'the same ID on another panel' => [$service(['server' => 3])],
    'another ID on the same panel' => [$service(['value' => '77']), $service(['id' => 202, 'value' => ''])],
];
foreach($free as $label => $services)
{
    Capsule::reset();
    Capsule::$reader = $storedBy([$self, ...$services]);
    $api = $panels['new panel']();
    $result = null;
    $error = error_of(function() use ($old, $api, &$result) { $result = with_api(new TerminateAccount($old), $api)->execute(); });
    check($result === 'success' && $api->endpoints() === ['GET /api/resellers/7', 'POST /api/resellers/7/terminate'], "terminated with $label: $error " . json_encode($api->endpoints()));
}

// 18c. The check itself fails: nothing is terminated.
Capsule::reset();
Capsule::$reader = function(string $table) {
    throw new Exception('database gone');
};
$api = $panels['new panel']();
$error = error_of(fn() => with_api(new TerminateAccount($old), $api)->execute());
check($error === 'database gone' && $api->endpoints() === ['GET /api/resellers/7'], 'an unreadable database stops the command: ' . $error);
Capsule::reset();

// 7. Shared product: unchanged single account deletion.
$api = $terminateApi($accounts);
$result = with_api(new TerminateAccount(['producttype' => 'hostingaccount', 'username' => 'other', 'customfields' => ['hostingAccountId' => '21']]), $api)->execute();
check($result === 'success' && $api->endpoints() === ['GET /api/hosting-accounts/21', 'DELETE /api/hosting-accounts/21'], 'shared product: username checked, then deleted');

tests_done();
