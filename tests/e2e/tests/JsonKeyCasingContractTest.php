<?php

declare(strict_types=1);

namespace PhrameCms\E2e\Tests;

use PhrameCms\Cli\ExitCode;
use PhrameCms\Core\Contract\ContainerBuilderInterface;
use PhrameCms\Core\Contract\ModuleInterface;
use PhrameCms\Core\Contract\OperationInterface;
use PhrameCms\Core\Operation\ExecutionContext;
use PhrameCms\Core\Operation\OperationMetadata;
use PhrameCms\Core\Operation\OperationRegistry;
use PhrameCms\Core\Operation\OperationRequest;
use PhrameCms\Core\Operation\OperationResult;
use PhrameCms\Core\Security\ActorType;
use PhrameCms\E2e\Tests\Support\E2eHarness;
use PhrameCms\E2e\Tests\Support\SnakeCaseKeyValidator;
use PhrameCms\User\Security\AuthenticatedActor;
use PHPUnit\Framework\TestCase;
use Psr\Container\ContainerInterface;

/**
 * Permanent cross-module JSON key-casing contract test across all 13 official
 * PhrameCMS modules (`phramecms/cms` E2E CI).
 *
 * Enforces that every PhrameCMS-owned JSON wire key matches `/\A[a-z][a-z0-9_]*\z/`
 * across:
 * - Every registered built-in `OperationInterface::metadata()` (`inputSchema` & `outputSchema`)
 * - All registered config schemas (`phrame://schema/config`)
 * - All MCP `tools/list` input schemas (including MCP-injected `dry_run`/`idempotency_key`)
 * - OpenAPI 3.1 PhrameCMS component schemas & inline path schemas
 * - CLI `--json` success, dry-run, describe, list, and error envelopes
 * - MCP error payloads (`isError: true` + JSON-RPC error `data`), tool results, and resources
 * - HTTP ProblemDetails (`401`/`403`/`404`/`405`/`422`) and JSON:API responses
 */
final class JsonKeyCasingContractTest extends TestCase
{
    public function testAllRegisteredOfficialOperationsMcpToolsAndConfigSchemasUseSnakeCasePropertyKeys(): void
    {
        $harness = new E2eHarness('memory');
        self::assertTrue($harness->kernel->isBooted());
        self::assertCount(13, $harness->kernel->modules());

        $operations = $harness->operationRegistry->all();
        self::assertGreaterThanOrEqual(50, count($operations));

        // 1. Walk every registered built-in OperationInterface::metadata() (inputSchema & outputSchema).
        $operationViolations = SnakeCaseKeyValidator::findOperationViolations($operations);
        self::assertSame(
            [],
            $operationViolations,
            'Found non-snake_case property key(s) in official OperationMetadata schemas: '
            . implode(', ', $operationViolations),
        );

        // 2. Walk every MCP tools/list inputSchema (verifies MCP-injected dry_run/idempotency_key
        //    while preserving MCP spec keys like inputSchema and annotations.readOnlyHint).
        $adminToken = $this->mintToken($harness, 'contract-admin', ['*']);

        $initRpc = $harness->mcpRequest('initialize', [], $adminToken, 'contract-init');
        $initResult = E2eHarness::requireStringMap($initRpc['result'] ?? null, 'initialize result');
        self::assertArrayHasKey('protocolVersion', $initResult);

        $toolsRpc = $harness->mcpRequest('tools/list', [], $adminToken, 'contract-tools-list');
        $toolsResult = E2eHarness::requireStringMap($toolsRpc['result'] ?? null, 'tools/list result');
        $tools = E2eHarness::requireMapList($toolsResult['tools'] ?? null, 'tools/list tools');
        self::assertCount(count($operations), $tools);

        $mcpSchemaViolations = [];
        foreach ($tools as $tool) {
            self::assertArrayHasKey('inputSchema', $tool);
            $toolName = is_string($tool['name'] ?? null) ? $tool['name'] : 'unknown';
            $inputSchema = E2eHarness::requireStringMap($tool['inputSchema'] ?? null, 'tool inputSchema');
            $mcpSchemaViolations = [
                ...$mcpSchemaViolations,
                ...SnakeCaseKeyValidator::findJsonSchemaViolations(
                    $inputSchema,
                    sprintf('mcp.tools.%s.inputSchema', $toolName),
                ),
            ];
        }
        self::assertSame(
            [],
            $mcpSchemaViolations,
            'Found non-snake_case property key(s) in MCP tools/list inputSchema: '
            . implode(', ', $mcpSchemaViolations),
        );

        // 3. Walk all registered ConfigSchemaRegistry schemas via phrame://schema/config.
        $resourcesRpc = $harness->mcpRequest('resources/list', [], $adminToken, 'contract-resources-list');
        $resourcesResult = E2eHarness::requireStringMap($resourcesRpc['result'] ?? null, 'resources/list result');
        $resources = E2eHarness::requireMapList($resourcesResult['resources'] ?? null, 'resources');
        self::assertNotEmpty($resources);
        self::assertArrayHasKey('mimeType', $resources[0]);

        $configSchemaPayload = $this->readMcpJsonResource($harness, 'phrame://schema/config', $adminToken, 'contract-cfg-schema');
        $configSchemas = E2eHarness::requireStringMap($configSchemaPayload['schemas'] ?? null, 'config schemas');
        self::assertNotEmpty($configSchemas);

        $configSchemaViolations = [];
        foreach ($configSchemas as $schemaName => $schemaDef) {
            if (is_array($schemaDef)) {
                $configSchemaViolations = [
                    ...$configSchemaViolations,
                    ...SnakeCaseKeyValidator::findJsonSchemaViolations(
                        $schemaDef,
                        sprintf('config.schema.%s', $schemaName),
                    ),
                ];
            }
        }
        self::assertSame(
            [],
            $configSchemaViolations,
            'Found non-snake_case property key(s) in registered config schemas: '
            . implode(', ', $configSchemaViolations),
        );
    }

    public function testOpenApi31ComponentAndPathSchemasUseSnakeCasePropertyKeys(): void
    {
        $harness = new E2eHarness('memory');
        $this->seedArticleSchema($harness);

        $response = $harness->httpRequest('GET', '/api/v1/openapi.json');
        self::assertSame(200, $response->getStatusCode());

        $openApi = E2eHarness::decodeJson($response);
        self::assertSame('3.1.0', $openApi['openapi'] ?? null);

        $components = E2eHarness::requireStringMap($openApi['components'] ?? null, 'openapi.components');
        $schemas = E2eHarness::requireStringMap($components['schemas'] ?? null, 'openapi.components.schemas');
        self::assertArrayHasKey('ProblemDetails', $schemas);
        self::assertArrayHasKey('ResourceObject', $schemas);
        self::assertArrayHasKey('JsonApiDocument', $schemas);
        self::assertArrayHasKey('content--article.Fields', $schemas);
        self::assertArrayHasKey('content--article.Resource', $schemas);
        self::assertArrayHasKey('content--article.Document', $schemas);
        self::assertArrayHasKey('content--article.CollectionDocument', $schemas);

        // Confirm external OpenAPI spec keywords (e.g. operationId) are present and ignored.
        $paths = E2eHarness::requireStringMap($openApi['paths'] ?? null, 'openapi.paths');
        $articleCollectionPath = E2eHarness::requireStringMap(
            $paths['/api/v1/content/content/article'] ?? null,
            'article collection path',
        );
        $articleGetOp = E2eHarness::requireStringMap($articleCollectionPath['get'] ?? null, 'article GET op');
        self::assertArrayHasKey('operationId', $articleGetOp);

        $violations = SnakeCaseKeyValidator::findOpenApiViolations($openApi);
        self::assertSame(
            [],
            $violations,
            'Found non-snake_case property key(s) in OpenAPI 3.1 schemas: ' . implode(', ', $violations),
        );
    }

    public function testCliJsonEnvelopesUseSnakeCaseKeys(): void
    {
        $harness = new E2eHarness('memory');

        // 1. modules:list --json
        $modulesCli = $harness->cliRun(['phrame', 'modules:list', '--json']);
        self::assertSame(ExitCode::Ok, $modulesCli['exitCode']);
        self::assertIsArray($modulesCli['json']);
        self::assertSame([], SnakeCaseKeyValidator::findPayloadViolations($modulesCli['json'], 'cli.modules:list'));

        // 2. op:list --json
        $opListCli = $harness->cliRun(['phrame', 'op:list', '--json']);
        self::assertSame(ExitCode::Ok, $opListCli['exitCode']);
        self::assertIsArray($opListCli['json']);
        self::assertSame([], SnakeCaseKeyValidator::findPayloadViolations($opListCli['json'], 'cli.op:list'));

        // 3. op:describe --json (envelope keys + embedded JSON Schemas)
        $opDescribeCli = $harness->cliRun(['phrame', 'op:describe', 'entity.create', '--json']);
        self::assertSame(ExitCode::Ok, $opDescribeCli['exitCode']);
        self::assertIsArray($opDescribeCli['json']);
        self::assertArrayHasKey('required_permissions', $opDescribeCli['json']);
        self::assertArrayHasKey('mutates_state', $opDescribeCli['json']);
        self::assertArrayHasKey('supports_dry_run', $opDescribeCli['json']);
        self::assertArrayHasKey('input_schema', $opDescribeCli['json']);
        self::assertArrayHasKey('output_schema', $opDescribeCli['json']);
        self::assertSame(
            [],
            SnakeCaseKeyValidator::findPayloadViolations(
                value: $opDescribeCli['json'],
                path: 'cli.op:describe',
                schemaSubtreeKeys: ['input_schema', 'output_schema'],
            ),
        );

        // 4. op:run dry-run success --json
        $dryRunCli = $harness->cliRun([
            'phrame',
            'op:run',
            'entity_type.create',
            '--input=' . json_encode(['id' => 'content', 'label' => 'Content'], JSON_THROW_ON_ERROR),
            '--dry-run',
            '--actor-id=cli-admin',
            '--actor-type=human',
            '--scopes=*',
            '--json',
        ]);
        self::assertSame(ExitCode::Ok, $dryRunCli['exitCode']);
        self::assertIsArray($dryRunCli['json']);
        self::assertTrue($dryRunCli['json']['dry_run'] ?? null);
        self::assertArrayHasKey('before_hash', $dryRunCli['json']);
        self::assertArrayHasKey('after_hash', $dryRunCli['json']);
        self::assertSame([], SnakeCaseKeyValidator::findPayloadViolations($dryRunCli['json'], 'cli.op:run.dry_run'));

        // 5. op:run config.set + config.get with a freeform user config map containing camelCase keys
        $configSetCli = $harness->cliRun([
            'phrame',
            'op:run',
            'config.set',
            '--input=' . json_encode([
                'name' => 'custom.freeform',
                'data' => ['userCustomCamelKey' => ['nestedCamel' => 'preserved']],
            ], JSON_THROW_ON_ERROR),
            '--actor-id=cli-admin',
            '--actor-type=human',
            '--scopes=*',
            '--json',
        ]);
        self::assertSame(ExitCode::Ok, $configSetCli['exitCode']);
        self::assertIsArray($configSetCli['json']);
        self::assertSame(
            [],
            SnakeCaseKeyValidator::findPayloadViolations(
                value: $configSetCli['json'],
                path: 'cli.op:run.config.set',
                ignoredPaths: [
                    'cli.op:run.config.set.data.diff.created[0].after',
                    'cli.op:run.config.set.diff.created[0].after',
                ],
            ),
        );

        $configGetCli = $harness->cliRun([
            'phrame',
            'op:run',
            'config.get',
            '--input=' . json_encode(['name' => 'custom.freeform'], JSON_THROW_ON_ERROR),
            '--actor-id=cli-admin',
            '--actor-type=human',
            '--scopes=*',
            '--json',
        ]);
        self::assertSame(ExitCode::Ok, $configGetCli['exitCode']);
        self::assertIsArray($configGetCli['json']);
        $configGetData = E2eHarness::requireStringMap($configGetCli['json']['data'] ?? null, 'config.get data');
        $userConfigBlob = E2eHarness::requireStringMap($configGetData['data'] ?? null, 'user config blob');
        self::assertSame(['nestedCamel' => 'preserved'], $userConfigBlob['userCustomCamelKey'] ?? null);
        self::assertSame(
            [],
            SnakeCaseKeyValidator::findPayloadViolations(
                value: $configGetCli['json'],
                path: 'cli.op:run.config.get',
                ignoredPaths: ['cli.op:run.config.get.data.data'],
            ),
        );

        // 6. op:run validation error --json
        $validationErrCli = $harness->cliRun([
            'phrame',
            'op:run',
            'entity_type.create',
            '--input={}',
            '--actor-id=cli-admin',
            '--actor-type=human',
            '--scopes=*',
            '--json',
        ]);
        self::assertSame(ExitCode::ValidationError, $validationErrCli['exitCode']);
        self::assertIsArray($validationErrCli['json']);
        self::assertFalse($validationErrCli['json']['ok'] ?? null);
        self::assertSame(ExitCode::ValidationError->value, $validationErrCli['json']['exit_code'] ?? null);
        $validationError = E2eHarness::requireStringMap($validationErrCli['json']['error'] ?? null, 'cli validation error');
        $validationBody = E2eHarness::requireStringMap($validationError['validation'] ?? null, 'cli validation body');
        self::assertArrayHasKey('errors_by_path', $validationBody);
        self::assertArrayNotHasKey('errorsByPath', $validationBody);
        self::assertSame(
            [],
            SnakeCaseKeyValidator::findPayloadViolations($validationErrCli['json'], 'cli.op:run.validation_error'),
        );

        // 7. op:run authorization denied --json
        $authErrCli = $harness->cliRun([
            'phrame',
            'op:run',
            'entity_type.create',
            '--input=' . json_encode(['id' => 'blocked', 'label' => 'Blocked'], JSON_THROW_ON_ERROR),
            '--actor-id=cli-agent',
            '--actor-type=agent',
            '--scopes=schema.read',
            '--json',
        ]);
        self::assertSame(ExitCode::AuthorizationDenied, $authErrCli['exitCode']);
        self::assertIsArray($authErrCli['json']);
        self::assertSame(ExitCode::AuthorizationDenied->value, $authErrCli['json']['exit_code'] ?? null);
        self::assertSame(
            [],
            SnakeCaseKeyValidator::findPayloadViolations($authErrCli['json'], 'cli.op:run.auth_error'),
        );

        // 8. op:run unknown operation --json
        $notFoundCli = $harness->cliRun(['phrame', 'op:run', 'unknown.operation', '--json']);
        self::assertSame(ExitCode::NotFound, $notFoundCli['exitCode']);
        self::assertIsArray($notFoundCli['json']);
        self::assertSame(ExitCode::NotFound->value, $notFoundCli['json']['exit_code'] ?? null);
        self::assertSame(
            [],
            SnakeCaseKeyValidator::findPayloadViolations($notFoundCli['json'], 'cli.op:run.not_found'),
        );

        // 9. log:tail --json
        $logTailCli = $harness->cliRun(['phrame', 'log:tail', '--json']);
        self::assertSame(ExitCode::Ok, $logTailCli['exitCode']);
        self::assertIsArray($logTailCli['json']);
        self::assertSame([], SnakeCaseKeyValidator::findPayloadViolations($logTailCli['json'], 'cli.log:tail'));
    }

    public function testMcpErrorAndRuntimePayloadsAndHttpProblemDetailsUseSnakeCaseKeys(): void
    {
        $harness = new E2eHarness('memory');
        $this->seedArticleSchema($harness);

        $adminToken = $this->mintToken($harness, 'mcp-contract-admin', ['*']);
        $limitedToken = $this->mintToken($harness, 'mcp-contract-limited', ['schema.read', 'proposal.create', 'proposal.read', 'propose.config.admin.settings.write']);

        // 1. MCP validation error payload (isError: true, errors_by_path present, errorsByPath absent)
        $mcpValidationErr = $harness->mcpCallTool('entity_type.create', [], $adminToken, 'err-validation');
        self::assertTrue($mcpValidationErr['isError']);
        self::assertArrayHasKey('errors_by_path', $mcpValidationErr['payload']);
        self::assertArrayNotHasKey('errorsByPath', $mcpValidationErr['payload']);
        self::assertSame(
            [],
            SnakeCaseKeyValidator::findPayloadViolations($mcpValidationErr['payload'], 'mcp.error.validation'),
        );

        // 2. MCP authorization denied error payload
        $mcpAuthErr = $harness->mcpCallTool(
            'entity_type.create',
            ['id' => 'denied', 'label' => 'Denied'],
            $limitedToken,
            'err-auth',
        );
        self::assertTrue($mcpAuthErr['isError']);
        self::assertArrayHasKey('actor_id', $mcpAuthErr['payload']);
        self::assertArrayHasKey('required_permissions', $mcpAuthErr['payload']);
        self::assertSame(
            [],
            SnakeCaseKeyValidator::findPayloadViolations($mcpAuthErr['payload'], 'mcp.error.auth'),
        );

        // 3. MCP domain CoreException error payload (e.g. proposal.get for missing proposal)
        $mcpDomainErr = $harness->mcpCallTool(
            'proposal.get',
            ['id' => 'prop_missing_000000000000000000000000'],
            $adminToken,
            'err-domain',
        );
        self::assertTrue($mcpDomainErr['isError']);
        self::assertSame('operation_failed', $mcpDomainErr['payload']['error'] ?? null);
        self::assertSame(
            [],
            SnakeCaseKeyValidator::findPayloadViolations($mcpDomainErr['payload'], 'mcp.error.domain'),
        );

        // 4. MCP JSON-RPC protocol errors (unknown tool -32602, unauthorized resource -32003)
        $mcpUnknownTool = $harness->mcpRequest(
            'tools/call',
            ['name' => 'nonexistent_tool', 'arguments' => (object) []],
            $adminToken,
            'err-unknown-tool',
        );
        $mcpUnknownToolError = E2eHarness::requireStringMap($mcpUnknownTool['error'] ?? null, 'unknown tool rpc error');
        self::assertSame(
            [],
            SnakeCaseKeyValidator::findPayloadViolations($mcpUnknownToolError, 'mcp.rpc_error.unknown_tool'),
        );

        $mcpDeniedResource = $harness->mcpRequest(
            'resources/read',
            ['uri' => 'phrame://audit/recent'],
            $limitedToken,
            'err-denied-resource',
        );
        $mcpDeniedResourceError = E2eHarness::requireStringMap($mcpDeniedResource['error'] ?? null, 'denied resource rpc error');
        self::assertSame(
            [],
            SnakeCaseKeyValidator::findPayloadViolations($mcpDeniedResourceError, 'mcp.rpc_error.denied_resource'),
        );

        // 5. MCP success payloads with freeform user `json` field containing camelCase keys
        $createEntity = $harness->mcpCallTool(
            'entity.create',
            [
                'entity_type' => 'content',
                'bundle' => 'article',
                'fields' => [
                    'title' => 'Snake Case Contract Article',
                    'slug' => 'snake-case-contract-article',
                    'metadata' => [
                        'userCamelCaseKey' => ['deepCamelFlag' => true],
                    ],
                ],
                'log_message' => 'Seed contract article',
            ],
            $adminToken,
            'ok-entity-create',
        );
        self::assertFalse($createEntity['isError']);
        self::assertSame(
            [],
            SnakeCaseKeyValidator::findPayloadViolations(
                value: $createEntity['payload'],
                path: 'mcp.ok.entity_create',
                ignoredPaths: ['mcp.ok.entity_create.data.entity.fields.metadata'],
            ),
        );

        $createdEntityData = E2eHarness::requireStringMap($createEntity['payload']['data'] ?? null, 'entity.create data');
        $createdEntity = E2eHarness::requireStringMap($createdEntityData['entity'] ?? null, 'created entity');
        $articleId = $createdEntity['id'] ?? null;
        self::assertIsString($articleId);

        // Verify freeform user JSON field preserved camelCase keys untouched (never rewritten by OperationBus).
        $entityFields = E2eHarness::requireStringMap($createdEntity['fields'] ?? null, 'entity fields');
        $entityMeta = E2eHarness::requireStringMap($entityFields['metadata'] ?? null, 'entity metadata');
        self::assertSame(['deepCamelFlag' => true], $entityMeta['userCamelCaseKey'] ?? null);

        // 6. Proposal payload + MCP resources (audit, proposals, logs)
        $proposalCreate = $harness->mcpCallTool(
            'proposal.create',
            [
                'operation' => 'config.set',
                'input' => [
                    'name' => 'admin.settings',
                    'data' => [
                        'theme' => 'default',
                        'brand_name' => 'Contract Studio',
                    ],
                ],
                'reason' => 'Contract test proposal',
            ],
            $limitedToken,
            'ok-proposal-create',
        );
        self::assertFalse($proposalCreate['isError']);
        self::assertSame(
            [],
            SnakeCaseKeyValidator::findPayloadViolations($proposalCreate['payload'], 'mcp.ok.proposal_create'),
        );

        foreach (['phrame://audit/recent', 'phrame://proposals/pending', 'phrame://proposals/recent', 'phrame://logs/recent'] as $uri) {
            $resourcePayload = $this->readMcpJsonResource($harness, $uri, $adminToken, 'res-' . $uri);
            self::assertSame(
                [],
                SnakeCaseKeyValidator::findPayloadViolations($resourcePayload, 'mcp.resource.' . $uri),
                sprintf('Found non-snake_case key(s) in MCP resource "%s".', $uri),
            );
        }

        // 7. HTTP ProblemDetails (405 allowed_methods, 422 errors_by_path, 401, 403, 404) & JSON:API responses
        $resp405 = $harness->httpRequest('DELETE', '/api/v1/openapi.json');
        self::assertSame(405, $resp405->getStatusCode());
        $doc405 = E2eHarness::decodeJson($resp405);
        self::assertArrayHasKey('allowed_methods', $doc405);
        self::assertArrayNotHasKey('allowedMethods', $doc405);
        self::assertSame([], SnakeCaseKeyValidator::findPayloadViolations($doc405, 'http.problem.405'));

        $resp422 = $harness->httpRequest(
            'POST',
            '/api/v1/content/content/article',
            $adminToken,
            ['data' => ['type' => 'content--article', 'attributes' => []]],
        );
        self::assertSame(422, $resp422->getStatusCode());
        $doc422 = E2eHarness::decodeJson($resp422);
        self::assertArrayHasKey('errors_by_path', $doc422);
        self::assertArrayNotHasKey('errorsByPath', $doc422);
        self::assertSame([], SnakeCaseKeyValidator::findPayloadViolations($doc422, 'http.problem.422'));

        $resp401 = $harness->httpRequest('GET', '/api/v1/schema');
        self::assertSame(401, $resp401->getStatusCode());
        self::assertSame([], SnakeCaseKeyValidator::findPayloadViolations(E2eHarness::decodeJson($resp401), 'http.problem.401'));

        $resp403 = $harness->httpRequest('PUT', '/api/v1/config/site.settings', $limitedToken, ['data' => ['site_name' => 'No']]);
        self::assertSame(403, $resp403->getStatusCode());
        self::assertSame([], SnakeCaseKeyValidator::findPayloadViolations(E2eHarness::decodeJson($resp403), 'http.problem.403'));

        $resp404 = $harness->httpRequest('GET', '/api/v1/content/content/article/nonexistent-id', $adminToken);
        self::assertSame(404, $resp404->getStatusCode());
        self::assertSame([], SnakeCaseKeyValidator::findPayloadViolations(E2eHarness::decodeJson($resp404), 'http.problem.404'));

        $articleResp = $harness->httpRequest('GET', sprintf('/api/v1/content/content/article/%s', $articleId), $adminToken);
        self::assertSame(200, $articleResp->getStatusCode());
        self::assertSame(
            [],
            SnakeCaseKeyValidator::findPayloadViolations(
                value: E2eHarness::decodeJson($articleResp),
                path: 'http.jsonapi.article',
                ignoredPaths: ['http.jsonapi.article.data.attributes.metadata'],
            ),
        );

        $revisionsResp = $harness->httpRequest('GET', sprintf('/api/v1/content/content/article/%s/revisions', $articleId), $adminToken);
        self::assertSame(200, $revisionsResp->getStatusCode());
        self::assertSame(
            [],
            SnakeCaseKeyValidator::findPayloadViolations(
                value: E2eHarness::decodeJson($revisionsResp),
                path: 'http.jsonapi.revisions',
                ignoredPaths: ['http.jsonapi.revisions.data[0].attributes.fields.metadata'],
            ),
        );
    }

    public function testContractValidatorFailsWhenAnyOperationOrPayloadIntroducesCamelCaseKeys(): void
    {
        // 1. Register a synthetic operation with camelCase inputSchema and nested outputSchema keys
        //    in a live booted Kernel and prove the exact operation audit catches both violations.
        $camelCaseProbeModule = new class implements ModuleInterface {
            public function name(): string
            {
                return 'test.camel_case_contract_probe';
            }

            /** @return list<string> */
            public function dependencies(): array
            {
                return [];
            }

            public function register(ContainerBuilderInterface $builder): void
            {
                $builder->singleton(
                    'test.camel_case_contract_probe.op',
                    static fn(): OperationInterface => new class implements OperationInterface {
                        public function metadata(): OperationMetadata
                        {
                            return new OperationMetadata(
                                name: 'test.camel_case_probe',
                                description: 'Synthetic regression probe for camelCase property detection.',
                                inputSchema: [
                                    'type' => 'object',
                                    'required' => ['badInputKey'],
                                    'properties' => [
                                        'valid_key' => ['type' => 'string', 'minLength' => 1],
                                        'badInputKey' => ['type' => 'string', 'maxLength' => 64],
                                    ],
                                    'additionalProperties' => false,
                                ],
                                outputSchema: [
                                    'type' => 'object',
                                    'properties' => [
                                        'entries' => [
                                            'type' => 'array',
                                            'items' => [
                                                'type' => 'object',
                                                'properties' => [
                                                    'badOutputKey' => ['type' => 'string'],
                                                ],
                                            ],
                                        ],
                                    ],
                                ],
                                requiredPermissions: [],
                                mutatesState: false,
                                supportsDryRun: false,
                            );
                        }

                        /** @param array<string, mixed> $input */
                        public function execute(array $input, ExecutionContext $context): OperationResult
                        {
                            return new OperationResult(data: ['entries' => []], dryRun: false);
                        }
                    },
                    [OperationRegistry::OPERATION_TAG],
                );
            }

            public function boot(ContainerInterface $container): void {}
        };

        $harness = new E2eHarness('memory', [$camelCaseProbeModule]);
        $operationViolations = SnakeCaseKeyValidator::findOperationViolations($harness->operationRegistry->all());

        self::assertContains('op:test.camel_case_probe.inputSchema.properties.badInputKey', $operationViolations);
        self::assertContains('op:test.camel_case_probe.inputSchema.required[badInputKey]', $operationViolations);
        self::assertContains(
            'op:test.camel_case_probe.outputSchema.properties.entries.items.properties.badOutputKey',
            $operationViolations,
        );
        self::assertCount(3, $operationViolations);

        // 2. OpenAPI schema regression detection (camelCase property caught; OpenAPI operationId/minLength ignored)
        $openApiViolations = SnakeCaseKeyValidator::findOpenApiViolations([
            'openapi' => '3.1.0',
            'paths' => [
                '/api/v1/example' => [
                    'get' => [
                        'operationId' => 'getExample',
                        'responses' => [
                            '200' => [
                                'content' => [
                                    'application/json' => [
                                        'schema' => [
                                            'type' => 'object',
                                            'properties' => [
                                                'allowed_key' => ['type' => 'string', 'minLength' => 1],
                                                'camelInlineKey' => ['type' => 'string'],
                                            ],
                                            'additionalProperties' => false,
                                        ],
                                    ],
                                ],
                            ],
                        ],
                    ],
                ],
            ],
            'components' => [
                'schemas' => [
                    'ProblemDetails' => [
                        'type' => 'object',
                        'properties' => [
                            'allowedMethods' => ['type' => 'array', 'items' => ['type' => 'string']],
                        ],
                    ],
                ],
            ],
        ]);
        self::assertSame(
            [
                'openapi.components.schemas.ProblemDetails.properties.allowedMethods',
                'openapi.paths./api/v1/example.get.responses.200.application/json.properties.camelInlineKey',
            ],
            $openApiViolations,
        );

        // 3. CLI & MCP payload regression detection + exemption verification
        $payloadViolations = SnakeCaseKeyValidator::findPayloadViolations(
            value: [
                'ok' => false,
                'exitCode' => 2,
                'errors_by_path' => [
                    '/fields/userCamelField' => ['Must not fail on RFC 6901 pointer keys.'],
                ],
                'errorsByPath' => [],
                'user_blob' => [
                    'freeformUserCamelKey' => ['nestedCamel' => 1],
                ],
            ],
            path: '$',
            ignoredPaths: ['$.user_blob'],
        );
        self::assertSame(['$.exitCode', '$.errorsByPath'], $payloadViolations);
    }

    /**
     * @param list<string> $scopes
     */
    private function mintToken(E2eHarness $harness, string $name, array $scopes): string
    {
        $bootstrapAdmin = new AuthenticatedActor('bootstrap-admin', ActorType::Human, ['*']);

        $result = $harness->operationBus->execute(new OperationRequest(
            operation: 'agent_token.create',
            input: [
                'name' => $name,
                'scopes' => $scopes,
            ],
            context: new ExecutionContext($bootstrapAdmin, 'corr-contract-tok-' . $name),
        ));

        $plaintext = $result->data['plaintext_token'] ?? null;
        self::assertIsString($plaintext);

        return $plaintext;
    }

    private function seedArticleSchema(E2eHarness $harness): void
    {
        $admin = new AuthenticatedActor('bootstrap-admin', ActorType::Human, ['*']);

        $harness->operationBus->execute(new OperationRequest(
            operation: 'entity_type.create',
            input: ['id' => 'content', 'label' => 'Content'],
            context: new ExecutionContext($admin, 'corr-contract-type'),
        ));
        $harness->operationBus->execute(new OperationRequest(
            operation: 'bundle.create',
            input: [
                'entity_type' => 'content',
                'id' => 'article',
                'label' => 'Article',
                'default_state' => 'draft',
            ],
            context: new ExecutionContext($admin, 'corr-contract-bundle'),
        ));

        foreach (
            [
                ['name' => 'title', 'type' => 'string', 'cardinality' => 1, 'label' => 'Title', 'required' => true],
                ['name' => 'slug', 'type' => 'slug', 'cardinality' => 1, 'label' => 'Slug', 'required' => true],
                ['name' => 'body', 'type' => 'text', 'cardinality' => 1, 'label' => 'Body', 'required' => false],
                ['name' => 'metadata', 'type' => 'json', 'cardinality' => 1, 'label' => 'Metadata', 'required' => false],
                ['name' => 'tags', 'type' => 'string', 'cardinality' => -1, 'label' => 'Tags', 'required' => false],
            ] as $index => $field
        ) {
            $harness->operationBus->execute(new OperationRequest(
                operation: 'field_storage.create',
                input: [
                    'entity_type' => 'content',
                    'name' => $field['name'],
                    'type' => $field['type'],
                    'cardinality' => $field['cardinality'],
                ],
                context: new ExecutionContext($admin, 'corr-contract-storage-' . $index),
            ));
            $harness->operationBus->execute(new OperationRequest(
                operation: 'field_instance.attach',
                input: [
                    'entity_type' => 'content',
                    'bundle' => 'article',
                    'field_name' => $field['name'],
                    'label' => $field['label'],
                    'required' => $field['required'],
                ],
                context: new ExecutionContext($admin, 'corr-contract-instance-' . $index),
            ));
        }
    }

    /**
     * @return array<string, mixed>
     */
    private function readMcpJsonResource(
        E2eHarness $harness,
        string $uri,
        string $bearerToken,
        string $id,
    ): array {
        $rpc = $harness->mcpRequest(
            method: 'resources/read',
            params: ['uri' => $uri],
            bearerToken: $bearerToken,
            id: $id,
        );
        self::assertArrayHasKey('result', $rpc);
        $result = E2eHarness::requireStringMap($rpc['result'], 'MCP resources/read result');
        $contents = E2eHarness::requireMapList($result['contents'] ?? null, 'MCP resource contents');
        self::assertCount(1, $contents);
        $text = $contents[0]['text'] ?? null;
        self::assertIsString($text);

        $decoded = json_decode($text, true, 512, JSON_THROW_ON_ERROR);

        return E2eHarness::requireStringMap($decoded, 'MCP resource JSON payload');
    }
}
