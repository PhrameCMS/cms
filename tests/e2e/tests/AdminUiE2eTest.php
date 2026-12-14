<?php

declare(strict_types=1);

namespace PhrameCms\E2e\Tests;

use PhrameCms\Admin\AdminModule;
use PhrameCms\Admin\Http\AdminResponder;
use PhrameCms\Admin\Http\AdminSecurityHeadersMiddleware;
use PhrameCms\Api\ApiModule;
use PhrameCms\Cli\CliModule;
use PhrameCms\Config\ConfigModule;
use PhrameCms\Core\Operation\ExecutionContext;
use PhrameCms\Core\Operation\OperationRequest;
use PhrameCms\Core\Security\ActorType;
use PhrameCms\Database\DatabaseModule;
use PhrameCms\Database\Driver\DbalConnection;
use PhrameCms\Database\Driver\InMemoryConnection;
use PhrameCms\E2e\Tests\Support\E2eDatabaseConfig;
use PhrameCms\E2e\Tests\Support\E2eHarness;
use PhrameCms\E2e\Tests\Support\PublicArticleUrlModule;
use PhrameCms\Entity\Contract\EntityRepositoryInterface;
use PhrameCms\Entity\EntityModule;
use PhrameCms\Entity\Url\EntityUrlResolver;
use PhrameCms\Form\FormModule;
use PhrameCms\Logging\LoggingModule;
use PhrameCms\Mcp\McpModule;
use PhrameCms\Proposal\ProposalModule;
use PhrameCms\Routing\Middleware\SecurityHeadersMiddleware;
use PhrameCms\Routing\RoutingModule;
use PhrameCms\Theme\ThemeModule;
use PhrameCms\User\Security\AuthenticatedActor;
use PhrameCms\User\UserModule;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class AdminUiE2eTest extends TestCase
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
    public function testMcpDraftToAdminUiHumanPublishWorkflow(string $dsn, string $expectedDriver): void
    {
        E2eDatabaseConfig::assertDriverAvailable($dsn, $expectedDriver);
        E2eDatabaseConfig::resetDatabase($dsn);
        if (E2eDatabaseConfig::isExternalDsn($dsn)) {
            $this->externalDsn = $dsn;
        }

        // 1. Boot AdminModule alongside all 12 other official modules (14 phramecms/* packages).
        $harness = new E2eHarness($dsn);
        $this->activeHarness = $harness;
        self::assertTrue($harness->kernel->isBooted());

        if ($expectedDriver === 'in_memory') {
            self::assertInstanceOf(InMemoryConnection::class, $harness->connection);
        } else {
            self::assertInstanceOf(DbalConnection::class, $harness->connection);
            self::assertSame($expectedDriver, $harness->connection->driverName());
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

        // 2. Provision admin role, password-enabled human editor user, and scoped AI Agent tokens.
        $bootstrapAdmin = new AuthenticatedActor('bootstrap-admin', ActorType::Human, ['*']);

        $roleResult = $harness->operationBus->execute(new OperationRequest(
            operation: 'role.create',
            input: [
                'name' => 'admin',
                'label' => 'Administrator',
                'permissions' => ['*'],
            ],
            context: new ExecutionContext($bootstrapAdmin, 'admin-e2e-role'),
        ));
        $adminRole = E2eHarness::requireStringMap($roleResult->data['role'], 'admin role');
        $adminRoleId = $adminRole['id'];
        self::assertIsString($adminRoleId);

        $humanPassword = 'human-editor-secret';
        $userResult = $harness->operationBus->execute(new OperationRequest(
            operation: 'user.create',
            input: [
                'username' => 'editorial_human',
                'email' => 'editor@phramecms.test',
                'password' => $humanPassword,
                'role_ids' => [$adminRoleId],
            ],
            context: new ExecutionContext($bootstrapAdmin, 'admin-e2e-user'),
        ));
        $humanUser = E2eHarness::requireStringMap($userResult->data['user'], 'human user');
        $humanUserId = $humanUser['id'];
        self::assertIsString($humanUserId);

        $humanActor = new AuthenticatedActor($humanUserId, ActorType::Human);

        $adminTokenResult = $harness->operationBus->execute(new OperationRequest(
            operation: 'agent_token.create',
            input: [
                'name' => 'schema-admin-bot',
                'scopes' => ['*'],
                'on_behalf_of' => $humanUserId,
            ],
            context: new ExecutionContext($humanActor, 'admin-e2e-tok-admin'),
        ));
        $adminPlaintextToken = $adminTokenResult->data['plaintext_token'] ?? null;
        self::assertIsString($adminPlaintextToken);

        $draftWriterTokenResult = $harness->operationBus->execute(new OperationRequest(
            operation: 'agent_token.create',
            input: [
                'name' => 'mcp-draft-writer',
                'scopes' => [
                    'schema.read',
                    'entity.content.article.read',
                    'entity.content.article.create',
                ],
                'on_behalf_of' => $humanUserId,
            ],
            context: new ExecutionContext($humanActor, 'admin-e2e-tok-writer'),
        ));
        $draftWriterTokenMeta = E2eHarness::requireStringMap($draftWriterTokenResult->data['token'], 'draft-writer token');
        $draftWriterTokenId = $draftWriterTokenMeta['id'];
        self::assertIsString($draftWriterTokenId);
        $draftWriterPlaintextToken = $draftWriterTokenResult->data['plaintext_token'] ?? null;
        self::assertIsString($draftWriterPlaintextToken);

        // 3. Provision content.article schema via MCP.
        $typeRes = $harness->mcpCallTool(
            toolName: 'entity_type.create',
            arguments: ['id' => 'content', 'label' => 'Content'],
            bearerToken: $adminPlaintextToken,
            id: 'admin-schema-type',
        );
        self::assertFalse($typeRes['isError']);

        $bundleRes = $harness->mcpCallTool(
            toolName: 'bundle.create',
            arguments: [
                'entity_type' => 'content',
                'id' => 'article',
                'label' => 'Article',
                'default_state' => 'draft',
            ],
            bearerToken: $adminPlaintextToken,
            id: 'admin-schema-bundle',
        );
        self::assertFalse($bundleRes['isError']);

        foreach (
            [
                ['name' => 'title', 'type' => 'string', 'cardinality' => 1, 'label' => 'Title', 'required' => true],
                ['name' => 'slug', 'type' => 'slug', 'cardinality' => 1, 'label' => 'Slug', 'required' => true],
                ['name' => 'body', 'type' => 'text', 'cardinality' => 1, 'label' => 'Body', 'required' => false],
            ] as $idx => $field
        ) {
            $storageRes = $harness->mcpCallTool(
                toolName: 'field_storage.create',
                arguments: [
                    'entity_type' => 'content',
                    'name' => $field['name'],
                    'type' => $field['type'],
                    'cardinality' => $field['cardinality'],
                ],
                bearerToken: $adminPlaintextToken,
                id: 'admin-storage-' . $idx,
            );
            self::assertFalse($storageRes['isError']);

            $instanceRes = $harness->mcpCallTool(
                toolName: 'field_instance.attach',
                arguments: [
                    'entity_type' => 'content',
                    'bundle' => 'article',
                    'field_name' => $field['name'],
                    'label' => $field['label'],
                    'required' => $field['required'],
                ],
                bearerToken: $adminPlaintextToken,
                id: 'admin-instance-' . $idx,
            );
            self::assertFalse($instanceRes['isError']);
        }

        // 4. AI Agent creates a draft article over MCP.
        $draftedMcp = $harness->mcpCallTool(
            toolName: 'entity.create',
            arguments: [
                'entity_type' => 'content',
                'bundle' => 'article',
                'fields' => [
                    'title' => 'AI Drafted Launch Post',
                    'slug' => 'ai-drafted-launch-post',
                    'body' => 'Drafted autonomously over MCP for human editorial review.',
                ],
                'log_message' => 'Initial AI draft via MCP',
            ],
            bearerToken: $draftWriterPlaintextToken,
            id: 'mcp-draft-article',
        );
        self::assertFalse($draftedMcp['isError']);
        $draftedData = E2eHarness::requireStringMap($draftedMcp['payload']['data'] ?? null, 'entity.create data');
        $draftedEntity = E2eHarness::requireStringMap($draftedData['entity'] ?? null, 'created entity');
        $articleId = $draftedEntity['id'];
        self::assertIsString($articleId);
        self::assertSame('draft', $draftedEntity['state']);

        // 5. Unauthenticated request to /admin redirects to /admin/login; POST without CSRF is rejected (403);
        //    Human logs in via GET /admin/login + POST /admin/login with valid CSRF token.
        $unauthResp = $harness->adminRequest('GET', '/admin/content/content/article');
        self::assertSame(302, $unauthResp->getStatusCode());
        self::assertSame('/admin/login', $unauthResp->getHeaderLine('Location'));

        $noCsrfLoginResp = $harness->adminRequest(
            method: 'POST',
            uri: '/admin/login',
            formData: [
                'username' => 'editorial_human',
                'password' => $humanPassword,
            ],
        );
        self::assertSame(403, $noCsrfLoginResp->getStatusCode());

        $loginResp = $harness->adminLogin('editorial_human', $humanPassword);
        self::assertSame(302, $loginResp->getStatusCode());
        self::assertSame('/admin', $loginResp->getHeaderLine('Location'));
        $setCookie = $loginResp->getHeaderLine('Set-Cookie');
        self::assertStringContainsString('HttpOnly', $setCookie);
        self::assertStringContainsString('SameSite=Lax', $setCookie);
        self::assertStringContainsString('Path=/admin', $setCookie);

        $sessionCookie = E2eHarness::extractCookieValue($loginResp);
        self::assertNotSame('', $sessionCookie);

        // 6. Authenticated human visits /admin dashboard and extracts CSRF token.
        $dashboardResp = $harness->adminRequest('GET', '/admin', $sessionCookie);
        self::assertSame(200, $dashboardResp->getStatusCode());
        self::assertSame(AdminResponder::HTML_CONTENT_TYPE, $dashboardResp->getHeaderLine('Content-Type'));
        self::assertSame(
            SecurityHeadersMiddleware::DEFAULT_CONTENT_SECURITY_POLICY,
            AdminSecurityHeadersMiddleware::CONTENT_SECURITY_POLICY,
        );
        self::assertSame(
            AdminSecurityHeadersMiddleware::CONTENT_SECURITY_POLICY,
            $dashboardResp->getHeaderLine('Content-Security-Policy'),
        );
        self::assertSame(
            AdminSecurityHeadersMiddleware::X_FRAME_OPTIONS,
            $dashboardResp->getHeaderLine('X-Frame-Options'),
        );
        self::assertSame(
            AdminSecurityHeadersMiddleware::X_CONTENT_TYPE_OPTIONS,
            $dashboardResp->getHeaderLine('X-Content-Type-Options'),
        );
        self::assertSame(
            AdminSecurityHeadersMiddleware::REFERRER_POLICY,
            $dashboardResp->getHeaderLine('Referrer-Policy'),
        );
        self::assertSame(
            AdminSecurityHeadersMiddleware::HTML_CACHE_CONTROL,
            $dashboardResp->getHeaderLine('Cache-Control'),
        );

        // Verify AdminSecurityHeadersMiddleware wrapper also preserves asset security and cache headers.
        $assetResp = $harness->adminRequest('GET', '/admin/assets/admin.css');
        self::assertSame(200, $assetResp->getStatusCode());
        self::assertSame(
            AdminSecurityHeadersMiddleware::CONTENT_SECURITY_POLICY,
            $assetResp->getHeaderLine('Content-Security-Policy'),
        );
        self::assertSame(
            AdminSecurityHeadersMiddleware::X_FRAME_OPTIONS,
            $assetResp->getHeaderLine('X-Frame-Options'),
        );
        self::assertSame(
            AdminSecurityHeadersMiddleware::X_CONTENT_TYPE_OPTIONS,
            $assetResp->getHeaderLine('X-Content-Type-Options'),
        );
        self::assertSame(
            AdminSecurityHeadersMiddleware::REFERRER_POLICY,
            $assetResp->getHeaderLine('Referrer-Policy'),
        );
        self::assertSame(
            AdminSecurityHeadersMiddleware::ASSET_CACHE_CONTROL,
            $assetResp->getHeaderLine('Cache-Control'),
        );

        $dashboardHtml = (string) $dashboardResp->getBody();
        self::assertStringContainsString('AI Drafted Launch Post', $dashboardHtml);
        $csrfToken = E2eHarness::extractHiddenCsrfToken($dashboardHtml);
        self::assertNotSame('', $csrfToken);

        // 7. Human views the AI-drafted article in /admin/content/content/article (and draft filter).
        $listResp = $harness->adminRequest('GET', '/admin/content/content/article', $sessionCookie);
        self::assertSame(200, $listResp->getStatusCode());
        $listHtml = (string) $listResp->getBody();
        self::assertStringContainsString('AI Drafted Launch Post', $listHtml);
        self::assertStringContainsString($articleId, $listHtml);
        self::assertStringContainsString('badge-draft', $listHtml);

        $draftFilterResp = $harness->adminRequest('GET', '/admin/content/content/article?state=draft', $sessionCookie);
        self::assertSame(200, $draftFilterResp->getStatusCode());
        self::assertStringContainsString('AI Drafted Launch Post', (string) $draftFilterResp->getBody());

        // 8. Missing CSRF is rejected with 403; valid POST /admin/content/content/article/{id}/transition publishes.
        $transitionPath = sprintf('/admin/content/content/article/%s/transition', $articleId);

        $missingCsrfResp = $harness->adminRequest(
            method: 'POST',
            uri: $transitionPath,
            sessionCookie: $sessionCookie,
            formData: ['state' => 'published'],
        );
        self::assertSame(403, $missingCsrfResp->getStatusCode());

        $publishResp = $harness->adminRequest(
            method: 'POST',
            uri: $transitionPath,
            sessionCookie: $sessionCookie,
            formData: [
                '_csrf' => $csrfToken,
                'state' => 'published',
                'log_message' => 'Published by human editor in Admin UI',
                'return_to' => 'list',
            ],
        );
        self::assertSame(302, $publishResp->getStatusCode());
        self::assertSame('/admin/content/content/article?status=transitioned', $publishResp->getHeaderLine('Location'));

        $publishedListResp = $harness->adminRequest('GET', '/admin/content/content/article?state=published', $sessionCookie);
        self::assertSame(200, $publishedListResp->getStatusCode());
        $publishedListHtml = (string) $publishedListResp->getBody();
        self::assertStringContainsString('AI Drafted Launch Post', $publishedListHtml);
        self::assertStringContainsString('badge-published', $publishedListHtml);

        $draftAfterPublishResp = $harness->adminRequest('GET', '/admin/content/content/article?state=draft', $sessionCookie);
        self::assertSame(200, $draftAfterPublishResp->getStatusCode());
        self::assertStringNotContainsString('AI Drafted Launch Post', (string) $draftAfterPublishResp->getBody());

        // 9. Verify both agent and human revisions in Admin UI revisions view and REST API.
        $revisionsUiResp = $harness->adminRequest(
            method: 'GET',
            uri: sprintf('/admin/content/content/article/%s/revisions', $articleId),
            sessionCookie: $sessionCookie,
        );
        self::assertSame(200, $revisionsUiResp->getStatusCode());
        $revisionsHtml = (string) $revisionsUiResp->getBody();
        self::assertStringContainsString('Revision History (2)', $revisionsHtml);
        self::assertStringContainsString('badge-actor-agent', $revisionsHtml);
        self::assertStringContainsString('AI Agent', $revisionsHtml);
        self::assertStringContainsString($draftWriterTokenId, $revisionsHtml);
        self::assertStringContainsString('Initial AI draft via MCP', $revisionsHtml);
        self::assertStringContainsString('badge-actor-human', $revisionsHtml);
        self::assertStringContainsString('Human', $revisionsHtml);
        self::assertStringContainsString($humanUserId, $revisionsHtml);
        self::assertStringContainsString('Published by human editor in Admin UI', $revisionsHtml);

        $revisionsApiResp = $harness->httpRequest(
            method: 'GET',
            uri: sprintf('/api/v1/content/content/article/%s/revisions', $articleId),
            bearerToken: $draftWriterPlaintextToken,
        );
        self::assertSame(200, $revisionsApiResp->getStatusCode());
        $revisionsDoc = E2eHarness::decodeJson($revisionsApiResp);
        $revisionItems = E2eHarness::requireMapList($revisionsDoc['data'] ?? null, 'revisions data');
        self::assertCount(2, $revisionItems);

        $humanRevision = E2eHarness::requireStringMap($revisionItems[0]['attributes'] ?? null, 'human revision');
        $agentRevision = E2eHarness::requireStringMap($revisionItems[1]['attributes'] ?? null, 'agent revision');

        self::assertSame('published', $humanRevision['state']);
        self::assertSame('human', $humanRevision['actor_type']);
        self::assertSame($humanUserId, $humanRevision['actor_id']);
        self::assertSame('Published by human editor in Admin UI', $humanRevision['log_message']);

        self::assertSame('draft', $agentRevision['state']);
        self::assertSame('agent', $agentRevision['actor_type']);
        self::assertSame($draftWriterTokenId, $agentRevision['actor_id']);
        self::assertSame('Initial AI draft via MCP', $agentRevision['log_message']);

        // 10. Verify both agent and human actions in immutable audit trail (Admin UI + MCP resource) with zero leaked secrets.
        $auditUiResp = $harness->adminRequest('GET', '/admin/audit', $sessionCookie);
        self::assertSame(200, $auditUiResp->getStatusCode());
        $auditHtml = (string) $auditUiResp->getBody();
        self::assertStringContainsString('entity.create', $auditHtml);
        self::assertStringContainsString('entity.transition', $auditHtml);
        self::assertStringContainsString($draftWriterTokenId, $auditHtml);
        self::assertStringContainsString($humanUserId, $auditHtml);
        self::assertStringNotContainsString($adminPlaintextToken, $auditHtml);
        self::assertStringNotContainsString($draftWriterPlaintextToken, $auditHtml);
        self::assertStringNotContainsString('phm_agent_', $auditHtml);
        self::assertStringNotContainsString($humanPassword, $auditHtml);

        $auditMcp = $harness->mcpRequest(
            method: 'resources/read',
            params: ['uri' => 'phrame://audit/recent'],
            bearerToken: $adminPlaintextToken,
            id: 'admin-e2e-audit-read',
        );
        self::assertArrayHasKey('result', $auditMcp);
        $auditResult = E2eHarness::requireStringMap($auditMcp['result'], 'audit resource result');
        $auditContents = E2eHarness::requireMapList($auditResult['contents'] ?? null, 'audit contents');
        self::assertCount(1, $auditContents);
        $auditJsonText = $auditContents[0]['text'] ?? null;
        self::assertIsString($auditJsonText);

        self::assertStringNotContainsString($adminPlaintextToken, $auditJsonText);
        self::assertStringNotContainsString($draftWriterPlaintextToken, $auditJsonText);
        self::assertStringNotContainsString('phm_agent_', $auditJsonText);
        self::assertStringNotContainsString($humanPassword, $auditJsonText);

        $auditPayload = json_decode($auditJsonText, true, 512, JSON_THROW_ON_ERROR);
        $auditMap = E2eHarness::requireStringMap($auditPayload, 'audit JSON payload');
        $auditRecords = E2eHarness::requireMapList($auditMap['records'] ?? null, 'audit records');

        $foundAgentCreate = false;
        $foundHumanTransition = false;
        foreach ($auditRecords as $record) {
            if (
                $record['operation'] === 'entity.create'
                && $record['success'] === true
                && $record['actor_type'] === 'agent'
                && $record['actor_id'] === $draftWriterTokenId
                && $record['on_behalf_of'] === $humanUserId
            ) {
                $foundAgentCreate = true;
            }

            if (
                $record['operation'] === 'entity.transition'
                && $record['success'] === true
                && $record['actor_type'] === 'human'
                && $record['actor_id'] === $humanUserId
            ) {
                $foundHumanTransition = true;
            }
        }

        self::assertTrue($foundAgentCreate, 'Expected successful agent entity.create record in audit trail.');
        self::assertTrue($foundHumanTransition, 'Expected successful human entity.transition record in audit trail.');
    }

    #[DataProvider('connectionProvider')]
    public function testEntityUrlProviderIntegratesEndToEndWithEntityUrlResolverAndAdminContentViews(
        string $dsn,
        string $expectedDriver,
    ): void {
        E2eDatabaseConfig::assertDriverAvailable($dsn, $expectedDriver);
        E2eDatabaseConfig::resetDatabase($dsn);
        if (E2eDatabaseConfig::isExternalDsn($dsn)) {
            $this->externalDsn = $dsn;
        }

        $harness = new E2eHarness($dsn, [new PublicArticleUrlModule()]);
        $this->activeHarness = $harness;
        self::assertTrue($harness->kernel->isBooted());

        $bootstrapAdmin = new AuthenticatedActor('bootstrap-admin', ActorType::Human, ['*']);

        $roleResult = $harness->operationBus->execute(new OperationRequest(
            operation: 'role.create',
            input: [
                'name' => 'admin',
                'label' => 'Administrator',
                'permissions' => ['*'],
            ],
            context: new ExecutionContext($bootstrapAdmin, 'url-e2e-role'),
        ));
        $adminRole = E2eHarness::requireStringMap($roleResult->data['role'], 'admin role');
        $adminRoleId = $adminRole['id'];
        self::assertIsString($adminRoleId);

        $humanPassword = 'human-url-test-secret';
        $harness->operationBus->execute(new OperationRequest(
            operation: 'user.create',
            input: [
                'username' => 'url_editor',
                'email' => 'url-editor@phramecms.test',
                'password' => $humanPassword,
                'role_ids' => [$adminRoleId],
            ],
            context: new ExecutionContext($bootstrapAdmin, 'url-e2e-user'),
        ));

        $harness->operationBus->execute(new OperationRequest(
            operation: 'entity_type.create',
            input: ['id' => 'content', 'label' => 'Content'],
            context: new ExecutionContext($bootstrapAdmin, 'url-e2e-type'),
        ));
        $harness->operationBus->execute(new OperationRequest(
            operation: 'bundle.create',
            input: [
                'entity_type' => 'content',
                'id' => 'article',
                'label' => 'Article',
                'default_state' => 'draft',
            ],
            context: new ExecutionContext($bootstrapAdmin, 'url-e2e-bundle'),
        ));

        foreach (
            [
                ['name' => 'title', 'type' => 'string', 'label' => 'Title'],
                ['name' => 'slug', 'type' => 'slug', 'label' => 'Slug'],
            ] as $idx => $field
        ) {
            $harness->operationBus->execute(new OperationRequest(
                operation: 'field_storage.create',
                input: [
                    'entity_type' => 'content',
                    'name' => $field['name'],
                    'type' => $field['type'],
                    'cardinality' => 1,
                ],
                context: new ExecutionContext($bootstrapAdmin, 'url-e2e-storage-' . $idx),
            ));
            $harness->operationBus->execute(new OperationRequest(
                operation: 'field_instance.attach',
                input: [
                    'entity_type' => 'content',
                    'bundle' => 'article',
                    'field_name' => $field['name'],
                    'label' => $field['label'],
                    'required' => true,
                ],
                context: new ExecutionContext($bootstrapAdmin, 'url-e2e-instance-' . $idx),
            ));
        }

        $createArticle = static function (string $title, string $slug, bool $publish) use ($harness, $bootstrapAdmin): string {
            $created = $harness->operationBus->execute(new OperationRequest(
                operation: 'entity.create',
                input: [
                    'entity_type' => 'content',
                    'bundle' => 'article',
                    'fields' => ['title' => $title, 'slug' => $slug],
                ],
                context: new ExecutionContext($bootstrapAdmin, 'url-e2e-create-' . $slug),
            ));
            $entity = E2eHarness::requireStringMap($created->data['entity'], 'created article');
            $id = $entity['id'];
            self::assertIsString($id);

            if ($publish) {
                $harness->operationBus->execute(new OperationRequest(
                    operation: 'entity.transition',
                    input: [
                        'id' => $id,
                        'state' => 'published',
                    ],
                    context: new ExecutionContext($bootstrapAdmin, 'url-e2e-publish-' . $slug),
                ));
            }

            return $id;
        };

        $publishedId = $createArticle('Launch Guide', 'launch-guide', true);
        $draftId = $createArticle('Unpublished Draft', 'unpublished-draft', false);
        $unsafeJsId = $createArticle('Unsafe JS Article', 'unsafe-js', true);
        $unsafeProtoId = $createArticle('Unsafe Protocol-Relative Article', 'unsafe-proto', true);
        $unsafeDataId = $createArticle('Unsafe Data Article', 'unsafe-data', true);

        // 1. Verify EntityUrlResolver discovers the tagged provider from PublicArticleUrlModule.
        $resolver = $harness->kernel->container()->get(EntityUrlResolver::class);
        self::assertInstanceOf(EntityUrlResolver::class, $resolver);

        $entityRepository = $harness->kernel->container()->get(EntityRepositoryInterface::class);
        self::assertInstanceOf(EntityRepositoryInterface::class, $entityRepository);

        $publishedRecord = $entityRepository->findById($publishedId);
        self::assertNotNull($publishedRecord);
        self::assertSame('/articles/launch-guide', $resolver->resolveForRecord($publishedRecord));

        $draftRecord = $entityRepository->findById($draftId);
        self::assertNotNull($draftRecord);
        self::assertNull($resolver->resolveForRecord($draftRecord));

        // Confirm the provider emits the unsafe URLs before Admin sanitizes them via SafeUrlValidator.
        $unsafeJsRecord = $entityRepository->findById($unsafeJsId);
        self::assertNotNull($unsafeJsRecord);
        self::assertSame('javascript:alert(1)', $resolver->resolveForRecord($unsafeJsRecord));

        $unsafeProtoRecord = $entityRepository->findById($unsafeProtoId);
        self::assertNotNull($unsafeProtoRecord);
        self::assertSame('//evil.example/phish', $resolver->resolveForRecord($unsafeProtoRecord));

        $unsafeDataRecord = $entityRepository->findById($unsafeDataId);
        self::assertNotNull($unsafeDataRecord);
        self::assertSame('data:text/html,<script>alert(1)</script>', $resolver->resolveForRecord($unsafeDataRecord));

        // 2. Log in to Admin UI and verify sanitized "View on site" links on Content List & Edit views.
        $loginResp = $harness->adminLogin('url_editor', $humanPassword);
        self::assertSame(302, $loginResp->getStatusCode());
        $sessionCookie = E2eHarness::extractCookieValue($loginResp);
        self::assertNotSame('', $sessionCookie);

        $listResp = $harness->adminRequest('GET', '/admin/content/content/article', $sessionCookie);
        self::assertSame(200, $listResp->getStatusCode());
        $listHtml = (string) $listResp->getBody();

        self::assertStringContainsString('href="/articles/launch-guide"', $listHtml);
        self::assertSame(1, substr_count($listHtml, 'View on site'));
        self::assertStringNotContainsString('javascript:alert(1)', $listHtml);
        self::assertStringNotContainsString('//evil.example/phish', $listHtml);
        self::assertStringNotContainsString('data:text/html', $listHtml);

        $publishedEditResp = $harness->adminRequest(
            'GET',
            sprintf('/admin/content/content/article/%s/edit', $publishedId),
            $sessionCookie,
        );
        self::assertSame(200, $publishedEditResp->getStatusCode());
        $publishedEditHtml = (string) $publishedEditResp->getBody();
        self::assertStringContainsString('href="/articles/launch-guide"', $publishedEditHtml);
        self::assertStringContainsString('View on site', $publishedEditHtml);

        foreach ([$draftId, $unsafeJsId, $unsafeProtoId, $unsafeDataId] as $nonLinkEntityId) {
            $editResp = $harness->adminRequest(
                'GET',
                sprintf('/admin/content/content/article/%s/edit', $nonLinkEntityId),
                $sessionCookie,
            );
            self::assertSame(200, $editResp->getStatusCode());
            $editHtml = (string) $editResp->getBody();
            self::assertStringNotContainsString('View on site', $editHtml);
            self::assertStringNotContainsString('javascript:alert(1)', $editHtml);
            self::assertStringNotContainsString('//evil.example/phish', $editHtml);
            self::assertStringNotContainsString('data:text/html', $editHtml);
        }
    }
}
