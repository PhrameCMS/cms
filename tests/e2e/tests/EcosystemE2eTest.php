<?php

declare(strict_types=1);

namespace PhrameCms\E2e\Tests;

use PhrameCms\Admin\AdminModule;
use PhrameCms\Api\ApiModule;
use PhrameCms\Cli\CliModule;
use PhrameCms\Cli\ExitCode;
use PhrameCms\Config\ConfigModule;
use PhrameCms\Core\Operation\ExecutionContext;
use PhrameCms\Core\Operation\OperationRequest;
use PhrameCms\Core\Security\ActorType;
use PhrameCms\Database\DatabaseModule;
use PhrameCms\Database\Driver\DbalConnection;
use PhrameCms\Database\Driver\InMemoryConnection;
use PhrameCms\Database\Schema\SchemaInstallRunner;
use PhrameCms\E2e\Tests\Support\E2eDatabaseConfig;
use PhrameCms\E2e\Tests\Support\E2eHarness;
use PhrameCms\Entity\EntityModule;
use PhrameCms\Form\FormModule;
use PhrameCms\Logging\LoggingModule;
use PhrameCms\Mcp\McpModule;
use PhrameCms\Proposal\ProposalModule;
use PhrameCms\Routing\RoutingModule;
use PhrameCms\Theme\ThemeModule;
use PhrameCms\User\Security\AuthenticatedActor;
use PhrameCms\User\UserModule;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class EcosystemE2eTest extends TestCase
{
    private ?string $externalDsn = null;

    private ?E2eHarness $activeHarness = null;

    protected function tearDown(): void
    {
        if ($this->activeHarness !== null) {
            while ($this->activeHarness->connection->inTransaction()) {
                $this->activeHarness->connection->rollback();
            }
            $this->activeHarness = null;
        }

        if ($this->externalDsn !== null) {
            E2eDatabaseConfig::resetDatabase($this->externalDsn);
            $this->externalDsn = null;
        }

        parent::tearDown();
    }

    /**
     * @return iterable<string, array{dsn: string, expectedDriver: string}>
     */
    public static function connectionProvider(): iterable
    {
        return E2eDatabaseConfig::connectionProvider();
    }

    #[DataProvider('connectionProvider')]
    public function testFullEcosystemEndToEndWorkflow(string $dsn, string $expectedDriver): void
    {
        E2eDatabaseConfig::assertDriverAvailable($dsn, $expectedDriver);
        E2eDatabaseConfig::resetDatabase($dsn);
        if (E2eDatabaseConfig::isExternalDsn($dsn)) {
            $this->externalDsn = $dsn;
        }

        // =========================================================================
        // Scenario 1: Boot all 14 packages (Core + 13 modules) & verify CLI discovery
        // =========================================================================
        $harness = new E2eHarness($dsn);
        $this->activeHarness = $harness;
        self::assertTrue($harness->kernel->isBooted());

        if ($expectedDriver === 'in_memory') {
            self::assertInstanceOf(InMemoryConnection::class, $harness->connection);
        } else {
            self::assertInstanceOf(DbalConnection::class, $harness->connection);
            self::assertSame($expectedDriver, $harness->connection->driverName());
        }

        // Verify idempotent SchemaInstallRunner across all schema-owning modules (config, user, entity, proposal).
        $schemaRunner = $harness->kernel->container()->get(SchemaInstallRunner::class);
        self::assertInstanceOf(SchemaInstallRunner::class, $schemaRunner);
        $firstInstall = $schemaRunner->installAll();
        self::assertNotEmpty($firstInstall->installers);
        self::assertNotEmpty($firstInstall->tables);
        $secondInstall = $schemaRunner->installAll();
        self::assertSame($firstInstall->installers, $secondInstall->installers);
        self::assertSame($firstInstall->tables, $secondInstall->tables);
        foreach ($schemaRunner->status() as $moduleStatus) {
            self::assertTrue($moduleStatus['installed']);
        }

        $bootedModuleClasses = array_map(
            static fn(object $module): string => $module::class,
            $harness->kernel->modules(),
        );
        self::assertCount(13, $bootedModuleClasses);
        self::assertContains(LoggingModule::class, $bootedModuleClasses);
        self::assertContains(DatabaseModule::class, $bootedModuleClasses);
        self::assertContains(ConfigModule::class, $bootedModuleClasses);
        self::assertContains(RoutingModule::class, $bootedModuleClasses);
        self::assertContains(UserModule::class, $bootedModuleClasses);
        self::assertContains(EntityModule::class, $bootedModuleClasses);
        self::assertContains(ThemeModule::class, $bootedModuleClasses);
        self::assertContains(FormModule::class, $bootedModuleClasses);
        self::assertContains(ApiModule::class, $bootedModuleClasses);
        self::assertContains(McpModule::class, $bootedModuleClasses);
        self::assertContains(CliModule::class, $bootedModuleClasses);
        self::assertContains(ProposalModule::class, $bootedModuleClasses);
        self::assertContains(AdminModule::class, $bootedModuleClasses);

        $modulesCli = $harness->cliRun(['phrame', 'modules:list', '--json']);
        self::assertSame(ExitCode::Ok, $modulesCli['exitCode']);
        $moduleEntries = E2eHarness::requireMapList($modulesCli['json'], 'modules:list json');
        self::assertCount(13, $moduleEntries);

        $opListCli = $harness->cliRun(['phrame', 'op:list', '--json']);
        self::assertSame(ExitCode::Ok, $opListCli['exitCode']);
        $opEntries = E2eHarness::requireMapList($opListCli['json'], 'op:list json');
        $cliOpNames = array_column($opEntries, 'name');
        self::assertContains('entity.create', $cliOpNames);
        self::assertContains('config.rollback', $cliOpNames);
        self::assertContains('agent_token.create', $cliOpNames);
        self::assertContains('proposal.create', $cliOpNames);
        self::assertContains('log.list', $cliOpNames);
        self::assertContains('log.prune', $cliOpNames);
        self::assertContains('entity.create', $harness->registeredOperationNames());
        self::assertContains('config.rollback', $harness->registeredOperationNames());
        self::assertContains('agent_token.create', $harness->registeredOperationNames());
        self::assertContains('proposal.create', $harness->registeredOperationNames());
        self::assertContains('log.list', $harness->registeredOperationNames());
        self::assertContains('log.prune', $harness->registeredOperationNames());

        // =========================================================================
        // Scenario 2: AI Agent RBAC & Scoping (Admin role + draft-writer token)
        // =========================================================================
        $bootstrapAdmin = new AuthenticatedActor('bootstrap-admin', ActorType::Human, ['*']);

        $roleResult = $harness->operationBus->execute(new OperationRequest(
            operation: 'role.create',
            input: [
                'name' => 'admin',
                'label' => 'Administrator',
                'permissions' => ['*'],
            ],
            context: new ExecutionContext($bootstrapAdmin, 'corr-role'),
        ));
        $adminRole = E2eHarness::requireStringMap($roleResult->data['role'], 'admin role');
        $adminRoleId = $adminRole['id'];
        self::assertIsString($adminRoleId);

        $userResult = $harness->operationBus->execute(new OperationRequest(
            operation: 'user.create',
            input: [
                'username' => 'editorial_admin',
                'email' => 'admin@phramecms.test',
                'role_ids' => [$adminRoleId],
            ],
            context: new ExecutionContext($bootstrapAdmin, 'corr-user'),
        ));
        $adminUser = E2eHarness::requireStringMap($userResult->data['user'], 'admin user');
        $adminUserId = $adminUser['id'];
        self::assertIsString($adminUserId);

        // Act as the real database-backed human admin user (resolved via RbacPolicyEnforcer + RoleRepository).
        $adminHumanActor = new AuthenticatedActor($adminUserId, ActorType::Human);

        $adminTokenResult = $harness->operationBus->execute(new OperationRequest(
            operation: 'agent_token.create',
            input: [
                'name' => 'admin-bot',
                'scopes' => ['*'],
                'on_behalf_of' => $adminUserId,
            ],
            context: new ExecutionContext($adminHumanActor, 'corr-tok-admin'),
        ));
        $adminPlaintextToken = $adminTokenResult->data['plaintext_token'] ?? null;
        self::assertIsString($adminPlaintextToken);

        $draftWriterTokenResult = $harness->operationBus->execute(new OperationRequest(
            operation: 'agent_token.create',
            input: [
                'name' => 'draft-writer',
                'scopes' => [
                    'schema.read',
                    'entity.content.article.read',
                    'entity.content.article.create',
                ],
                'on_behalf_of' => $adminUserId,
            ],
            context: new ExecutionContext($adminHumanActor, 'corr-tok-writer'),
        ));
        $draftWriterTokenMeta = E2eHarness::requireStringMap($draftWriterTokenResult->data['token'], 'draft-writer token');
        $draftWriterTokenId = $draftWriterTokenMeta['id'];
        self::assertIsString($draftWriterTokenId);
        $draftWriterPlaintextToken = $draftWriterTokenResult->data['plaintext_token'] ?? null;
        self::assertIsString($draftWriterPlaintextToken);

        // Unauthenticated requests to protected endpoints are rejected with 401.
        $unauthResp = $harness->httpRequest('GET', '/api/v1/schema');
        self::assertSame(401, $unauthResp->getStatusCode());

        // draft-writer CANNOT create entity types or bundles via MCP even with onBehalfOf=$adminUserId.
        $deniedBundleMcp = $harness->mcpCallTool(
            toolName: 'bundle.create',
            arguments: [
                'entity_type' => 'content',
                'id' => 'article',
                'label' => 'Article',
            ],
            bearerToken: $draftWriterPlaintextToken,
            id: 'deny-bundle-1',
        );
        self::assertTrue($deniedBundleMcp['isError']);
        self::assertSame('authorization_denied', $deniedBundleMcp['payload']['error']);

        // draft-writer CANNOT mutate config via REST API (403 ProblemDetails).
        $deniedConfigResp = $harness->httpRequest(
            method: 'PUT',
            uri: '/api/v1/config/site.unauthorized',
            bearerToken: $draftWriterPlaintextToken,
            body: ['data' => ['blocked' => true]],
        );
        self::assertSame(403, $deniedConfigResp->getStatusCode());
        self::assertSame('application/problem+json', $deniedConfigResp->getHeaderLine('Content-Type'));

        // draft-writer CANNOT read phrame://audit/recent via MCP (JSON-RPC authorization error -32003).
        $deniedAuditMcp = $harness->mcpRequest(
            method: 'resources/read',
            params: ['uri' => 'phrame://audit/recent'],
            bearerToken: $draftWriterPlaintextToken,
            id: 'deny-audit-1',
        );
        self::assertArrayHasKey('error', $deniedAuditMcp);
        $auditRpcError = E2eHarness::requireStringMap($deniedAuditMcp['error'], 'audit rpc error');
        self::assertSame(-32003, $auditRpcError['code']);

        // =========================================================================
        // Scenario 3: Dynamic Schema via MCP (Dry-Run -> Live)
        // =========================================================================
        $initRpc = $harness->mcpRequest('initialize', [], $adminPlaintextToken, 'init-1');
        $initResult = E2eHarness::requireStringMap($initRpc['result'] ?? null, 'initialize result');
        self::assertArrayHasKey('capabilities', $initResult);

        // Dry-run entity_type.create must preview diff without persisting.
        $typeDryRun = $harness->mcpCallTool(
            toolName: 'entity_type.create',
            arguments: [
                'id' => 'content',
                'label' => 'Content',
                'description' => 'Editorial content types',
                'dry_run' => true,
            ],
            bearerToken: $adminPlaintextToken,
            id: 'schema-1',
        );
        self::assertFalse($typeDryRun['isError']);
        self::assertTrue($typeDryRun['payload']['dry_run']);

        // Live entity_type.create
        $typeLive = $harness->mcpCallTool(
            toolName: 'entity_type.create',
            arguments: [
                'id' => 'content',
                'label' => 'Content',
                'description' => 'Editorial content types',
            ],
            bearerToken: $adminPlaintextToken,
            id: 'schema-2',
        );
        self::assertFalse($typeLive['isError']);
        self::assertFalse($typeLive['payload']['dry_run']);

        // Dry-run bundle.create must leave /api/v1/schema/entities/content empty.
        $bundleDryRun = $harness->mcpCallTool(
            toolName: 'bundle.create',
            arguments: [
                'entity_type' => 'content',
                'id' => 'article',
                'label' => 'Article',
                'default_state' => 'draft',
                'dry_run' => true,
            ],
            bearerToken: $adminPlaintextToken,
            id: 'schema-3',
        );
        self::assertFalse($bundleDryRun['isError']);
        self::assertTrue($bundleDryRun['payload']['dry_run']);

        $schemaBeforeBundle = $harness->httpRequest('GET', '/api/v1/schema/entities/content', $draftWriterPlaintextToken);
        self::assertSame(200, $schemaBeforeBundle->getStatusCode());
        $schemaBeforeData = E2eHarness::decodeJson($schemaBeforeBundle);
        self::assertSame([], $schemaBeforeData['data']);

        // Live bundle.create
        $bundleLive = $harness->mcpCallTool(
            toolName: 'bundle.create',
            arguments: [
                'entity_type' => 'content',
                'id' => 'article',
                'label' => 'Article',
                'description' => 'News and engineering articles',
                'default_state' => 'draft',
            ],
            bearerToken: $adminPlaintextToken,
            id: 'schema-4',
        );
        self::assertFalse($bundleLive['isError']);
        self::assertFalse($bundleLive['payload']['dry_run']);

        // Create Drupal-style field storages: title (string), slug (slug), body (text), tags (string, cardinality -1).
        $titleStorageDryRun = $harness->mcpCallTool(
            toolName: 'field_storage.create',
            arguments: [
                'entity_type' => 'content',
                'name' => 'title',
                'type' => 'string',
                'cardinality' => 1,
                'dry_run' => true,
            ],
            bearerToken: $adminPlaintextToken,
            id: 'schema-5',
        );
        self::assertFalse($titleStorageDryRun['isError']);
        self::assertTrue($titleStorageDryRun['payload']['dry_run']);

        $fieldStorages = [
            ['name' => 'title', 'type' => 'string', 'cardinality' => 1],
            ['name' => 'slug', 'type' => 'slug', 'cardinality' => 1],
            ['name' => 'body', 'type' => 'text', 'cardinality' => 1],
            ['name' => 'tags', 'type' => 'string', 'cardinality' => -1],
        ];
        foreach ($fieldStorages as $idx => $storage) {
            $res = $harness->mcpCallTool(
                toolName: 'field_storage.create',
                arguments: [
                    'entity_type' => 'content',
                    'name' => $storage['name'],
                    'type' => $storage['type'],
                    'cardinality' => $storage['cardinality'],
                ],
                bearerToken: $adminPlaintextToken,
                id: 'storage-' . $idx,
            );
            self::assertFalse($res['isError']);
            self::assertFalse($res['payload']['dry_run']);
        }

        // Attach field instances to content.article.
        $fieldInstances = [
            ['field_name' => 'title', 'label' => 'Title', 'required' => true],
            ['field_name' => 'slug', 'label' => 'Slug', 'required' => true],
            ['field_name' => 'body', 'label' => 'Body', 'required' => false],
            ['field_name' => 'tags', 'label' => 'Tags', 'required' => false],
        ];
        foreach ($fieldInstances as $idx => $instance) {
            $res = $harness->mcpCallTool(
                toolName: 'field_instance.attach',
                arguments: [
                    'entity_type' => 'content',
                    'bundle' => 'article',
                    'field_name' => $instance['field_name'],
                    'label' => $instance['label'],
                    'required' => $instance['required'],
                ],
                bearerToken: $adminPlaintextToken,
                id: 'instance-' . $idx,
            );
            self::assertFalse($res['isError']);
            self::assertFalse($res['payload']['dry_run']);
        }

        // =========================================================================
        // Scenario 4: Plug-and-Play Headless API & OpenAPI 3.1
        // =========================================================================
        $openApiResponse = $harness->httpRequest('GET', '/api/v1/openapi.json');
        self::assertSame(200, $openApiResponse->getStatusCode());
        $openApi = E2eHarness::decodeJson($openApiResponse);
        self::assertSame('3.1.0', $openApi['openapi']);

        $paths = E2eHarness::requireStringMap($openApi['paths'] ?? null, 'openapi.paths');
        self::assertArrayHasKey('/api/v1/content/content/article', $paths);
        self::assertArrayHasKey('/api/v1/content/content/article/{id}', $paths);
        self::assertArrayHasKey('/api/v1/content/content/article/{id}/revisions', $paths);
        self::assertArrayHasKey('/api/v1/content/content/article/{id}/transitions', $paths);

        $components = E2eHarness::requireStringMap($openApi['components'] ?? null, 'openapi.components');
        $schemas = E2eHarness::requireStringMap($components['schemas'] ?? null, 'openapi.components.schemas');
        self::assertArrayHasKey('content--article.Fields', $schemas);

        $articleFieldsSchema = E2eHarness::requireStringMap($schemas['content--article.Fields'], 'content--article.Fields');
        $requiredFields = $articleFieldsSchema['required'] ?? null;
        self::assertIsArray($requiredFields);
        sort($requiredFields);
        self::assertSame(['slug', 'title'], $requiredFields);
        $articleProps = E2eHarness::requireStringMap($articleFieldsSchema['properties'] ?? null, 'article properties');
        self::assertSame('string', E2eHarness::requireStringMap($articleProps['title'])['type']);
        self::assertSame('string', E2eHarness::requireStringMap($articleProps['slug'])['type']);
        self::assertArrayHasKey('pattern', E2eHarness::requireStringMap($articleProps['slug']));
        self::assertSame('string', E2eHarness::requireStringMap($articleProps['body'])['type']);
        $tagsSchema = E2eHarness::requireStringMap($articleProps['tags']);
        self::assertSame('array', $tagsSchema['type']);
        self::assertSame('string', E2eHarness::requireStringMap($tagsSchema['items'])['type']);

        // draft-writer CANNOT bypass publish restriction when creating an entity with state="published".
        $deniedCreatePublished = $harness->mcpCallTool(
            toolName: 'entity.create',
            arguments: [
                'entity_type' => 'content',
                'bundle' => 'article',
                'state' => 'published',
                'fields' => [
                    'title' => 'Unauthorized Publish',
                    'slug' => 'unauthorized-publish',
                    'body' => 'Should be denied.',
                    'tags' => ['security'],
                ],
            ],
            bearerToken: $draftWriterPlaintextToken,
            id: 'create-denied-1',
        );
        self::assertTrue($deniedCreatePublished['isError']);
        self::assertSame('authorization_denied', $deniedCreatePublished['payload']['error']);

        // draft-writer CAN create a draft article via MCP tools/call.
        $draftedMcp = $harness->mcpCallTool(
            toolName: 'entity.create',
            arguments: [
                'entity_type' => 'content',
                'bundle' => 'article',
                'fields' => [
                    'title' => 'Hello PhrameCMS',
                    'slug' => 'hello-phramecms',
                    'body' => 'AI-first modular CMS in PHP 8.5.',
                    'tags' => ['php', 'ai', 'cms'],
                ],
                'log_message' => 'Initial AI draft',
            ],
            bearerToken: $draftWriterPlaintextToken,
            id: 'create-draft-1',
        );
        self::assertFalse($draftedMcp['isError']);
        $draftedData = E2eHarness::requireStringMap($draftedMcp['payload']['data'] ?? null, 'entity.create data');
        $draftedEntity = E2eHarness::requireStringMap($draftedData['entity'] ?? null, 'created entity');
        $articleId = $draftedEntity['id'];
        self::assertIsString($articleId);
        self::assertSame('draft', $draftedEntity['state']);

        // Verify GET /api/v1/content/content/article returns the drafted article.
        $listResponse = $harness->httpRequest('GET', '/api/v1/content/content/article', $draftWriterPlaintextToken);
        self::assertSame(200, $listResponse->getStatusCode());
        $listDoc = E2eHarness::decodeJson($listResponse);
        $listItems = E2eHarness::requireMapList($listDoc['data'] ?? null, 'collection data');
        self::assertCount(1, $listItems);
        self::assertSame($articleId, $listItems[0]['id']);
        self::assertSame('content--article', $listItems[0]['type']);
        $listAttrs = E2eHarness::requireStringMap($listItems[0]['attributes'] ?? null, 'article attributes');
        self::assertSame('Hello PhrameCMS', $listAttrs['title']);
        self::assertSame('hello-phramecms', $listAttrs['slug']);
        self::assertSame(['php', 'ai', 'cms'], $listAttrs['tags']);
        self::assertSame('draft', $listAttrs['state']);

        // Verify draft-writer CANNOT publish via REST API or MCP, even with onBehalfOf=$adminUserId!
        $deniedPublishRest = $harness->httpRequest(
            method: 'POST',
            uri: sprintf('/api/v1/content/content/article/%s/transitions', $articleId),
            bearerToken: $draftWriterPlaintextToken,
            body: ['state' => 'published', 'log_message' => 'Attempted self-publish'],
        );
        self::assertSame(403, $deniedPublishRest->getStatusCode());

        $deniedPublishMcp = $harness->mcpCallTool(
            toolName: 'entity.transition',
            arguments: [
                'id' => $articleId,
                'state' => 'published',
                'log_message' => 'Attempted MCP self-publish',
            ],
            bearerToken: $draftWriterPlaintextToken,
            id: 'publish-denied-1',
        );
        self::assertTrue($deniedPublishMcp['isError']);
        self::assertSame('authorization_denied', $deniedPublishMcp['payload']['error']);

        // Publish via admin-bot token (POST .../transitions).
        $publishRest = $harness->httpRequest(
            method: 'POST',
            uri: sprintf('/api/v1/content/content/article/%s/transitions', $articleId),
            bearerToken: $adminPlaintextToken,
            body: ['state' => 'published', 'log_message' => 'Approved by editorial admin'],
        );
        self::assertSame(200, $publishRest->getStatusCode());
        $publishDoc = E2eHarness::decodeJson($publishRest);
        $publishedResource = E2eHarness::requireStringMap($publishDoc['data'] ?? null, 'published resource');
        $publishedAttrs = E2eHarness::requireStringMap($publishedResource['attributes'] ?? null, 'published attributes');
        self::assertSame('published', $publishedAttrs['state']);

        // Verify revision history (GET .../revisions).
        $revisionsResponse = $harness->httpRequest(
            method: 'GET',
            uri: sprintf('/api/v1/content/content/article/%s/revisions', $articleId),
            bearerToken: $draftWriterPlaintextToken,
        );
        self::assertSame(200, $revisionsResponse->getStatusCode());
        $revisionsDoc = E2eHarness::decodeJson($revisionsResponse);
        $revisionsMeta = E2eHarness::requireStringMap($revisionsDoc['meta'] ?? null, 'revisions meta');
        self::assertSame(2, $revisionsMeta['count']);
        $revisionItems = E2eHarness::requireMapList($revisionsDoc['data'] ?? null, 'revisions data');
        self::assertCount(2, $revisionItems);
        $latestRevAttrs = E2eHarness::requireStringMap($revisionItems[0]['attributes'] ?? null, 'latest revision');
        $initialRevAttrs = E2eHarness::requireStringMap($revisionItems[1]['attributes'] ?? null, 'initial revision');
        self::assertSame('published', $latestRevAttrs['state']);
        self::assertSame('Approved by editorial admin', $latestRevAttrs['log_message']);
        self::assertSame('draft', $initialRevAttrs['state']);
        self::assertSame('Initial AI draft', $initialRevAttrs['log_message']);
        self::assertSame($draftWriterTokenId, $initialRevAttrs['actor_id']);

        // =========================================================================
        // Scenario 5: Config Export / Diff / Rollback & Immutable Audit Trail
        // =========================================================================
        $initialSitePayload = json_encode([
            'name' => 'site.settings',
            'data' => ['site_name' => 'PhrameCMS', 'theme' => null],
            'reason' => 'Seed baseline site settings',
        ], JSON_THROW_ON_ERROR);

        $seedConfigCli = $harness->cliRun([
            'phrame',
            'op:run',
            'config.set',
            '--input=' . $initialSitePayload,
            '--actor-id=' . $adminUserId,
            '--actor-type=human',
            '--json',
        ]);
        self::assertSame(ExitCode::Ok, $seedConfigCli['exitCode']);
        self::assertIsArray($seedConfigCli['json']);
        self::assertTrue($seedConfigCli['json']['ok']);

        // Export config via CLI (op:run config.export --json).
        $exportCli = $harness->cliRun([
            'phrame',
            'op:run',
            'config.export',
            '--actor-id=' . $adminUserId,
            '--actor-type=human',
            '--json',
        ]);
        self::assertSame(ExitCode::Ok, $exportCli['exitCode']);
        self::assertIsArray($exportCli['json']);
        self::assertTrue($exportCli['json']['ok']);
        $exportData = E2eHarness::requireStringMap($exportCli['json']['data'] ?? null, 'config.export data');
        self::assertGreaterThanOrEqual(11, $exportData['count']);
        self::assertSame(
            ['site_name' => 'PhrameCMS', 'theme' => null],
            $harness->syncStorage->read('site.settings'),
        );

        // Diff immediately after export is empty.
        $diffCleanCli = $harness->cliRun([
            'phrame',
            'op:run',
            'config.diff',
            '--actor-id=' . $adminUserId,
            '--actor-type=human',
            '--json',
        ]);
        self::assertSame(ExitCode::Ok, $diffCleanCli['exitCode']);
        self::assertIsArray($diffCleanCli['json']);
        self::assertTrue(E2eHarness::requireStringMap($diffCleanCli['json']['data'] ?? null)['empty']);

        // Mutate site.settings.
        $mutatedSitePayload = json_encode([
            'name' => 'site.settings',
            'data' => ['site_name' => 'PhrameCMS Maintenance', 'theme' => 'starter'],
            'reason' => 'Simulate config drift',
        ], JSON_THROW_ON_ERROR);

        $mutateConfigCli = $harness->cliRun([
            'phrame',
            'op:run',
            'config.set',
            '--input=' . $mutatedSitePayload,
            '--actor-id=' . $adminUserId,
            '--actor-type=human',
            '--json',
        ]);
        self::assertSame(ExitCode::Ok, $mutateConfigCli['exitCode']);
        self::assertIsArray($mutateConfigCli['json']);
        $mutateData = E2eHarness::requireStringMap($mutateConfigCli['json']['data'] ?? null, 'config.set data');
        $preMutationSnapshotId = $mutateData['snapshot_id'] ?? null;
        self::assertIsString($preMutationSnapshotId);

        // Verify config.diff detects the mutation (via CLI and REST API).
        $diffDirtyCli = $harness->cliRun([
            'phrame',
            'op:run',
            'config.diff',
            '--actor-id=' . $adminUserId,
            '--actor-type=human',
            '--json',
        ]);
        self::assertSame(ExitCode::Ok, $diffDirtyCli['exitCode']);
        self::assertIsArray($diffDirtyCli['json']);
        $dirtyDiffData = E2eHarness::requireStringMap($diffDirtyCli['json']['data'] ?? null, 'dirty config.diff');
        self::assertFalse($dirtyDiffData['empty']);
        $diffUpdated = E2eHarness::requireMapList(
            E2eHarness::requireStringMap($dirtyDiffData['diff'] ?? null)['updated'] ?? null,
            'diff.updated',
        );
        self::assertCount(1, $diffUpdated);
        self::assertSame('site.settings', $diffUpdated[0]['name']);

        $diffApiResp = $harness->httpRequest('GET', '/api/v1/config/diff', $adminPlaintextToken);
        self::assertSame(200, $diffApiResp->getStatusCode());
        $diffApiDoc = E2eHarness::decodeJson($diffApiResp);
        self::assertFalse(E2eHarness::requireStringMap($diffApiDoc['meta'] ?? null)['empty']);

        // Roll back via config.rollback.
        $rollbackInput = json_encode([
            'snapshot_id' => $preMutationSnapshotId,
            'reason' => 'Rollback unexpected config drift',
        ], JSON_THROW_ON_ERROR);

        $rollbackCli = $harness->cliRun([
            'phrame',
            'op:run',
            'config.rollback',
            '--input=' . $rollbackInput,
            '--actor-id=' . $adminUserId,
            '--actor-type=human',
            '--json',
        ]);
        self::assertSame(ExitCode::Ok, $rollbackCli['exitCode']);
        self::assertIsArray($rollbackCli['json']);
        self::assertTrue($rollbackCli['json']['ok']);
        $rollbackData = E2eHarness::requireStringMap($rollbackCli['json']['data'] ?? null, 'config.rollback data');
        self::assertTrue($rollbackData['changed']);

        // Verify diff is empty again and active config is restored.
        $diffAfterRollbackCli = $harness->cliRun([
            'phrame',
            'op:run',
            'config.diff',
            '--actor-id=' . $adminUserId,
            '--actor-type=human',
            '--json',
        ]);
        self::assertSame(ExitCode::Ok, $diffAfterRollbackCli['exitCode']);
        self::assertIsArray($diffAfterRollbackCli['json']);
        self::assertTrue(E2eHarness::requireStringMap($diffAfterRollbackCli['json']['data'] ?? null)['empty']);

        $restoredConfigResp = $harness->httpRequest('GET', '/api/v1/config/site.settings', $adminPlaintextToken);
        self::assertSame(200, $restoredConfigResp->getStatusCode());
        $restoredConfigDoc = E2eHarness::decodeJson($restoredConfigResp);
        $restoredResource = E2eHarness::requireStringMap($restoredConfigDoc['data'] ?? null, 'restored config');
        self::assertSame(
            ['site_name' => 'PhrameCMS', 'theme' => null],
            E2eHarness::requireStringMap($restoredResource['attributes'] ?? null),
        );

        // Read phrame://audit/recent via MCP and verify successes, denials, and zero leaked tokens.
        $auditMcp = $harness->mcpRequest(
            method: 'resources/read',
            params: ['uri' => 'phrame://audit/recent'],
            bearerToken: $adminPlaintextToken,
            id: 'audit-read-1',
        );
        self::assertArrayHasKey('result', $auditMcp);
        $auditResult = E2eHarness::requireStringMap($auditMcp['result'], 'audit resource result');
        $auditContents = E2eHarness::requireMapList($auditResult['contents'] ?? null, 'audit contents');
        self::assertCount(1, $auditContents);
        self::assertSame('phrame://audit/recent', $auditContents[0]['uri']);

        $auditJsonText = $auditContents[0]['text'] ?? null;
        self::assertIsString($auditJsonText);

        // Zero leaked plaintext tokens anywhere in audit output or stored audit records!
        self::assertStringNotContainsString($adminPlaintextToken, $auditJsonText);
        self::assertStringNotContainsString($draftWriterPlaintextToken, $auditJsonText);
        self::assertStringNotContainsString('phm_agent_', $auditJsonText);

        $auditPayload = json_decode($auditJsonText, true, 512, JSON_THROW_ON_ERROR);
        $auditMap = E2eHarness::requireStringMap($auditPayload, 'audit JSON payload');
        $auditRecords = E2eHarness::requireMapList($auditMap['records'] ?? null, 'audit records');

        $succeededOps = [];
        $deniedDraftWriterOps = [];
        foreach ($auditRecords as $record) {
            if ($record['success'] === true) {
                $op = $record['operation'];
                if (is_string($op)) {
                    $succeededOps[] = $op;
                }
            } elseif ($record['actor_id'] === $draftWriterTokenId) {
                self::assertSame($adminUserId, $record['on_behalf_of']);
                $op = $record['operation'];
                if (is_string($op)) {
                    $deniedDraftWriterOps[] = $op;
                }
            }
        }

        self::assertContains('entity_type.create', $succeededOps);
        self::assertContains('bundle.create', $succeededOps);
        self::assertContains('field_storage.create', $succeededOps);
        self::assertContains('field_instance.attach', $succeededOps);
        self::assertContains('entity.create', $succeededOps);
        self::assertContains('entity.transition', $succeededOps);
        self::assertContains('config.export', $succeededOps);
        self::assertContains('config.set', $succeededOps);
        self::assertContains('config.rollback', $succeededOps);

        self::assertContains('bundle.create', $deniedDraftWriterOps);
        self::assertContains('entity.create', $deniedDraftWriterOps);
        self::assertContains('entity.transition', $deniedDraftWriterOps);
        self::assertContains('config.set', $deniedDraftWriterOps);
        self::assertContains('audit.list', $deniedDraftWriterOps);
    }
}
