<?php

namespace App\Console\Commands;

use App\Models\Permission;
use App\Models\Role;
use Database\Seeders\RbacSeeder;
use Illuminate\Console\Command;

class SyncRbacCommand extends Command
{
    protected $signature = 'rbac:sync';

    protected $description = 'Synchronize config/rbac.php permissions and default roles into the database';

    public function handle(RbacSeeder $seeder): int
    {
        $seeder->run();

        $this->info(sprintf(
            'RBAC synced: %d permissions, %d roles.',
            Permission::count(),
            Role::count(),
        ));

        return self::SUCCESS;
    }
}
