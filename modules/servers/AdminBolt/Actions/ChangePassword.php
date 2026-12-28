<?php

namespace ModulesGarden\AdminBolt\Actions;

use ModulesGarden\AdminBolt\Api\ApiException;

class ChangePassword extends AbstractAction
{
    public function resellerExecute(): string
    {
        $resellerId = $this->getVerifiedResellerId();

        $api = $this->getApiInstance();
        $endpoint = '/api/resellers/' . $resellerId;
        $password = ['password' => $this->params['password']];
        $identityFields = array_flip(['name', 'username', 'email']);

        try
        {
            $api->put($endpoint, $password);
        }
        catch(ApiException $e)
        {
            // Only a panel that requires these fields on update reports one that was not sent.
            if($e->getHttpCode() !== 422 || !array_intersect_key((array) ($e->getResponseBody()['errors'] ?? []), $identityFields))
            {
                throw $e;
            }

            // It gets the panel's own values: the WHMCS client's would overwrite them.
            $api->put($endpoint, array_intersect_key($this->verifiedReseller, $identityFields) + $password);
        }

        return 'success';
    }

    public function sharedExecute(): string
    {
        $hostingAccountId = $this->getVerifiedHostingAccountId();

        $api = $this->getApiInstance();
        $api->post('/api/hosting-accounts/' . $hostingAccountId . '/change-password', [
            'password' => $this->params['password']
        ]);

        return 'success';
    }
}