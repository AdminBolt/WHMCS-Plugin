<?php

namespace ModulesGarden\AdminBolt\Actions;

use Exception;
use ModulesGarden\AdminBolt\Helpers\ModuleLog;
use WHMCS\Database\Capsule;
use Carbon\Carbon;

class UsageUpdate extends AbstractAction
{
    public function execute(): string
    {
        $services = Capsule::table('tblhosting')
            ->join('tblproducts', 'tblhosting.packageid', '=', 'tblproducts.id')
            ->where('tblproducts.type', '!=', 'reselleraccount')
            ->where('tblproducts.servertype', '=', 'AdminBolt')
            ->where('tblhosting.server', '=', $this->params['serverid'])
            // Only services that have a panel account; Pending, Terminated,
            // Cancelled and Fraud services have none to ask about.
            ->whereIn('tblhosting.domainstatus', ['Active', 'Suspended'])
            ->get([
                'tblhosting.id'
            ]);

        foreach($services as $service)
        {
            try
            {
                $this->updateService($service->id);
            }
            catch(\Throwable $e)
            {
                ModuleLog::call('UsageUpdate', 'Service ID: ' . $service->id, $e->getMessage());
            }
        }

        return 'success';
    }

    protected function updateService(int $serviceId): void
    {
        $hostingAccountId = $this->getStoredHostingAccountId($serviceId);

        if(!$hostingAccountId)
        {
            return;
        }

        $api = $this->getApiInstance();
        $result = $api->get('/api/hosting-accounts/' . $hostingAccountId . '/usage-details');

        Capsule::table('tblhosting')
            ->where('id', '=', $serviceId)
            ->update([
                'diskusage' => $result['usageDetails']['diskUsage'],
                'disklimit' => $result['usageDetails']['totalDiskUsage'],
                'bwusage' => $result['usageDetails']['bandwidth'],
                'bwlimit' => $result['usageDetails']['totalBandwidth'],
                'lastupdate' => Carbon::now()
            ]);
    }

    protected function getStoredHostingAccountId(int $serviceId): ?int
    {
        $storedIds = Capsule::table('tblcustomfieldsvalues')
            ->join('tblcustomfields', 'tblcustomfieldsvalues.fieldid', '=', 'tblcustomfields.id')
            ->join('tblhosting', 'tblcustomfieldsvalues.relid', '=', 'tblhosting.id')
            ->where('tblcustomfields.type', '=', 'product')
            ->where('tblcustomfields.fieldname', 'LIKE', 'hostingAccountId|%')
            ->where('tblcustomfieldsvalues.relid', '=', $serviceId)
            ->get(['tblhosting.id', 'tblhosting.packageid', 'tblcustomfields.relid as productid', 'tblcustomfieldsvalues.value']);

        $isId = fn(object $row) => is_numeric($row->value) && (int) $row->value > 0;

        foreach(self::withoutObsoleteIds($storedIds, $isId) as $storedId)
        {
            if($isId($storedId))
            {
                return (int) $storedId->value;
            }
        }

        return null;
    }
}