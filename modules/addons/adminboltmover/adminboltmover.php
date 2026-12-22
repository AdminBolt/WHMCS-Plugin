<?php

/**
 * AdminBolt Service Mover: a WHMCS addon page that moves the services of one
 * server from the cPanel module to the AdminBolt module, with a preview and
 * an undo. It uses the API client and the setting formats of the AdminBolt
 * server module (modules/servers/AdminBolt).
 */

if(!defined('WHMCS'))
{
    die('This file cannot be accessed directly');
}

require_once dirname(__DIR__, 2) . '/servers/AdminBolt/vendor/autoload.php';

foreach(['Db', 'Access', 'Panel', 'ProductCopier', 'Planner', 'Mover', 'Page'] as $class)
{
    require_once __DIR__ . '/lib/' . $class . '.php';
}

use AdminBolt\ServiceMover\Access;
use AdminBolt\ServiceMover\Mover;
use AdminBolt\ServiceMover\Page;
use WHMCS\Database\Capsule;

function adminboltmover_config(): array
{
    return [
        'name' => 'AdminBolt Service Mover',
        'description' => 'Moves the services of one server from the cPanel module to the AdminBolt module, with a preview and an undo.',
        'version' => '1.0.0',
        'author' => 'AdminBolt',
        'fields' => [],
    ];
}

function adminboltmover_activate(): array
{
    try
    {
        if(!Capsule::schema()->hasTable(Mover::RUNS_TABLE))
        {
            Capsule::schema()->create(Mover::RUNS_TABLE, function ($table): void {
                $table->engine = 'InnoDB';
                $table->increments('id');
                $table->integer('server_id');
                $table->text('server_name');
                $table->integer('admin_id');
                $table->string('status', 16);
                $table->integer('services');
                $table->dateTime('created_at');
                $table->dateTime('undone_at')->nullable();
                $table->longText('journal');
            });
        }
    }
    catch(\Throwable $e)
    {
        return ['status' => 'error', 'description' => 'The table ' . Mover::RUNS_TABLE . ' could not be created: ' . $e->getMessage()];
    }

    return ['status' => 'success', 'description' => 'Tick the administrator roles that may open the page under Access Control, then open Addons > AdminBolt Service Mover.'];
}

function adminboltmover_deactivate(): array
{
    return ['status' => 'success', 'description' => 'The table ' . Mover::RUNS_TABLE . ' was kept: it holds what the undo of the last run needs.'];
}

/**
 * WHMCS calls this only from the admin area, for a signed-in administrator
 * whose role is ticked under Access Control. The page checks both again, so
 * it stays closed if it is ever reached another way.
 */
function adminboltmover_output(array $vars): void
{
    if(!Access::allowed('adminboltmover'))
    {
        echo '<div class="alert alert-danger">Sign in as a WHMCS administrator whose role has access to this addon.</div>';
        return;
    }

    if(($_SERVER['REQUEST_METHOD'] ?? 'GET') === 'POST')
    {
        // WHMCS puts the token into admin forms but does not check it for addon pages.
        check_token('WHMCS.admin.default');
    }

    echo (new Page((string) $vars['modulelink']))->handle($_POST);
}
