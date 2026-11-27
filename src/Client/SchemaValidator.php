<?php

declare(strict_types=1);

namespace AX\ApiScheduling\Client;

use AX\ApiScheduling\Common\ApiException;
use AX\ApiScheduling\Common\ErrorCode;
use AX\ApiScheduling\Registry\Model\RegistrationSnapshot;

/**
 * Optional JSON Schema validation. The "schema" column stores a JSON Schema
 * (draft-07 subset: type/properties/required/items) for the body. When the
 * endpoint doesn't opt in, parameters pass through unchanged (Q50).
 */
final class SchemaValidator
{
    public static function validate(RegistrationSnapshot $snapshot, array $envelope): void
    {
        if (!$snapshot->endpoint->schemaValidation || empty($snapshot->endpoint->schema)) {
            return;
        }
        $schema = json_decode((string) $snapshot->endpoint->schema, true);
        if (!is_array($schema)) {
            throw new ApiException(ErrorCode::CONFIG_INVALID, 'endpoint schema is not valid JSON');
        }
        $errors = self::check($envelope['body'] ?? [], $schema, 'body');
        if ($errors) {
            throw ApiException::validation('schema validation failed: ' . implode('; ', $errors), ['errors' => $errors]);
        }
    }

    private static function check($value, array $schema, string $path): array
    {
        $errors = [];
        $type = $schema['type'] ?? null;
        if ($type === 'object' && !is_array($value)) {
            return ["{$path} must be object"];
        }
        if ($type === 'array' && !is_array($value)) {
            return ["{$path} must be array"];
        }
        if ($type === 'string' && !is_string($value)) {
            return ["{$path} must be string"];
        }
        if ($type === 'integer' && !is_int($value)) {
            return ["{$path} must be integer"];
        }
        if ($type === 'number' && !is_numeric($value)) {
            return ["{$path} must be number"];
        }
        if ($type === 'boolean' && !is_bool($value)) {
            return ["{$path} must be boolean"];
        }
        if (is_array($value) && isset($schema['required']) && is_array($schema['required'])) {
            foreach ($schema['required'] as $field) {
                if (!array_key_exists($field, $value)) {
                    $errors[] = "{$path}.{$field} is required";
                }
            }
        }
        if (is_array($value) && isset($schema['properties']) && is_array($schema['properties'])) {
            foreach ($schema['properties'] as $field => $subSchema) {
                if (array_key_exists($field, $value) && is_array($subSchema)) {
                    $errors = array_merge($errors, self::check($value[$field], $subSchema, "{$path}.{$field}"));
                }
            }
        }
        if (is_array($value) && isset($schema['items']) && is_array($schema['items'])) {
            foreach ($value as $i => $item) {
                $errors = array_merge($errors, self::check($item, $schema['items'], "{$path}[{$i}]"));
            }
        }
        return $errors;
    }
}
