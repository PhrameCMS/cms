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
use PhrameCms\Entity\EntityModule;
use PhrameCms\Mcp\McpModule;
use PhrameCms\Proposal\ProposalModule;
use PhrameCms\Routing\RoutingModule;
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

        // 1. Boot AdminModule alongside all 9 other official modules (11 phramecms/* packages).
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
        self::assertCount(10, $bootedModuleClasses);
        self::assertContains(DatabaseModule::class, $bootedModuleClasses);
        self::assertContains(ConfigModule::class, $bootedModuleClasses);
        self::assertContains(RoutingModule::class, $bootedModuleClasses);
        self::assertContains(UserModule::class, $bootedModuleClasses);
        self::assertContains(EntityModule::class, $bootedModuleClasses);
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

        // 5. Unauthenticated request to /admin redirects to /admin/login; Human logs in via POST /admin/login.
        $unauthResp = $harness->adminRequest('GET', '/admin/content/content/article');
        self::assertSame(302, $unauthResp->getStatusCode());
        self::assertSame('/admin/login', $unauthResp->getHeaderLine('Location'));

        $loginResp = $harness->adminRequest(
            method: 'POST',
            uri: '/admin/login',
            formData: [
                'username' => 'editorial_human',
                'password' => $humanPassword,
            ],
        );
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
        self::assertSame('human', $humanRevision['actorType']);
        self::assertSame($humanUserId, $humanRevision['actorId']);
        self::assertSame('Published by human editor in Admin UI', $humanRevision['logMessage']);

        self::assertSame('draft', $agentRevision['state']);
        self::assertSame('agent', $agentRevision['actorType']);
        self::assertSame($draftWriterTokenId, $agentRevision['actorId']);
        self::assertSame('Initial AI draft via MCP', $agentRevision['logMessage']);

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
}
