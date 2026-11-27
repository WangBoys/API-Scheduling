<?php

declare(strict_types=1);

namespace DG\ApiScheduling\Registry;

use DG\ApiScheduling\Registry\Model\RegistrationSnapshot;

interface RegistryInterface
{
    /**
     * Resolve a full registered name "provider/endpoint" into a snapshot.
     * Reads Redis first, falls back to MySQL on miss.
     */
    public function resolve(string $name): ?RegistrationSnapshot;

    /** @return array<int,array> */
    public function listProviders(array $filters = []): array;

    /** @return array<int,array> */
    public function listEndpoints(array $filters = []): array;

    public function findProvider(int $id): ?array;

    public function findEndpoint(int $id): ?array;

    public function saveProvider(array $data): int;

    public function saveEndpoint(array $data): int;

    public function deleteProvider(int $id): bool;

    public function deleteEndpoint(int $id): bool;

    public function setProviderEnabled(int $id, bool $enabled): bool;

    public function setEndpointEnabled(int $id, bool $enabled): bool;
}
