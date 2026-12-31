<?php

namespace AdminBolt\ServiceMover;

use ModulesGarden\AdminBolt\Api\ApiException;
use WHMCS\Database\Capsule;

/**
 * The addon page: choose a server, connect to its panel, choose the products,
 * check the preview, confirm. The choices are kept in the administrator's
 * session, the API secret encrypted, and never put into the page.
 */
class Page
{
    private const SESSION = 'adminboltmover';

    public function __construct(private string $link) {}

    public function handle(array $post): string
    {
        $step = (string) ($post['step'] ?? '');

        try
        {
            return match($step) {
                'connection' => $this->connection($this->server((int) ($post['server'] ?? 0))),
                'products' => $this->connect($post),
                'preview' => $this->choose($post),
                'run' => $this->run($post),
                'undo' => $this->undo($post),
                default => $this->start(),
            };
        }
        catch(\Throwable $e)
        {
            $message = $e instanceof ApiException ? 'The AdminBolt server answered: ' . $e->getPanelReason() : $e->getMessage();

            return $this->alert('danger', $message) . $this->start();
        }
    }

    private function start(): string
    {
        $options = '';

        foreach(Db::rows(Capsule::table('tblservers')->whereIn('type', ['cpanel', 'AdminBolt'])->orderBy('name')) as $server)
        {
            $options .= $this->option((string) $server['id'], Db::plain($server['name']) . ' (' . $server['hostname'] . ', ' . ($server['type'] === 'cpanel' ? 'cPanel' : 'AdminBolt') . ' module)', false);
        }

        $html = '<p>Moves the services of one server from the cPanel module to the AdminBolt module, after the server was converted to AdminBolt or its accounts were migrated to one. Services on other servers are not changed. Back up the WHMCS database first.</p>';
        $html .= $options === ''
            ? $this->alert('info', 'There is no server with the cPanel or the AdminBolt module.')
            : $this->form('connection', '<div class="form-group"><label for="mover-server">Server</label><select id="mover-server" name="server" class="form-control">' . $options . '</select></div>', 'Continue');

        $run = Mover::lastRun();

        if($run)
        {
            $html .= '<h2>Undo the last run</h2><p>' . $this->e(sprintf(
                'Run #%d of %s moved %d services of the server "%s". The undo gives them back their previous products, restores the server settings and deletes the product copies of the run.',
                $run['id'],
                $run['created_at'],
                $run['services'],
                $run['server_name']
            )) . '</p>' . $this->form(
                'undo',
                '<input type="hidden" name="run" value="' . (int) $run['id'] . '"><div class="checkbox"><label><input type="checkbox" name="confirm" value="1" required> Undo this run</label></div>',
                'Undo',
                'btn-danger'
            );
        }

        return $html;
    }

    private function connection(array $server): string
    {
        $saved = $server['type'] === 'AdminBolt';
        $field = fn(string $name, string $label, string $value, string $type = 'text') => '<div class="form-group"><label for="mover-' . $name . '">' . $label . '</label>'
            . '<input id="mover-' . $name . '" type="' . $type . '" name="' . $name . '" value="' . $this->e($value) . '" class="form-control" autocomplete="off"' . ($saved ? '' : ' required') . '></div>';

        return '<h2>' . $this->e(Db::plain($server['name'])) . '</h2><p>' . ($saved
                ? 'This server already uses the AdminBolt module. Leave the API key and the API secret empty to use the saved settings.'
                : 'Enter an administrator API key of the AdminBolt server. The server entry is changed to the AdminBolt module only when you confirm the preview.') . '</p>'
            . $this->form(
                'products',
                '<input type="hidden" name="server" value="' . (int) $server['id'] . '">'
                . $field('hostname', 'Hostname', (string) $server['hostname'])
                . $field('port', 'Port', $saved && $server['port'] ? (string) $server['port'] : '8443')
                . $field('apikey', 'API key', '')
                . $field('apisecret', 'API secret', '', 'password'),
                'Continue'
            );
    }

    private function connect(array $post): string
    {
        $server = $this->server((int) ($post['server'] ?? 0));
        $value = fn(string $name) => Db::plain(is_string($post[$name] ?? null) ? $post[$name] : '');
        $input = [];

        if($server['type'] === 'cpanel' || $value('apikey') !== '' || $value('apisecret') !== '')
        {
            if($value('apikey') === '' || $value('apisecret') === '')
            {
                throw new \RuntimeException('Enter both the API key and the API secret.');
            }

            if(!preg_match('/^[a-z0-9]([a-z0-9.-]*[a-z0-9])?$/i', $value('hostname')) || !ctype_digit($value('port')) || (int) $value('port') < 1 || (int) $value('port') > 65535)
            {
                throw new \RuntimeException('Enter the hostname without "https://" and a port between 1 and 65535.');
            }

            $input = [
                'hostname' => $value('hostname'),
                'port' => (int) $value('port'),
                'username' => $value('apikey'),
                'password' => Panel::encrypt($value('apisecret')),
            ];
        }

        $_SESSION[self::SESSION] = ['server' => (int) $server['id'], 'input' => $input, 'choices' => null];

        return $this->products();
    }

    private function products(string $message = ''): string
    {
        [$planner, $panel] = $this->planner();
        $products = $planner->products();
        $chosen = $this->state()['choices'] ?? [];
        $rows = '';

        foreach($products as $id => $product)
        {
            $choice = $chosen[$id] ?? ['mode' => $product['kind'] === 'reseller' || $product['proposed_plan'] !== null ? 'copy' : 'skip', 'plan' => $product['proposed_plan'] ?? '', 'ssh' => $product['ssh'], 'product' => 0];
            $modes = $this->option('copy', 'Create a copy that uses the AdminBolt module', $choice['mode'] === 'copy')
                . ($product['existing'] ? $this->option('existing', 'Use an existing AdminBolt product', $choice['mode'] === 'existing') : '')
                . $this->option('skip', $product['required'] ? 'Choose...' : 'Leave it on the cPanel module', $choice['mode'] === 'skip');
            $existing = '';

            foreach($product['existing'] as $existingId => $name)
            {
                $existing .= $this->option((string) $existingId, '#' . $existingId . ' ' . $name, $choice['product'] === $existingId);
            }

            $plan = 'The limits stay as they are in the panel';

            if($product['kind'] === 'hosting')
            {
                $plans = $this->option('', 'Choose a plan', $choice['plan'] === '');

                foreach($panel['plans'] as $name => $count)
                {
                    $plans .= $this->option(rawurlencode((string) $name), $name . ($count > 1 ? ' (' . $count . ' plans have this name)' : ''), $choice['plan'] === (string) $name);
                }

                $plan = '<select name="plan[' . $id . ']" class="form-control" aria-label="AdminBolt plan">' . $plans . '</select>'
                    . ($product['proposed_plan'] === null ? '<p class="text-danger">' . $this->e('The server has no plan named "' . $product['wanted_plan'] . '".') . '</p>' : '')
                    . '<label><input type="checkbox" name="ssh[' . $id . ']" value="1"' . ($choice['ssh'] ? ' checked' : '') . '> SSH access</label>';
            }

            $rows .= '<tr><td>#' . $id . ' ' . $this->e($product['name']) . '<br><small>' . ($product['kind'] === 'reseller' ? 'Reseller hosting' : 'Shared hosting') . ', '
                . ($product['required'] ? $product['services'] . ' services to move' : 'no service to move') . '</small></td>'
                . '<td><select name="mode[' . $id . ']" class="form-control" aria-label="AdminBolt product">' . $modes . '</select>'
                . ($existing !== '' ? '<select name="product[' . $id . ']" class="form-control" aria-label="Existing AdminBolt product">' . $existing . '</select>' : '') . '</td>'
                . '<td>' . $plan . '</td></tr>';
        }

        if($rows === '')
        {
            return $this->alert('info', 'No service on this server uses a cPanel product, so there is nothing to move.') . $this->back();
        }

        return $message . '<h2>Products</h2><p>A copy keeps the prices, configurable options, custom fields, addons, upgrade paths and promotions of the cPanel product. It is hidden from the order form until you show it. The plan and SSH access apply to a copy; an existing product keeps its own settings. A product without services to move is listed because an upgrade path leads to it, or because none of its services has a match.</p>'
            . $this->form('preview', '<table class="table table-striped"><thead><tr><th>cPanel product</th><th>AdminBolt product</th><th>AdminBolt plan</th></tr></thead><tbody>' . $rows . '</tbody></table>', 'Preview');
    }

    private function choose(array $post): string
    {
        $state = $this->state();
        $state['choices'] = [];

        foreach((array) ($post['mode'] ?? []) as $id => $mode)
        {
            $state['choices'][(int) $id] = [
                'mode' => in_array($mode, ['copy', 'existing'], true) ? $mode : 'skip',
                'plan' => rawurldecode((string) ($post['plan'][$id] ?? '')),
                'ssh' => !empty($post['ssh'][$id]),
                'product' => (int) ($post['product'][$id] ?? 0),
            ];
        }

        $_SESSION[self::SESSION] = $state;

        return $this->preview();
    }

    private function preview(): string
    {
        [$planner] = $this->planner();
        $plan = $planner->plan($this->state()['choices'] ?? []);

        if($plan['errors'])
        {
            return $this->products(implode('', array_map(fn(string $error) => $this->alert('danger', $error), $plan['errors'])));
        }

        $moved = array_filter($plan['services'], fn(array $service) => $service['move']);
        $html = '<h2>Preview</h2><p>' . $this->e(sprintf('%d of %d services on "%s" will be moved. Nothing has been written yet.', count($moved), count($plan['services']), $plan['server']['name'])) . '</p>';

        if(isset($plan['server']['after']['type']))
        {
            $html .= $this->alert('info', 'The server entry changes from the cPanel module to the AdminBolt module. Services that are not moved stay on their products, whose module commands will not work on this server.');
        }

        foreach($plan['warnings'] as $warning)
        {
            $html .= $this->alert('warning', $warning);
        }

        $html .= $this->productTable($plan['products']) . $this->serviceTable($plan) . $this->back();

        if(!$moved)
        {
            return $html . $this->alert('warning', 'No service can be moved.');
        }

        $previous = Mover::lastRun();

        return $html . $this->form(
            'run',
            ($previous ? '<p>' . $this->e('After this run, run #' . $previous['id'] . ' of ' . $previous['created_at'] . ' can no longer be undone.') . '</p>' : '')
            . '<input type="hidden" name="plan" value="' . Planner::fingerprint($plan) . '">',
            'Move ' . count($moved) . ' services'
        );
    }

    private function productTable(array $products): string
    {
        $rows = '';

        foreach($products as $id => $product)
        {
            $rows .= '<tr><td>#' . $id . ' ' . $this->e($product['name']) . '</td><td>' . $this->e($this->targetName($product)) . '</td><td>'
                . $this->e($product['plan'] === null ? '-' : $product['plan'] . ($product['ssh'] ? ', with SSH access' : ', without SSH access'))
                . '</td><td>' . $this->notes($product['notes']) . '</td></tr>';
        }

        return '<h3>Products</h3><table class="table table-striped"><thead><tr><th>cPanel product</th><th>AdminBolt product</th><th>AdminBolt plan</th><th>Will not be moved</th></tr></thead><tbody>' . $rows . '</tbody></table>';
    }

    private function serviceTable(array $plan): string
    {
        $rows = '';

        foreach($plan['services'] as $service)
        {
            $rows .= '<tr><td>#' . $service['id'] . '</td><td>' . $this->e($service['client']) . '</td><td>' . $this->e($service['domain']) . '<br><small>' . $this->e($service['username']) . '</small></td><td>'
                . $this->e($service['status']) . '</td><td>#' . $service['product'] . ' ' . $this->e($service['product_name']) . '</td>'
                . ($service['move']
                    ? '<td>' . $this->e($this->targetName($plan['products'][$service['product']])) . '</td><td>' . ($service['kind'] === 'reseller' ? 'Reseller ID ' : 'Account ID ') . $service['match'] . '</td><td>' . $this->notes($service['notes']) . '</td>'
                    : '<td>Not moved</td><td>-</td><td>' . $this->e($service['reason']) . '</td>')
                . '</tr>';
        }

        return '<h3>Services</h3><table class="table table-striped"><thead><tr><th>ID</th><th>Client</th><th>Domain and user name</th><th>Status</th><th>Old product</th><th>New product</th><th>AdminBolt ID</th><th>Notes</th></tr></thead><tbody>' . $rows . '</tbody></table>';
    }

    private function targetName(array $product): string
    {
        return match($product['mode']) {
            'copy' => 'New copy of #' . $product['id'],
            'existing' => '#' . $product['target'] . ' ' . Db::plain(Db::row('tblproducts', $product['target'])['name'] ?? ''),
            default => 'Stays on the cPanel module',
        };
    }

    private function run(array $post): string
    {
        $state = $this->state();

        try
        {
            $result = Mover::run($state['server'], $state['input'], $this->readPanel($state), $state['choices'] ?? [], (string) ($post['plan'] ?? ''), Access::adminId());
        }
        catch(PlanChanged $e)
        {
            return $this->alert('warning', $e->getMessage()) . $this->preview();
        }

        unset($_SESSION[self::SESSION]);
        logActivity(sprintf('AdminBolt Service Mover: run #%d moved %d services of server #%d to the AdminBolt module', $result['run'], $result['services'], $state['server']));

        return $this->alert('success', sprintf('Run #%d moved %d services. Try Suspend and Unsuspend on one of them. The run can be undone below.', $result['run'], $result['services'])) . $this->start();
    }

    private function undo(array $post): string
    {
        if(empty($post['confirm']))
        {
            throw new \RuntimeException('Tick "Undo this run" to confirm. Nothing was changed.');
        }

        $runId = (int) ($post['run'] ?? 0);
        $services = Mover::undo($runId);
        logActivity(sprintf('AdminBolt Service Mover: run #%d was undone, %d services put back', $runId, $services));

        return $this->alert('success', sprintf('Run #%d was undone: %d services have their previous products again.', $runId, $services)) . $this->start();
    }

    /** @return array{0: Planner, 1: array} the planner and what it knows of the panel */
    private function planner(): array
    {
        $state = $this->state();
        $panel = $this->readPanel($state);

        return [new Planner($state['server'], $state['input'], $panel), $panel];
    }

    private function readPanel(array $state): array
    {
        return Panel::read($state['input'] ?: $this->server($state['server']));
    }

    private function state(): array
    {
        return $_SESSION[self::SESSION] ?? throw new \RuntimeException('The choices of this move are no longer in your session. Start again; nothing was changed.');
    }

    private function server(int $id): array
    {
        $server = Db::row('tblservers', $id);

        if(!$server || !in_array($server['type'], ['cpanel', 'AdminBolt'], true))
        {
            throw new \RuntimeException('Choose a server that uses the cPanel or the AdminBolt module.');
        }

        return $server;
    }

    private function form(string $step, string $fields, string $button, string $class = 'btn-primary'): string
    {
        return '<form method="post" action="' . $this->e($this->link) . '">' . generate_token('form')
            . '<input type="hidden" name="step" value="' . $step . '">' . $fields
            . '<button type="submit" class="btn ' . $class . '">' . $this->e($button) . '</button></form>';
    }

    private function option(string $value, string $label, bool $selected): string
    {
        return '<option value="' . $this->e($value) . '"' . ($selected ? ' selected' : '') . '>' . $this->e($label) . '</option>';
    }

    private function notes(array $notes): string
    {
        return $notes ? '<ul><li>' . implode('</li><li>', array_map(fn(string $note) => $this->e($note), $notes)) . '</li></ul>' : '-';
    }

    private function back(): string
    {
        return '<p><a href="' . $this->e($this->link) . '">Start again</a></p>';
    }

    private function alert(string $type, string $message): string
    {
        return '<div class="alert alert-' . $type . '">' . $this->e($message) . '</div>';
    }

    private function e(string $text): string
    {
        return htmlspecialchars($text, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
    }
}
