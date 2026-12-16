<?php

namespace App\Data;

use App\Enums\AgentAuthStatus;
use App\Enums\AgentCli;

readonly class DetectedAgentData
{
    /**
     * @param  list<array{id: string, name: string}>|null  $models
     * @param  list<string>|null  $capabilities
     * @param  list<array{id: string, name: string}>|null  $efforts
     */
    public function __construct(
        public AgentCli $cli,
        public string $version,
        public ?array $models = null,
        public ?string $currentModelId = null,
        public ?array $capabilities = null,
        public ?array $efforts = null,
        public ?string $currentEffortId = null,
        public ?AgentAuthStatus $authStatus = null,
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
            efforts: $this->efforts,
            currentEffortId: $this->currentEffortId,
            authStatus: $this->authStatus,
        );
    }

    /**
     * @param  list<array{id: string, name: string}>|null  $efforts
     */
    public function withEfforts(?array $efforts, ?string $currentEffortId = null): self
    {
        return new self(
            cli: $this->cli,
            version: $this->version,
            models: $this->models,
            currentModelId: $this->currentModelId,
            capabilities: $this->capabilities,
            efforts: $efforts,
            currentEffortId: $currentEffortId,
            authStatus: $this->authStatus,
        );
    }

    /**
     * @return array{
     *     name: string,
     *     version: string,
     *     models?: list<array{id: string, name: string}>,
     *     current_model_id?: ?string,
     *     capabilities?: list<string>,
     *     efforts?: list<array{id: string, name: string}>,
     *     current_effort_id?: ?string,
     *     auth_status?: string,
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

        if ($this->efforts !== null) {
            $payload['efforts'] = $this->efforts;

            if ($this->currentEffortId !== null) {
                $payload['current_effort_id'] = $this->currentEffortId;
            }
        }

        if ($this->capabilities !== null) {
            $payload['capabilities'] = $this->capabilities;
        }

        if ($this->authStatus !== null) {
            $payload['auth_status'] = $this->authStatus->value;
        }

        return $payload;
    }
}
