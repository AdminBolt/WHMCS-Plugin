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
 * Reseller 7 and the panel's update rules: the client's e-mail belongs to
 * another reseller, so sending it is refused. With $requiresIdentity the panel
 * also refuses an update without name, username and e-mail.
 */
$panel = function(array &$reseller, bool $requiresIdentity) {
    return new TestApi(function(string $method, string $endpoint, ?array $content) use (&$reseller, $requiresIdentity) {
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

        if(($content['email'] ?? '') === 'client@example.test')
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

// 1. A current panel gets the password alone.
$reseller = PANEL_RESELLER + ['password' => 'old-secret'];
$api = $panel($reseller, false);
$result = with_api(new ChangePassword($params), $api)->execute();
check($result === 'success', 'password change succeeds');
check($api->calls === [['GET /api/resellers/7', null], ['PUT /api/resellers/7', ['password' => 'new-secret']]], 'only the password is sent: ' . json_encode($api->calls));
check($reseller === PANEL_RESELLER + ['password' => 'new-secret'], 'only the password changed: ' . json_encode($reseller));

// 2. A panel that requires the other fields gets its own values back.
$reseller = PANEL_RESELLER + ['password' => 'old-secret'];
$api = $panel($reseller, true);
$result = with_api(new ChangePassword($params), $api)->execute();
check($result === 'success', 'password change succeeds on a panel that requires the fields');
check($api->endpoints() === ['GET /api/resellers/7', 'PUT /api/resellers/7', 'PUT /api/resellers/7'], 'sent again after the refusal: ' . json_encode($api->endpoints()));
check(($api->calls[2][1] ?? null) === PANEL_RESELLER + ['password' => 'new-secret'], 'the values are the panel\'s: ' . json_encode($api->calls[2][1] ?? null));
check($reseller === PANEL_RESELLER + ['password' => 'new-secret'], 'only the password changed on that panel: ' . json_encode($reseller));

// 3. Any other refusal fails with the panel's reason and is not sent again.
$reseller = PANEL_RESELLER + ['password' => 'old-secret'];
$api = $panel($reseller, false);
$error = error_of(fn() => with_api(new ChangePassword(array_replace($params, ['password' => 'short'])), $api)->execute());
check($error === 'API error: The password field must be at least 6 characters.', 'refused password: ' . var_export($error, true));
check(count($api->calls) === 2 && $reseller === PANEL_RESELLER + ['password' => 'old-secret'], 'one update, nothing changed: ' . json_encode($api->calls));

tests_done();
