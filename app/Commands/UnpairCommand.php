<?php

namespace App\Commands;

use App\Services\ConfigStore;
use LaravelZero\Framework\Commands\Command;

class UnpairCommand extends Command
{
    protected $signature = 'unpair';

    protected $description = 'Remove local Keystone Companion credentials from this computer';

    public function handle(ConfigStore $configStore): int
    {
        if (! $configStore->delete()) {
            $this->line('This computer is not currently paired.');

            return self::SUCCESS;
        }

        $this->info('Local credentials removed.');
        $this->line('To invalidate the token on the server as well, revoke this computer in Keystone under Settings → Integrations.');

        return self::SUCCESS;
    }
}
