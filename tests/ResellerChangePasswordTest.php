<?php

/**
 * Change Password on a reseller service changes only the password: the name,
 * username and e-mail the reseller has in the panel stay, whatever the WHMCS
 * client's are. Run: php tests/ResellerChangePasswordTest.php
 */

require_once __DIR__ . '/bootstrap.php';

use ModulesGarden\AdminBolt\Actions\ChangePassword;
use ModulesGarden\AdminBolt\Api\ApiException;

tests_reset();

const PANEL_RESELLER = ['name' => 'Panel Name', 'username' => 'resellera', 'email' => 'panel@example.test'];

$params = [
    'producttype' => 'reselleraccount',
    'serviceid' => 51,
    'username' => 'ResellerA',
    'password' => 'new-secret',
    'clientsdetails' => ['fullname' => 'Client Name', 'email' => 'client@example.test'],
    'customfields' => ['resellerId' => '7'],
];

/*
 * Reseller 7 behind the panel's update rules. With $clientEmailTaken another
 * reseller holds the client's e-mail; with $requiresIdentity the panel refuses
 * an update without name, username and e-mail.
 */
$panel = function(array &$reseller, bool $requiresIdentity, bool $clientEmailTaken) {
    return new TestApi(function(string $method, string $endpoint, ?array $content) use (&$reseller, $requiresIdentity, $clientEmailTaken) {
        if($method === 'GET')
        {
            return ['id' => 7] + array_diff_key($reseller, ['password' => true]);
        }

        $errors = [];

        foreach($requiresIdentity ? ['name', 'username', 'email'] : [] as $field)
        {
            if(($content[$field] ?? '') === '')
            {
                $errors[$field] = ["The $field field is required."];
            }
        }

        if($clientEmailTaken && ($content['email'] ?? '') === 'client@example.test')
        {
            $errors['email'] = ['The email has already been taken.'];
        }

        if(strlen((string) ($content['password'] ?? '')) < 6)
        {
            $errors['password'] = ['The password field must be at least 6 characters.'];
        }

        if($errors)
        {
            $first = reset($errors)[0];
            throw new ApiException('API error: ' . $first, 422, ['message' => $first, 'errors' => $errors]);
        }

        $reseller = array_replace($reseller, $content);

        return $reseller;
    });
};

foreach(['client e-mail free' => false, 'client e-mail taken' => true] as $case => $clientEmailTaken)
{
    // 1. A current panel gets the password alone.
    $reseller = PANEL_RESELLER + ['password' => 'old-secret'];
    $api = $panel($reseller, false, $clientEmailTaken);
    $error = error_of(fn() => check(with_api(new ChangePassword($params), $api)->execute() === 'success', "$case: password change succeeds"));
    check($error === null, "$case: not refused: " . var_export($error, true));
    check($api->calls === [['GET /api/resellers/7', null], ['PUT /api/resellers/7', ['password' => 'new-secret']]], "$case: only the password is sent: " . json_encode($api->calls));
    check($reseller === PANEL_RESELLER + ['password' => 'new-secret'], "$case: only the password changed: " . json_encode($reseller));

    // 2. A panel that requires the other fields gets its own values back.
    $reseller = PANEL_RESELLER + ['password' => 'old-secret'];
    $api = $panel($reseller, true, $clientEmailTaken);
    $error = error_of(fn() => check(with_api(new ChangePassword($params), $api)->execute() === 'success', "$case, fields required: password change succeeds"));
    check($error === null, "$case, fields required: not refused: " . var_export($error, true));
    check($api->endpoints() === ['GET /api/resellers/7', 'PUT /api/resellers/7', 'PUT /api/resellers/7'], "$case, fields required: sent again after the refusal: " . json_encode($api->endpoints()));
    check(($api->calls[2][1] ?? null) === PANEL_RESELLER + ['password' => 'new-secret'], "$case, fields required: the values are the panel's: " . json_encode($api->calls[2][1] ?? null));
    check($reseller === PANEL_RESELLER + ['password' => 'new-secret'], "$case, fields required: only the password changed: " . json_encode($reseller));
}

// 3. Any other refusal fails with the panel's reason and is not sent again.
$reseller = PANEL_RESELLER + ['password' => 'old-secret'];
$api = $panel($reseller, false, true);
$error = error_of(fn() => with_api(new ChangePassword(array_replace($params, ['password' => 'short'])), $api)->execute());
check($error === 'API error: The password field must be at least 6 characters.', 'refused password: ' . var_export($error, true));
check(count($api->calls) === 2 && $reseller === PANEL_RESELLER + ['password' => 'old-secret'], 'one update, nothing changed: ' . json_encode($api->calls));

tests_done();
