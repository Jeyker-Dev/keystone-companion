<?php

namespace App\Data;

readonly class CompanionConfigData
{
    public const string DEFAULT_SERVER_URL = 'https://funwork-app.duckdns.org';

    public const string SERVER_ENV_KEY = 'KEYSTONE_SERVER';

    public const string CONFIG_DIR_ENV_KEY = 'KEYSTONE_COMPANION_CONFIG_DIR';

    public const string CONFIG_FILENAME = 'config.json';

    public const string TOKEN_PREFIX = 'kc_';

    public function __construct(
        public string $server,
        public string $token,
    ) {}
}
