<?php

declare(strict_types=1);

namespace DG\ApiScheduling\Registry\Model;

/**
 * Immutable configuration snapshot taken at call start. In-flight calls keep
 * using the snapshot even if registration changes during execution.
 */
final class RegistrationSnapshot
{
    /** @var ProviderConfig */
    public $provider;

    /** @var EndpointConfig */
    public $endpoint;

    /** @var string full registered name provider/endpoint */
    public $name;

    /** @var int unix ms when snapshot was taken */
    public $createdAtMs;

    public function __construct(ProviderConfig $provider, EndpointConfig $endpoint)
    {
        $this->provider = $provider;
        $this->endpoint = $endpoint;
        $this->name = $provider->name . '/' . $endpoint->name;
        $this->createdAtMs = (int) (microtime(true) * 1000);
    }

    /**
     * Resolve a policy key with endpoint override taking precedence.
     *
     * @param mixed $default
     * @return mixed
     */
    public function policy(string $key, $default = null)
    {
        if (array_key_exists($key, $this->endpoint->policies)) {
            return $this->endpoint->policies[$key];
        }
        return $this->provider->policies[$key] ?? $default;
    }

    public function toArray(): array
    {
        return [
            'provider' => $this->provider->toArray(),
            'endpoint' => $this->endpoint->toArray(),
            'name' => $this->name,
            'created_at_ms' => $this->createdAtMs,
        ];
    }

    public static function fromArray(array $data): self
    {
        $provider = ProviderConfig::fromArray($data['provider'] ?? []);
        $endpoint = EndpointConfig::fromArray($data['endpoint'] ?? []);
        $snap = new self($provider, $endpoint);
        $snap->name = (string) ($data['name'] ?? $snap->name);
        $snap->createdAtMs = (int) ($data['created_at_ms'] ?? $snap->createdAtMs);
        return $snap;
    }
}
