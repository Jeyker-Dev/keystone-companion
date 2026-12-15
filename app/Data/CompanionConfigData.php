<?php

namespace App\Data;

readonly class CompanionConfigData
{
    public const string DEFAULT_SERVER_URL = 'https://funwork-app.duckdns.org';

    public const string SERVER_ENV_KEY = 'KEYSTONE_SERVER';

    public const string CONFIG_DIR_ENV_KEY = 'KEYSTONE_COMPANION_CONFIG_DIR';

    public const string DATA_DIR_ENV_KEY = 'KEYSTONE_COMPANION_DATA_DIR';

    public const string CONFIG_FILENAME = 'config.json';

    public const string TOKEN_PREFIX = 'kc_';

    /**
     * @param  array<int, string>  $links
     * @param  array<int, list<string>>  $setup
     */
    public function __construct(
        public string $server,
        public string $token,
        public array $links = [],
        public array $setup = [],
    ) {}

    public function withLink(int $projectId, string $path): self
    {
        $links = $this->links;
        $links[$projectId] = $path;
        ksort($links);

        return new self($this->server, $this->token, $links, $this->setup);
    }

    public function withoutLink(int $projectId): self
    {
        $links = $this->links;
        unset($links[$projectId]);

        return new self($this->server, $this->token, $links, $this->setup);
    }

    /**
     * @param  list<string>  $command
     */
    public function withSetup(int $projectId, array $command): self
    {
        $setup = $this->setup;
        $setup[$projectId] = array_values($command);
        ksort($setup);

        return new self($this->server, $this->token, $this->links, $setup);
    }

    public function withoutSetup(int $projectId): self
    {
        $setup = $this->setup;
        unset($setup[$projectId]);

        return new self($this->server, $this->token, $this->links, $setup);
    }

    /**
     * @return list<string>|null
     */
    public function setupFor(int $projectId): ?array
    {
        return $this->setup[$projectId] ?? null;
    }

    /**
     * @return list<int>
     */
    public function linkedProjectIds(): array
    {
        return array_values(array_map('intval', array_keys($this->links)));
    }
}
