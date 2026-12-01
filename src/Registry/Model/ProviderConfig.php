<?php

declare(strict_types=1);

namespace AX\ApiScheduling\Registry\Model;

/**
 * Supplier-level registration. Credentials are stored in plaintext by explicit
 * product decision; they are never written to logs or call records.
 */
class ProviderConfig
{
    /** @var int */
    public $id;

    /** @var string */
    public $name;

    /** @var string */
    public $baseUrl;

    /** @var array */
    public $credentials = [];

    /** @var array */
    public $policies = [];

    /** @var array */
    public $defaultHeaders = [];

    /** @var bool */
    public $enabled = true;

    /** @var string */
    public $tenantId = 'default';

    public static function fromArray(array $row): self
    {
        $model = new self();
        $model->id = (int) ($row['id'] ?? 0);
        $model->name = (string) ($row['name'] ?? '');
        $model->baseUrl = rtrim((string) ($row['base_url'] ?? ''), '/');
        $model->credentials = self::decodeArray($row['credentials'] ?? []);
        $model->policies = self::decodeArray($row['policies'] ?? []);
        $model->defaultHeaders = self::decodeArray($row['default_headers'] ?? []);
        $model->enabled = (int) ($row['enabled'] ?? 1) === 1;
        $model->tenantId = (string) ($row['tenant_id'] ?? 'default');
        return $model;
    }

    public function toArray(): array
    {
        return [
            'id' => $this->id,
            'name' => $this->name,
            'base_url' => $this->baseUrl,
            'credentials' => $this->credentials,
            'policies' => $this->policies,
            'default_headers' => $this->defaultHeaders,
            'enabled' => $this->enabled ? 1 : 0,
            'tenant_id' => $this->tenantId,
        ];
    }

    /**
     * DB row → API-facing array: decode every JSON column in one place.
     *
     * Callers used to decode only `credentials` and return `policies` /
     * `default_headers` as raw JSON strings ("[]"), which broke the envelope
     * contract for the management page. Adding a new JSON column must only
     * be done here, never by patching individual call sites (P-022).
     */
    public static function toApiArray(array $row): array
    {
        $model = self::fromArray($row);
        $api = $row;
        $api['credentials'] = $model->credentials;
        $api['policies'] = $model->policies;
        $api['default_headers'] = $model->defaultHeaders;
        return $api;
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
