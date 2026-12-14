<?php

declare(strict_types=1);

namespace PhrameCms\E2e\Tests\Support;

use PhrameCms\Core\Contract\OperationInterface;

/**
 * Enforces the PhrameCMS snake_case JSON wire contract (`/\A[a-z][a-z0-9_]*\z/`)
 * across JSON Schemas, OpenAPI 3.1 component/path schemas, CLI `--json` envelopes,
 * MCP error/tool/resource payloads, and HTTP ProblemDetails / JSON:API payloads.
 *
 * External specification keywords (JSON Schema `minLength`/`additionalProperties`,
 * OpenAPI `operationId`, MCP `protocolVersion`/`inputSchema`/`isError`/`mimeType`),
 * dynamic RFC 6901 JSON Pointer maps (`errors_by_path`), and freeform user `json` /
 * `config` map values are explicitly preserved and ignored.
 */
final class SnakeCaseKeyValidator
{
    public const string SNAKE_CASE_PATTERN = '/\A[a-z][a-z0-9_]*\z/';

    /** @var list<string> */
    private const array SINGLE_SUBSCHEMA_KEYWORDS = [
        'additionalProperties',
        'unevaluatedProperties',
        'unevaluatedItems',
        'not',
        'if',
        'then',
        'else',
        'contains',
        'propertyNames',
    ];

    /** @var list<string> */
    private const array LIST_SUBSCHEMA_KEYWORDS = [
        'oneOf',
        'anyOf',
        'allOf',
        'prefixItems',
    ];

    /** @var list<string> */
    private const array MAP_SUBSCHEMA_KEYWORDS = [
        '$defs',
        'definitions',
        'patternProperties',
    ];

    public static function isSnakeCase(string $key): bool
    {
        return preg_match(self::SNAKE_CASE_PATTERN, $key) === 1;
    }

    /**
     * Audits every registered operation's `inputSchema` and `outputSchema`.
     *
     * @param iterable<OperationInterface> $operations
     *
     * @return list<string>
     */
    public static function findOperationViolations(iterable $operations): array
    {
        $violations = [];

        foreach ($operations as $operation) {
            $metadata = $operation->metadata();
            $violations = [
                ...$violations,
                ...self::findJsonSchemaViolations(
                    $metadata->inputSchema,
                    sprintf('op:%s.inputSchema', $metadata->name),
                ),
                ...self::findJsonSchemaViolations(
                    $metadata->outputSchema,
                    sprintf('op:%s.outputSchema', $metadata->name),
                ),
            ];
        }

        return $violations;
    }

    /**
     * Walks a JSON Schema / OpenAPI 3.1 Schema Object and collects every declared
     * property key (`properties`, `required`, `dependentRequired`, `dependentSchemas`)
     * that does not match `SNAKE_CASE_PATTERN`.
     *
     * JSON Schema specification keywords themselves (e.g. `minLength`, `maxLength`,
     * `additionalProperties`, `oneOf`, `patternProperties`, `$defs`) are never
     * treated as PhrameCMS property names.
     *
     * @param array<mixed> $schema
     *
     * @return list<string>
     */
    public static function findJsonSchemaViolations(array $schema, string $path): array
    {
        $violations = [];

        if (isset($schema['properties']) && is_array($schema['properties'])) {
            foreach ($schema['properties'] as $propertyName => $propertySchema) {
                $propertyPath = sprintf('%s.properties.%s', $path, (string) $propertyName);
                if (!is_string($propertyName) || !self::isSnakeCase($propertyName)) {
                    $violations[] = $propertyPath;
                }

                if (is_array($propertySchema)) {
                    $violations = [
                        ...$violations,
                        ...self::findJsonSchemaViolations($propertySchema, $propertyPath),
                    ];
                }
            }
        }

        if (isset($schema['required']) && is_array($schema['required'])) {
            foreach ($schema['required'] as $requiredName) {
                if (is_string($requiredName) && !self::isSnakeCase($requiredName)) {
                    $violations[] = sprintf('%s.required[%s]', $path, $requiredName);
                }
            }
        }

        if (isset($schema['dependentRequired']) && is_array($schema['dependentRequired'])) {
            foreach ($schema['dependentRequired'] as $triggerName => $dependencies) {
                if (!is_string($triggerName) || !self::isSnakeCase($triggerName)) {
                    $violations[] = sprintf('%s.dependentRequired.%s', $path, (string) $triggerName);
                }

                if (is_array($dependencies)) {
                    foreach ($dependencies as $dependencyName) {
                        if (is_string($dependencyName) && !self::isSnakeCase($dependencyName)) {
                            $violations[] = sprintf(
                                '%s.dependentRequired.%s[%s]',
                                $path,
                                (string) $triggerName,
                                $dependencyName,
                            );
                        }
                    }
                }
            }
        }

        if (isset($schema['dependentSchemas']) && is_array($schema['dependentSchemas'])) {
            foreach ($schema['dependentSchemas'] as $triggerName => $subSchema) {
                $subPath = sprintf('%s.dependentSchemas.%s', $path, (string) $triggerName);
                if (!is_string($triggerName) || !self::isSnakeCase($triggerName)) {
                    $violations[] = $subPath;
                }

                if (is_array($subSchema)) {
                    $violations = [
                        ...$violations,
                        ...self::findJsonSchemaViolations($subSchema, $subPath),
                    ];
                }
            }
        }

        if (isset($schema['items']) && is_array($schema['items'])) {
            if (array_is_list($schema['items'])) {
                foreach ($schema['items'] as $index => $itemSchema) {
                    if (is_array($itemSchema)) {
                        $violations = [
                            ...$violations,
                            ...self::findJsonSchemaViolations(
                                $itemSchema,
                                sprintf('%s.items[%d]', $path, $index),
                            ),
                        ];
                    }
                }
            } else {
                $violations = [
                    ...$violations,
                    ...self::findJsonSchemaViolations($schema['items'], $path . '.items'),
                ];
            }
        }

        foreach (self::SINGLE_SUBSCHEMA_KEYWORDS as $keyword) {
            if (isset($schema[$keyword]) && is_array($schema[$keyword])) {
                $violations = [
                    ...$violations,
                    ...self::findJsonSchemaViolations($schema[$keyword], $path . '.' . $keyword),
                ];
            }
        }

        foreach (self::LIST_SUBSCHEMA_KEYWORDS as $keyword) {
            if (isset($schema[$keyword]) && is_array($schema[$keyword])) {
                foreach ($schema[$keyword] as $index => $subSchema) {
                    if (is_array($subSchema)) {
                        $violations = [
                            ...$violations,
                            ...self::findJsonSchemaViolations(
                                $subSchema,
                                sprintf('%s.%s[%s]', $path, $keyword, (string) $index),
                            ),
                        ];
                    }
                }
            }
        }

        foreach (self::MAP_SUBSCHEMA_KEYWORDS as $keyword) {
            if (isset($schema[$keyword]) && is_array($schema[$keyword])) {
                foreach ($schema[$keyword] as $entryName => $subSchema) {
                    if (is_array($subSchema)) {
                        $violations = [
                            ...$violations,
                            ...self::findJsonSchemaViolations(
                                $subSchema,
                                sprintf('%s.%s.%s', $path, $keyword, (string) $entryName),
                            ),
                        ];
                    }
                }
            }
        }

        return $violations;
    }

    /**
     * Walks all OpenAPI 3.1 `components.schemas` and inline `paths` request/response
     * schemas, ignoring OpenAPI specification keys (`operationId`, `requestBody`, etc.).
     *
     * @param array<string, mixed> $openApiDocument
     *
     * @return list<string>
     */
    public static function findOpenApiViolations(array $openApiDocument): array
    {
        $violations = [];

        $components = $openApiDocument['components'] ?? null;
        if (is_array($components) && isset($components['schemas']) && is_array($components['schemas'])) {
            foreach ($components['schemas'] as $schemaName => $schema) {
                if (is_array($schema)) {
                    $violations = [
                        ...$violations,
                        ...self::findJsonSchemaViolations(
                            $schema,
                            sprintf('openapi.components.schemas.%s', (string) $schemaName),
                        ),
                    ];
                }
            }
        }

        $paths = $openApiDocument['paths'] ?? null;
        if (is_array($paths)) {
            foreach ($paths as $routePath => $pathItem) {
                if (!is_array($pathItem)) {
                    continue;
                }

                foreach ($pathItem as $method => $operationDef) {
                    if (!is_array($operationDef)) {
                        continue;
                    }

                    $requestBody = $operationDef['requestBody'] ?? null;
                    if (is_array($requestBody) && isset($requestBody['content']) && is_array($requestBody['content'])) {
                        foreach ($requestBody['content'] as $mediaType => $mediaDef) {
                            if (is_array($mediaDef) && isset($mediaDef['schema']) && is_array($mediaDef['schema'])) {
                                $violations = [
                                    ...$violations,
                                    ...self::findJsonSchemaViolations(
                                        $mediaDef['schema'],
                                        sprintf(
                                            'openapi.paths.%s.%s.requestBody.%s',
                                            (string) $routePath,
                                            (string) $method,
                                            (string) $mediaType,
                                        ),
                                    ),
                                ];
                            }
                        }
                    }

                    $responses = $operationDef['responses'] ?? null;
                    if (is_array($responses)) {
                        foreach ($responses as $statusCode => $responseDef) {
                            if (!is_array($responseDef) || !isset($responseDef['content']) || !is_array($responseDef['content'])) {
                                continue;
                            }

                            foreach ($responseDef['content'] as $mediaType => $mediaDef) {
                                if (is_array($mediaDef) && isset($mediaDef['schema']) && is_array($mediaDef['schema'])) {
                                    $violations = [
                                        ...$violations,
                                        ...self::findJsonSchemaViolations(
                                            $mediaDef['schema'],
                                            sprintf(
                                                'openapi.paths.%s.%s.responses.%s.%s',
                                                (string) $routePath,
                                                (string) $method,
                                                (string) $statusCode,
                                                (string) $mediaType,
                                            ),
                                        ),
                                    ];
                                }
                            }
                        }
                    }
                }
            }
        }

        return $violations;
    }

    /**
     * Recursively validates all PhrameCMS-owned keys in a decoded JSON payload.
     *
     * @param list<string> $opaqueMapKeys     Keys whose own name is validated as `snake_case`,
     *                                        but whose child map keys are dynamic/external (e.g.
     *                                        RFC 6901 JSON Pointers in `errors_by_path`).
     * @param list<string> $schemaSubtreeKeys Keys whose own name is validated as `snake_case`
     *                                        and whose array value is a JSON Schema validated
     *                                        via {@see findJsonSchemaViolations()}.
     * @param list<string> $ignoredPaths      Exact paths (e.g. `$.data.data` for freeform user
     *                                        config values or `$.data.entity.fields.metadata` for
     *                                        freeform user `json` field values) whose child keys are
     *                                        user-authored and intentionally ignored.
     *
     * @return list<string>
     */
    public static function findPayloadViolations(
        mixed $value,
        string $path = '$',
        array $opaqueMapKeys = ['errors_by_path'],
        array $schemaSubtreeKeys = [],
        array $ignoredPaths = [],
    ): array {
        if (!is_array($value)) {
            return [];
        }

        if (array_is_list($value)) {
            $violations = [];
            foreach ($value as $index => $item) {
                $itemPath = sprintf('%s[%d]', $path, $index);
                $violations = [
                    ...$violations,
                    ...self::findPayloadViolations(
                        $item,
                        $itemPath,
                        $opaqueMapKeys,
                        $schemaSubtreeKeys,
                        $ignoredPaths,
                    ),
                ];
            }

            return $violations;
        }

        $violations = [];

        foreach ($value as $key => $child) {
            $childPath = sprintf('%s.%s', $path, (string) $key);

            if (!is_string($key) || !self::isSnakeCase($key)) {
                $violations[] = $childPath;
            }

            if (in_array($childPath, $ignoredPaths, true)) {
                continue;
            }

            if (is_string($key) && in_array($key, $opaqueMapKeys, true)) {
                continue;
            }

            if (is_string($key) && in_array($key, $schemaSubtreeKeys, true)) {
                if (is_array($child)) {
                    $violations = [
                        ...$violations,
                        ...self::findJsonSchemaViolations($child, $childPath),
                    ];
                }

                continue;
            }

            $violations = [
                ...$violations,
                ...self::findPayloadViolations(
                    $child,
                    $childPath,
                    $opaqueMapKeys,
                    $schemaSubtreeKeys,
                    $ignoredPaths,
                ),
            ];
        }

        return $violations;
    }
}
