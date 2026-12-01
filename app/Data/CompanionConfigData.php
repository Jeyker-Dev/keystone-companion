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
     */
    public function __construct(
        public string $server,
        public string $token,
        public array $links = [],
    ) {}

    public function withLink(int $projectId, string $path): self
    {
        $links = $this->links;
        $links[$projectId] = $path;
        ksort($links);

        return new self($this->server, $this->token, $links);
    }

    public function withoutLink(int $projectId): self
    {
        $links = $this->links;
        unset($links[$projectId]);

        return new self($this->server, $this->token, $links);
    }

    /**
     * @return list<int>
     */
    public function linkedProjectIds(): array
    {
        return array_values(array_map('intval', array_keys($this->links)));
    }
}
