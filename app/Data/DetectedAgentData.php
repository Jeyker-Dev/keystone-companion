<?php

namespace App\Data;

use App\Enums\AgentCli;

readonly class DetectedAgentData
{
    /**
     * @param  list<array{id: string, name: string}>|null  $models
     * @param  list<string>|null  $capabilities
     */
    public function __construct(
        public AgentCli $cli,
        public string $version,
        public ?array $models = null,
        public ?string $currentModelId = null,
        public ?array $capabilities = null,
    ) {}

    /**
     * @param  list<array{id: string, name: string}>|null  $models
     */
    public function withModels(?array $models, ?string $currentModelId = null): self
    {
        return new self(
            cli: $this->cli,
            version: $this->version,
            models: $models,
            currentModelId: $currentModelId,
            capabilities: $this->capabilities,
        );
    }

    /**
     * @return array{
     *     name: string,
     *     version: string,
     *     models?: list<array{id: string, name: string}>,
     *     current_model_id?: ?string,
     *     capabilities?: list<string>,
     * }
     */
    public function toPayload(): array
    {
        $payload = [
            'name' => $this->cli->value,
            'version' => $this->version,
        ];

        if ($this->models !== null) {
            $payload['models'] = $this->models;

            if ($this->currentModelId !== null) {
                $payload['current_model_id'] = $this->currentModelId;
            }
        }

        if ($this->capabilities !== null) {
            $payload['capabilities'] = $this->capabilities;
        }

        return $payload;
    }
}
