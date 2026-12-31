<?php

namespace AdminBolt\ServiceMover;

use Exception;
use ModulesGarden\AdminBolt\Actions\AbstractAction;
use ModulesGarden\AdminBolt\Api\AdminBolt;

/**
 * What the mover reads from the AdminBolt server: the administrator's plans,
 * the hosting accounts and the resellers. It only reads; a move changes
 * nothing in the panel.
 */
class Panel extends AbstractAction
{
    public const TIMEOUT_SECONDS = 60;

    /** @var callable|null replaces the API client in tests */
    public static $clientFactory = null;

    /**
     * @param array $server hostname, port, username and the encrypted password, as in tblservers
     * @return array{plans: array<string, int>, accounts: list<array>, resellers: list<array>}
     */
    public static function read(array $server): array
    {
        $url = 'https://' . $server['hostname'] . ':' . ($server['port'] ?: 8443);
        $secret = self::crypt('DecryptPassword', (string) $server['password']);

        $api = self::$clientFactory
            ? (self::$clientFactory)($url, (string) $server['username'], $secret)
            : new AdminBolt($url, (string) $server['username'], $secret);

        return (new self())->snapshot($api->withTimeout(self::TIMEOUT_SECONDS));
    }

    public static function encrypt(string $secret): string
    {
        return self::crypt('EncryptPassword', $secret);
    }

    protected static function crypt(string $command, string $value): string
    {
        $result = localAPI($command, ['password2' => $value]);

        if(($result['result'] ?? '') !== 'success')
        {
            throw new Exception('WHMCS could not process the API secret (' . $command . '): ' . ($result['message'] ?? 'no reason given'));
        }

        return (string) $result['password'];
    }

    protected function snapshot(AdminBolt $api): array
    {
        $plans = [];
        $planList = $this->withPanelReason(fn() => $this->extractList($api->get('/api/hosting-plans')));

        if($api->keyType() !== AdminBolt::KEY_ADMIN)
        {
            throw new Exception('This is not an administrator API key. Create one in the AdminBolt admin panel under API Keys. Nothing was changed.');
        }

        foreach($planList as $plan)
        {
            // The panel finds a plan name only among the administrator's own plans.
            $name = trim((string) ($plan['name'] ?? ''));

            if($name !== '' && empty($plan['reseller_id']))
            {
                $plans[$name] = ($plans[$name] ?? 0) + 1;
            }
        }

        ksort($plans);

        return [
            'plans' => $plans,
            'accounts' => $this->withPanelReason(fn() => $this->pick($this->extractList($api->get('/api/hosting-accounts')), ['id', 'username', 'domain'])),
            'resellers' => $this->withPanelReason(fn() => $this->pick($this->extractList($api->get('/api/resellers')), ['id', 'username', 'email'])),
        ];
    }

    private function pick(array $rows, array $keys): array
    {
        $picked = [];

        foreach($rows as $row)
        {
            if(is_array($row) && (int) ($row['id'] ?? 0) > 0)
            {
                $picked[] = array_map(fn(string $key) => trim((string) ($row[$key] ?? '')), array_combine($keys, $keys));
            }
        }

        return $picked;
    }
}
