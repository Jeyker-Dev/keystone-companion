<?php

namespace App\Commands;

use App\Contracts\ServiceManager;
use App\Contracts\Sleeper;
use App\Contracts\Terminal;
use App\Data\CompanionConfigData;
use App\Enums\PairingStatus;
use App\Exceptions\CompanionException;
use App\Exceptions\ServerRequestException;
use App\Services\CompanionVersion;
use App\Services\ConfigStore;
use App\Services\KeystoneClient;
use App\Services\Service\ServiceDefinitionResolver;
use LaravelZero\Framework\Commands\Command;

class PairCommand extends Command
{
    private const int MAX_POLL_GUARD_ATTEMPTS = 240;

    protected $signature = 'pair
        {--server= : Keystone server URL (overrides KEYSTONE_SERVER and default)}
        {--force : Replace an existing local pairing}
        {--no-service : Skip prompting to install the background service after pairing}';

    protected $description = 'Pair this computer with your Keystone account';

    public function handle(
        ConfigStore $configStore,
        KeystoneClient $client,
        Sleeper $sleeper,
        ServiceManager $serviceManager,
        ServiceDefinitionResolver $definitionResolver,
        Terminal $terminal,
    ): int {
        $existing = $configStore->load();

        if ($existing !== null && ! (bool) $this->option('force')) {
            $this->error("This computer is already paired with {$existing->server}.");
            $this->line('Run `keystone-companion pair --force` to replace it, or `keystone-companion unpair` first.');

            return self::FAILURE;
        }

        $serverOption = $this->option('server');
        $serverUrl = $configStore->resolveServerUrl(is_string($serverOption) ? $serverOption : null);
        $deviceName = trim((string) gethostname()) ?: 'computer';
        $platform = trim(PHP_OS_FAMILY.' '.php_uname('m'));
        $version = CompanionVersion::current();

        try {
            $started = $client->startPairing($serverUrl, $deviceName, $platform, $version);
        } catch (CompanionException $exception) {
            $this->error($exception->getMessage());

            return self::FAILURE;
        }

        $formattedCode = $started->formattedUserCode();
        $verificationUrl = $started->verificationUrlWithCode();

        $this->newLine();
        $this->info('Pair this computer with Keystone');
        $this->line("  Code: {$formattedCode}");
        $this->line("  URL:  {$verificationUrl}");
        $this->newLine();
        $this->line('Open the link above while signed in to Keystone and approve this computer.');
        $this->line('Waiting for approval...');

        $maxAttempts = min(
            self::MAX_POLL_GUARD_ATTEMPTS,
            max(1, (int) ceil($started->expiresIn / $started->interval) + 5),
        );

        for ($attempt = 0; $attempt < $maxAttempts; $attempt++) {
            try {
                $poll = $client->pollPairing($serverUrl, $started->deviceCode);
            } catch (ServerRequestException $exception) {
                if (! $exception->isTransient()) {
                    $this->error($exception->getMessage());

                    return self::FAILURE;
                }

                $this->warn('Keystone is unreachable, retrying...');
                $sleeper->sleep($started->interval);

                continue;
            } catch (CompanionException $exception) {
                $this->error($exception->getMessage());

                return self::FAILURE;
            }

            if ($poll->status === PairingStatus::Approved) {
                if (! is_string($poll->token) || ! str_starts_with($poll->token, CompanionConfigData::TOKEN_PREFIX)) {
                    $this->error('Keystone returned an invalid device token.');

                    return self::FAILURE;
                }

                $configStore->save(new CompanionConfigData(
                    server: $serverUrl,
                    token: $poll->token,
                    links: $existing?->links ?? [],
                    setup: $existing?->setup ?? [],
                ));

                $pairedName = $poll->deviceName ?? $deviceName;
                $this->info("Paired successfully as {$pairedName}.");
                $this->handlePostPairingService($serviceManager, $definitionResolver, $terminal);

                return self::SUCCESS;
            }

            if ($poll->status === PairingStatus::Denied) {
                $this->error('Pairing request was denied.');

                return self::FAILURE;
            }

            if ($poll->status === PairingStatus::Expired) {
                $this->error('Pairing code expired. Run `keystone-companion pair` to try again.');

                return self::FAILURE;
            }

            $sleeper->sleep($started->interval);
        }

        $this->error('Pairing code expired. Run `keystone-companion pair` to try again.');

        return self::FAILURE;
    }

    private function handlePostPairingService(
        ServiceManager $serviceManager,
        ServiceDefinitionResolver $definitionResolver,
        Terminal $terminal,
    ): void {
        if (! $serviceManager->isSupported()) {
            $this->line('Run `keystone-companion run` to keep this computer online.');

            return;
        }

        if ((bool) $this->option('no-service') || ! $terminal->isInteractiveTty($this->input)) {
            $this->printServiceInstallHint();

            return;
        }

        if (! $this->confirm('Start Keystone Companion automatically when you log in?', true)) {
            $this->printServiceInstallHint();

            return;
        }

        try {
            $serviceManager->install($definitionResolver->resolve());
        } catch (CompanionException $exception) {
            $this->warn($exception->getMessage());
            $this->line('Run `keystone-companion run` to keep this computer online.');

            return;
        }

        $this->info('Service installed and started.');
        $this->line("  Unit: {$serviceManager->unitPath()}");
        $this->line("  Logs: {$serviceManager->logsHint()}");
    }

    private function printServiceInstallHint(): void
    {
        $this->line('Run `keystone-companion service install` to start automatically on login, or `keystone-companion run` to run in the foreground.');
    }
}
