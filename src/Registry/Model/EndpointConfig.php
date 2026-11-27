<?php

declare(strict_types=1);

namespace AX\ApiScheduling\Registry\Model;

class EndpointConfig
{
    /** @var int */
    public $id;

    /** @var int */
    public $providerId;

    /** @var string */
    public $name;

    /** @var string */
    public $method;

    /** @var string */
    public $path;

    /** @var array */
    public $policies = [];

    /** @var bool */
    public $logBody = false;

    /** @var bool */
    public $schemaValidation = false;

    /** @var string|null */
    public $schema = null;

    /** @var bool */
    public $enabled = true;

    /** @var string */
    public $tenantId = 'default';

    /** @var ProviderConfig|null */
    public $provider;

    public static function fromArray(array $row): self
    {
        $model = new self();
        $model->id = (int) ($row['id'] ?? 0);
        $model->providerId = (int) ($row['provider_id'] ?? 0);
        $model->name = (string) ($row['name'] ?? '');
        $model->method = strtoupper((string) ($row['method'] ?? 'GET'));
        $model->path = (string) ($row['path'] ?? '/');
        $model->policies = self::decodeArray($row['policies'] ?? []);
        $model->logBody = (int) ($row['log_body'] ?? 0) === 1;
        $model->schemaValidation = (int) ($row['schema_validation'] ?? 0) === 1;
        $model->schema = $row['schema'] ?? null;
        $model->enabled = (int) ($row['enabled'] ?? 1) === 1;
        $model->tenantId = (string) ($row['tenant_id'] ?? 'default');
        return $model;
    }

    public function toArray(): array
    {
        return [
            'id' => $this->id,
            'provider_id' => $this->providerId,
            'name' => $this->name,
            'method' => $this->method,
            'path' => $this->path,
            'policies' => $this->policies,
            'log_body' => $this->logBody ? 1 : 0,
            'schema_validation' => $this->schemaValidation ? 1 : 0,
            'schema' => $this->schema,
            'enabled' => $this->enabled ? 1 : 0,
            'tenant_id' => $this->tenantId,
        ];
    }

    /**
     * @param mixed $value
     */
    private static function decodeArray($value): array
    {
        if (is_array($value)) {
            return $value;
        }
        if (is_string($value) && $value !== '') {
            $decoded = json_decode($value, true);
            return is_array($decoded) ? $decoded : [];
        }
        return [];
    }
}
