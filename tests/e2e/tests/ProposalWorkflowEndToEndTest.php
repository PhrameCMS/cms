<?php

declare(strict_types=1);

namespace PhrameCms\E2e\Tests;

use PhrameCms\Admin\AdminModule;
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

final class ProposalWorkflowEndToEndTest extends TestCase
{
    /** @var list<string> */
    private const array PROPOSE_ONLY_SCOPES = [
        'schema.read',
        'config.admin.settings.read',
        'proposal.create',
        'proposal.read',
        'propose.config.admin.settings.write',
        'propose.schema.modify',
    ];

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
    public function testProposalQueueHumanVsAgentGovernanceLoop(string $dsn, string $expectedDriver): void
    {
        $this->prepareExternalDatabase($dsn, $expectedDriver);

        // Boot full PhrameCMS Kernel with all 13 official modules including ProposalModule.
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

        // 1. Admin seeds baseline config and mints a propose-only AI Agent Token.
        $actors = $this->provisionGovernanceActors($harness);
        $this->seedBaselineConfig(
            harness: $harness,
            humanActor: $actors['humanActor'],
            brandName: 'PhrameCMS',
            siteName: 'TopSecretSiteName',
        );

        $initialAdminConfig = $this->getConfig($harness, $actors['humanActor'], 'admin.settings', 'prop-e2e-initial-get');
        $initialAdminHash = $initialAdminConfig['hash'];
        self::assertIsString($initialAdminHash);
        self::assertNotSame('', $initialAdminHash);

        // Confirm propose-only agent can read admin.settings and discovers proposal MCP resources.
        $agentConfigRead = $harness->mcpCallTool(
            toolName: 'config.get',
            arguments: ['name' => 'admin.settings'],
            bearerToken: $actors['agentPlaintextToken'],
            id: 'prop-e2e-agent-read-admin-settings',
        );
        self::assertFalse($agentConfigRead['isError']);
        $agentReadData = E2eHarness::requireStringMap($agentConfigRead['payload']['data'] ?? null, 'config.get data');
        $agentReadConfig = E2eHarness::requireStringMap($agentReadData['data'] ?? null, 'admin.settings config');
        self::assertSame('PhrameCMS', $agentReadConfig['brand_name'] ?? null);

        $resourcesList = $harness->mcpRequest(
            method: 'resources/list',
            params: [],
            bearerToken: $actors['agentPlaintextToken'],
            id: 'prop-e2e-resources-list',
        );
        $resourcesResult = E2eHarness::requireStringMap($resourcesList['result'] ?? null, 'resources/list result');
        $resourceItems = E2eHarness::requireMapList($resourcesResult['resources'] ?? null, 'resources list');
        $resourceUris = array_column($resourceItems, 'uri');
        self::assertContains('phrame://proposals/pending', $resourceUris);
        self::assertContains('phrame://proposals/recent', $resourceUris);

        // 2. Agent calling `config.set` live over MCP (`tools/call`) is denied and immutably audited.
        $deniedLiveWrite = $harness->mcpCallTool(
            toolName: 'config.set',
            arguments: [
                'name' => 'admin.settings',
                'data' => [
                    'theme' => 'default',
                    'brand_name' => 'Unauthorized Direct Edit',
                ],
                'reason' => 'Attempted direct live write',
            ],
            bearerToken: $actors['agentPlaintextToken'],
            id: 'prop-e2e-denied-live-config-set',
        );
        self::assertTrue($deniedLiveWrite['isError']);
        self::assertSame('authorization_denied', $deniedLiveWrite['payload']['error'] ?? null);
        self::assertSame('config.set', $deniedLiveWrite['payload']['operation'] ?? null);
        self::assertSame($actors['agentTokenId'], $deniedLiveWrite['payload']['actor_id'] ?? null);

        $foundDeniedConfigSetAudit = false;
        foreach ($harness->auditRepository->recent(100) as $record) {
            if (
                $record->operation === 'config.set'
                && $record->success === false
                && $record->dryRun === false
                && $record->actorType === ActorType::Agent
                && $record->actorId === $actors['agentTokenId']
                && $record->onBehalfOf === $actors['humanUserId']
            ) {
                $foundDeniedConfigSetAudit = true;
                break;
            }
        }
        self::assertTrue($foundDeniedConfigSetAudit, 'Expected denied live config.set attempt to be immutably audited.');

        $afterDeniedLive = $this->getConfig($harness, $actors['humanActor'], 'admin.settings', 'prop-e2e-verify-unchanged-1');
        $afterDeniedLiveData = E2eHarness::requireStringMap($afterDeniedLive['data'] ?? null, 'unchanged admin.settings');
        self::assertSame('PhrameCMS', $afterDeniedLiveData['brand_name'] ?? null);

        // 3. Agent calling `proposal.create` over MCP for `config.set` on `system.site` (outside prefix scope)
        // is denied with zero diff leakage.
        $deniedPrefixProposal = $harness->mcpCallTool(
            toolName: 'proposal.create',
            arguments: [
                'operation' => 'config.set',
                'input' => [
                    'name' => 'system.site',
                    'data' => [
                        'site_name' => 'Hijacked Site Name',
                        'maintenance_mode' => true,
                    ],
                ],
                'reason' => 'Out-of-scope system.site change',
            ],
            bearerToken: $actors['agentPlaintextToken'],
            id: 'prop-e2e-denied-prefix-proposal',
        );
        self::assertTrue($deniedPrefixProposal['isError']);
        self::assertSame('authorization_denied', $deniedPrefixProposal['payload']['error'] ?? null);
        self::assertArrayNotHasKey('diff', $deniedPrefixProposal['payload']);
        self::assertArrayNotHasKey('before_hash', $deniedPrefixProposal['payload']);
        self::assertArrayNotHasKey('after_hash', $deniedPrefixProposal['payload']);
        $deniedPrefixJson = json_encode($deniedPrefixProposal['payload'], JSON_THROW_ON_ERROR);
        self::assertStringNotContainsString('TopSecretSiteName', $deniedPrefixJson);

        $pendingBeforeValid = $this->readMcpJsonResource(
            $harness,
            'phrame://proposals/pending',
            $actors['agentPlaintextToken'],
            'prop-e2e-pending-empty',
        );
        self::assertSame(0, $pendingBeforeValid['total'] ?? null);

        // 4. Agent calling `proposal.create` over MCP for `config.set` on `admin.settings` succeeds,
        // returns canonical diff + before_hash, and appears in `phrame://proposals/pending`.
        $createProposalRes = $harness->mcpCallTool(
            toolName: 'proposal.create',
            arguments: [
                'operation' => 'config.set',
                'input' => [
                    'name' => 'admin.settings',
                    'data' => [
                        'theme' => 'default',
                        'brand_name' => 'Phrame Studio',
                    ],
                    'reason' => 'Rebrand admin console header',
                ],
                'reason' => 'Propose updated Admin UI brand name for human approval',
            ],
            bearerToken: $actors['agentPlaintextToken'],
            id: 'prop-e2e-create-valid-proposal',
        );
        self::assertFalse($createProposalRes['isError']);

        $createPayload = $createProposalRes['payload'];
        $createData = E2eHarness::requireStringMap($createPayload['data'] ?? null, 'proposal.create data');
        self::assertTrue($createData['created'] ?? null);

        $createdProposal = E2eHarness::requireStringMap($createData['proposal'] ?? null, 'created proposal');
        $proposalId = $createdProposal['id'] ?? null;
        self::assertIsString($proposalId);
        self::assertStringStartsWith('prop_', $proposalId);
        self::assertSame('pending', $createdProposal['status'] ?? null);
        self::assertSame('config.set', $createdProposal['operation'] ?? null);
        self::assertSame('admin.settings', $createdProposal['target'] ?? null);
        self::assertSame($initialAdminHash, $createdProposal['before_hash'] ?? null);
        self::assertSame($initialAdminHash, $createPayload['before_hash'] ?? null);
        self::assertIsString($createdProposal['after_hash'] ?? null);
        self::assertNotSame('', $createdProposal['after_hash']);
        self::assertNotSame($initialAdminHash, $createdProposal['after_hash']);
        self::assertSame($actors['agentTokenId'], $createdProposal['proposed_by'] ?? null);
        self::assertSame('agent', $createdProposal['proposed_by_type'] ?? null);
        self::assertSame($actors['humanUserId'], $createdProposal['on_behalf_of'] ?? null);

        $proposalDiff = E2eHarness::requireStringMap($createdProposal['diff'] ?? null, 'proposal canonical diff');
        self::assertSame([], $proposalDiff['created'] ?? null);
        self::assertSame([], $proposalDiff['deleted'] ?? null);
        $updatedDiffEntries = E2eHarness::requireMapList($proposalDiff['updated'] ?? null, 'diff updated list');
        self::assertCount(1, $updatedDiffEntries);
        self::assertSame('admin.settings', $updatedDiffEntries[0]['name'] ?? null);
        $diffBefore = E2eHarness::requireStringMap($updatedDiffEntries[0]['before'] ?? null, 'diff before');
        $diffAfter = E2eHarness::requireStringMap($updatedDiffEntries[0]['after'] ?? null, 'diff after');
        self::assertSame('PhrameCMS', $diffBefore['brand_name'] ?? null);
        self::assertSame('Phrame Studio', $diffAfter['brand_name'] ?? null);
        self::assertArrayNotHasKey('diff', $createPayload);

        // Live config is still untouched while proposal is pending.
        $liveBeforeApprove = $this->getConfig($harness, $actors['humanActor'], 'admin.settings', 'prop-e2e-live-before-approve');
        $liveBeforeApproveData = E2eHarness::requireStringMap($liveBeforeApprove['data'] ?? null, 'live admin.settings before approve');
        self::assertSame('PhrameCMS', $liveBeforeApproveData['brand_name'] ?? null);

        $pendingResource = $this->readMcpJsonResource(
            $harness,
            'phrame://proposals/pending',
            $actors['agentPlaintextToken'],
            'prop-e2e-pending-after-create',
        );
        self::assertSame(1, $pendingResource['total'] ?? null);
        $pendingItems = E2eHarness::requireMapList($pendingResource['items'] ?? null, 'pending proposals');
        self::assertCount(1, $pendingItems);
        self::assertSame($proposalId, $pendingItems[0]['id'] ?? null);
        self::assertSame('pending', $pendingItems[0]['status'] ?? null);
        self::assertSame($initialAdminHash, $pendingItems[0]['before_hash'] ?? null);
        self::assertSame($proposalDiff, $pendingItems[0]['diff'] ?? null);

        // 5. Agent attempting to self-approve via `proposal.approve` is denied.
        $selfApproveRes = $harness->mcpCallTool(
            toolName: 'proposal.approve',
            arguments: [
                'id' => $proposalId,
                'review_note' => 'Self-approving my own proposal',
            ],
            bearerToken: $actors['agentPlaintextToken'],
            id: 'prop-e2e-self-approve-denied',
        );
        self::assertTrue($selfApproveRes['isError']);
        self::assertSame('authorization_denied', $selfApproveRes['payload']['error'] ?? null);
        self::assertSame('proposal.approve', $selfApproveRes['payload']['operation'] ?? null);
        $requiredPerms = $selfApproveRes['payload']['required_permissions'] ?? null;
        self::assertIsArray($requiredPerms);
        self::assertContains('proposal.review', $requiredPerms);

        $stillLiveUnchanged = $this->getConfig($harness, $actors['humanActor'], 'admin.settings', 'prop-e2e-after-self-approve');
        $stillLiveUnchangedData = E2eHarness::requireStringMap($stillLiveUnchanged['data'] ?? null, 'admin.settings after denied self-approve');
        self::assertSame('PhrameCMS', $stillLiveUnchangedData['brand_name'] ?? null);

        // 6. Human logs into /admin, inspects GET /admin/proposals/{id}, and approves via POST /admin/proposals/{id}/approve.
        $sessionCookie = $this->loginAdminHuman($harness, $actors['humanUsername'], $actors['humanPassword']);

        $proposalViewResp = $harness->adminRequest(
            method: 'GET',
            uri: sprintf('/admin/proposals/%s', rawurlencode($proposalId)),
            sessionCookie: $sessionCookie,
        );
        self::assertSame(200, $proposalViewResp->getStatusCode());
        $proposalViewHtml = (string) $proposalViewResp->getBody();
        self::assertStringContainsString($proposalId, $proposalViewHtml);
        self::assertStringContainsString('AI Agent', $proposalViewHtml);
        self::assertStringContainsString($actors['agentTokenName'], $proposalViewHtml);
        self::assertStringContainsString($actors['agentTokenId'], $proposalViewHtml);
        self::assertStringContainsString('On Behalf Of', $proposalViewHtml);
        self::assertStringContainsString($actors['humanUsername'], $proposalViewHtml);
        self::assertStringContainsString($actors['humanUserId'], $proposalViewHtml);
        self::assertStringContainsString('Proposed Canonical Diff', $proposalViewHtml);
        self::assertStringContainsString('admin.settings', $proposalViewHtml);
        self::assertStringContainsString('PhrameCMS', $proposalViewHtml);
        self::assertStringContainsString('Phrame Studio', $proposalViewHtml);

        $csrfToken = E2eHarness::extractHiddenCsrfToken($proposalViewHtml);
        self::assertNotSame('', $csrfToken);

        $snapshotsBefore = $this->listSnapshots($harness, $actors['humanActor'], 'prop-e2e-snapshots-before');
        $snapshotsBeforeCount = count($snapshotsBefore);

        $approveResp = $harness->adminRequest(
            method: 'POST',
            uri: sprintf('/admin/proposals/%s/approve', rawurlencode($proposalId)),
            sessionCookie: $sessionCookie,
            formData: [
                '_csrf' => $csrfToken,
                'review_note' => 'Approved after verifying canonical diff in Admin UI.',
            ],
        );
        self::assertSame(302, $approveResp->getStatusCode());
        self::assertSame(
            sprintf('/admin/proposals/%s?status=approved', rawurlencode($proposalId)),
            $approveResp->getHeaderLine('Location'),
        );

        // Verify admin.settings updated live (both config store and rendered Admin UI branding).
        $liveAfterApprove = $this->getConfig($harness, $actors['humanActor'], 'admin.settings', 'prop-e2e-live-after-approve');
        $liveAfterApproveData = E2eHarness::requireStringMap($liveAfterApprove['data'] ?? null, 'updated admin.settings');
        self::assertSame('Phrame Studio', $liveAfterApproveData['brand_name'] ?? null);
        self::assertSame('default', $liveAfterApproveData['theme'] ?? null);
        $afterApproveHash = $liveAfterApprove['hash'];
        self::assertIsString($afterApproveHash);
        self::assertSame($createdProposal['after_hash'], $afterApproveHash);

        $dashboardAfterApprove = $harness->adminRequest('GET', '/admin', $sessionCookie);
        self::assertSame(200, $dashboardAfterApprove->getStatusCode());
        self::assertStringContainsString('Phrame Studio', (string) $dashboardAfterApprove->getBody());

        // Verify config snapshot was created for the live write by the approving human.
        $snapshotsAfter = $this->listSnapshots($harness, $actors['humanActor'], 'prop-e2e-snapshots-after');
        self::assertCount($snapshotsBeforeCount + 1, $snapshotsAfter);
        self::assertSame($actors['humanUserId'], $snapshotsAfter[0]['actor_id'] ?? null);

        // Verify proposal state and immutable audit trail linking proposal creation, approval, and live execution.
        $approvedProposalResult = $harness->operationBus->execute(new OperationRequest(
            operation: 'proposal.get',
            input: ['id' => $proposalId],
            context: new ExecutionContext($actors['humanActor'], 'prop-e2e-get-approved'),
        ));
        $approvedProposal = E2eHarness::requireStringMap($approvedProposalResult->data['proposal'] ?? null, 'approved proposal');
        self::assertSame('approved', $approvedProposal['status'] ?? null);
        self::assertSame($actors['humanUserId'], $approvedProposal['reviewed_by'] ?? null);
        self::assertSame('Approved after verifying canonical diff in Admin UI.', $approvedProposal['review_note'] ?? null);
        $appliedCorrelationId = $approvedProposal['applied_correlation_id'] ?? null;
        self::assertIsString($appliedCorrelationId);
        self::assertNotSame('', $appliedCorrelationId);

        $foundProposalCreateAudit = false;
        $foundProposalApproveAudit = false;
        $foundLinkedConfigSetAudit = false;
        foreach ($harness->auditRepository->recent(200) as $record) {
            $serializedMeta = json_encode($record->metadata, JSON_THROW_ON_ERROR);
            self::assertStringNotContainsString($actors['agentPlaintextToken'], $serializedMeta);
            self::assertStringNotContainsString('phm_agent_', $serializedMeta);
            self::assertStringNotContainsString($actors['humanPassword'], $serializedMeta);

            if (
                $record->operation === 'proposal.create'
                && $record->success === true
                && $record->dryRun === false
                && $record->actorType === ActorType::Agent
                && $record->actorId === $actors['agentTokenId']
                && $record->onBehalfOf === $actors['humanUserId']
                && $record->target === 'proposal:' . $proposalId
            ) {
                $foundProposalCreateAudit = true;
            }

            if (
                $record->operation === 'proposal.approve'
                && $record->success === true
                && $record->dryRun === false
                && $record->actorType === ActorType::Human
                && $record->actorId === $actors['humanUserId']
                && $record->target === 'proposal:' . $proposalId
                && $record->correlationId === $appliedCorrelationId
            ) {
                $foundProposalApproveAudit = true;
            }

            if (
                $record->operation === 'config.set'
                && $record->success === true
                && $record->dryRun === false
                && $record->actorType === ActorType::Human
                && $record->actorId === $actors['humanUserId']
                && $record->target === 'admin.settings'
                && $record->correlationId === $appliedCorrelationId
            ) {
                $foundLinkedConfigSetAudit = true;
            }
        }

        self::assertTrue($foundProposalCreateAudit, 'Expected agent proposal.create audit record.');
        self::assertTrue($foundProposalApproveAudit, 'Expected human proposal.approve audit record linked by correlationId.');
        self::assertTrue($foundLinkedConfigSetAudit, 'Expected live config.set audit record linked by appliedCorrelationId.');

        // 7. Stale conflict E2E: agent proposes a second change, human edits admin.settings first,
        // then POST /admin/proposals/{id}/approve returns 409 Conflict without silently overwriting.
        $secondProposalRes = $harness->mcpCallTool(
            toolName: 'proposal.create',
            arguments: [
                'operation' => 'config.set',
                'input' => [
                    'name' => 'admin.settings',
                    'data' => [
                        'theme' => 'default',
                        'brand_name' => 'Agent Second Rebrand',
                    ],
                ],
                'reason' => 'Second brand update proposal',
            ],
            bearerToken: $actors['agentPlaintextToken'],
            id: 'prop-e2e-create-second-proposal',
        );
        self::assertFalse($secondProposalRes['isError']);
        $secondProposalData = E2eHarness::requireStringMap($secondProposalRes['payload']['data'] ?? null, 'second proposal data');
        $secondProposal = E2eHarness::requireStringMap($secondProposalData['proposal'] ?? null, 'second proposal');
        $secondProposalId = $secondProposal['id'] ?? null;
        self::assertIsString($secondProposalId);
        $expectedStaleHash = $secondProposal['before_hash'] ?? null;
        self::assertSame($afterApproveHash, $expectedStaleHash);

        // Human directly edits admin.settings before reviewing the second proposal.
        $harness->operationBus->execute(new OperationRequest(
            operation: 'config.set',
            input: [
                'name' => 'admin.settings',
                'data' => [
                    'theme' => 'default',
                    'brand_name' => 'Human Direct Override',
                ],
                'reason' => 'Urgent manual brand edit',
            ],
            context: new ExecutionContext($actors['humanActor'], 'prop-e2e-human-direct-edit'),
        ));

        $currentAfterHumanEdit = $this->getConfig($harness, $actors['humanActor'], 'admin.settings', 'prop-e2e-after-human-edit');
        $currentHashAfterHumanEdit = $currentAfterHumanEdit['hash'];
        self::assertIsString($currentHashAfterHumanEdit);
        self::assertNotSame($expectedStaleHash, $currentHashAfterHumanEdit);

        $staleApproveResp = $harness->adminRequest(
            method: 'POST',
            uri: sprintf('/admin/proposals/%s/approve', rawurlencode($secondProposalId)),
            sessionCookie: $sessionCookie,
            formData: [
                '_csrf' => $csrfToken,
                'review_note' => 'Attempting to approve stale proposal',
            ],
        );
        self::assertSame(409, $staleApproveResp->getStatusCode());
        $staleHtml = (string) $staleApproveResp->getBody();
        self::assertStringContainsString('Conflict Detected (409)', $staleHtml);
        self::assertStringContainsString('Stale Proposal', $staleHtml);
        self::assertStringContainsString($expectedStaleHash, $staleHtml);
        self::assertStringContainsString($currentHashAfterHumanEdit, $staleHtml);

        // Verify live config was NOT overwritten and second proposal stays pending.
        $configAfterConflict = $this->getConfig($harness, $actors['humanActor'], 'admin.settings', 'prop-e2e-after-conflict');
        $configAfterConflictData = E2eHarness::requireStringMap($configAfterConflict['data'] ?? null, 'config after conflict');
        self::assertSame('Human Direct Override', $configAfterConflictData['brand_name'] ?? null);

        $secondProposalAfterConflictResult = $harness->operationBus->execute(new OperationRequest(
            operation: 'proposal.get',
            input: ['id' => $secondProposalId],
            context: new ExecutionContext($actors['humanActor'], 'prop-e2e-get-second-after-conflict'),
        ));
        $secondProposalAfterConflict = E2eHarness::requireStringMap(
            $secondProposalAfterConflictResult->data['proposal'] ?? null,
            'second proposal after conflict',
        );
        self::assertSame('pending', $secondProposalAfterConflict['status'] ?? null);
    }

    #[DataProvider('connectionProvider')]
    public function testHumanRejectionAndAgentFeedbackLoop(string $dsn, string $expectedDriver): void
    {
        $this->prepareExternalDatabase($dsn, $expectedDriver);

        $harness = new E2eHarness($dsn);
        $this->activeHarness = $harness;
        self::assertTrue($harness->kernel->isBooted());

        if ($expectedDriver === 'in_memory') {
            self::assertInstanceOf(InMemoryConnection::class, $harness->connection);
        } else {
            self::assertInstanceOf(DbalConnection::class, $harness->connection);
            self::assertSame($expectedDriver, $harness->connection->driverName());
        }

        $actors = $this->provisionGovernanceActors($harness);
        $this->seedBaselineConfig(
            harness: $harness,
            humanActor: $actors['humanActor'],
            brandName: 'PhrameCMS Official',
            siteName: 'PhrameCMS Main Site',
        );

        // Agent submits a proposal for admin.settings over MCP.
        $proposalRes = $harness->mcpCallTool(
            toolName: 'proposal.create',
            arguments: [
                'operation' => 'config.set',
                'input' => [
                    'name' => 'admin.settings',
                    'data' => [
                        'theme' => 'default',
                        'brand_name' => 'ULTRA MEGA CMS!!!',
                    ],
                ],
                'reason' => 'Test high-energy branding',
            ],
            bearerToken: $actors['agentPlaintextToken'],
            id: 'prop-reject-create',
        );
        self::assertFalse($proposalRes['isError']);
        $proposalData = E2eHarness::requireStringMap($proposalRes['payload']['data'] ?? null, 'rejected proposal data');
        $proposal = E2eHarness::requireStringMap($proposalData['proposal'] ?? null, 'rejected proposal');
        $proposalId = $proposal['id'] ?? null;
        self::assertIsString($proposalId);

        // Human logs into /admin, inspects the proposal, and rejects with explicit feedback.
        $sessionCookie = $this->loginAdminHuman($harness, $actors['humanUsername'], $actors['humanPassword']);
        $viewResp = $harness->adminRequest(
            method: 'GET',
            uri: sprintf('/admin/proposals/%s', rawurlencode($proposalId)),
            sessionCookie: $sessionCookie,
        );
        self::assertSame(200, $viewResp->getStatusCode());
        $csrfToken = E2eHarness::extractHiddenCsrfToken((string) $viewResp->getBody());
        self::assertNotSame('', $csrfToken);

        $reviewNote = 'Please preserve the PhrameCMS brand prefix and avoid all-caps punctuation.';
        $rejectResp = $harness->adminRequest(
            method: 'POST',
            uri: sprintf('/admin/proposals/%s/reject', rawurlencode($proposalId)),
            sessionCookie: $sessionCookie,
            formData: [
                '_csrf' => $csrfToken,
                'review_note' => $reviewNote,
            ],
        );
        self::assertSame(302, $rejectResp->getStatusCode());
        self::assertSame(
            sprintf('/admin/proposals/%s?status=rejected', rawurlencode($proposalId)),
            $rejectResp->getHeaderLine('Location'),
        );

        $rejectedViewResp = $harness->adminRequest(
            method: 'GET',
            uri: sprintf('/admin/proposals/%s?status=rejected', rawurlencode($proposalId)),
            sessionCookie: $sessionCookie,
        );
        self::assertSame(200, $rejectedViewResp->getStatusCode());
        $rejectedViewHtml = (string) $rejectedViewResp->getBody();
        self::assertStringContainsString('Rejected', $rejectedViewHtml);
        self::assertStringContainsString($reviewNote, $rejectedViewHtml);

        // Verify active config was never mutated by the rejected proposal.
        $liveConfig = $this->getConfig($harness, $actors['humanActor'], 'admin.settings', 'prop-reject-verify-live');
        $liveData = E2eHarness::requireStringMap($liveConfig['data'] ?? null, 'live admin.settings');
        self::assertSame('PhrameCMS Official', $liveData['brand_name'] ?? null);

        // Pending queue is now empty for the agent.
        $pendingResource = $this->readMcpJsonResource(
            $harness,
            'phrame://proposals/pending',
            $actors['agentPlaintextToken'],
            'prop-reject-pending-read',
        );
        self::assertSame(0, $pendingResource['total'] ?? null);
        self::assertSame([], $pendingResource['items'] ?? null);

        // Agent reads `phrame://proposals/recent` and receives the exact human `review_note`.
        $recentResource = $this->readMcpJsonResource(
            $harness,
            'phrame://proposals/recent',
            $actors['agentPlaintextToken'],
            'prop-reject-recent-read',
        );
        self::assertSame(1, $recentResource['total'] ?? null);
        $recentItems = E2eHarness::requireMapList($recentResource['items'] ?? null, 'recent proposals');
        self::assertCount(1, $recentItems);
        self::assertSame($proposalId, $recentItems[0]['id'] ?? null);
        self::assertSame('rejected', $recentItems[0]['status'] ?? null);
        self::assertSame($actors['humanUserId'], $recentItems[0]['reviewed_by'] ?? null);
        self::assertSame($reviewNote, $recentItems[0]['review_note'] ?? null);
        self::assertSame($actors['agentTokenId'], $recentItems[0]['proposed_by'] ?? null);
        self::assertSame($actors['humanUserId'], $recentItems[0]['on_behalf_of'] ?? null);

        // Verify rejection was immutably audited.
        $foundRejectAudit = false;
        foreach ($harness->auditRepository->recent(100) as $record) {
            if (
                $record->operation === 'proposal.reject'
                && $record->success === true
                && $record->actorType === ActorType::Human
                && $record->actorId === $actors['humanUserId']
                && $record->target === 'proposal:' . $proposalId
            ) {
                $foundRejectAudit = true;
                break;
            }
        }
        self::assertTrue($foundRejectAudit, 'Expected human proposal.reject action in immutable audit trail.');
    }

    private function prepareExternalDatabase(string $dsn, string $expectedDriver): void
    {
        E2eDatabaseConfig::assertDriverAvailable($dsn, $expectedDriver);
        E2eDatabaseConfig::resetDatabase($dsn);
        if (E2eDatabaseConfig::isExternalDsn($dsn)) {
            $this->externalDsn = $dsn;
        }
    }

    /**
     * @return array{
     *     humanUserId: string,
     *     humanUsername: string,
     *     humanPassword: string,
     *     humanActor: AuthenticatedActor,
     *     agentTokenId: string,
     *     agentTokenName: string,
     *     agentPlaintextToken: string,
     * }
     */
    private function provisionGovernanceActors(E2eHarness $harness): array
    {
        $bootstrapAdmin = new AuthenticatedActor('bootstrap-admin', ActorType::Human, ['*']);

        $roleResult = $harness->operationBus->execute(new OperationRequest(
            operation: 'role.create',
            input: [
                'name' => 'admin',
                'label' => 'Administrator',
                'permissions' => ['*'],
            ],
            context: new ExecutionContext($bootstrapAdmin, 'prop-e2e-role'),
        ));
        $adminRole = E2eHarness::requireStringMap($roleResult->data['role'] ?? null, 'admin role');
        $adminRoleId = $adminRole['id'] ?? null;
        self::assertIsString($adminRoleId);

        $humanUsername = 'governance_human';
        $humanPassword = 'governance-human-secret';
        $userResult = $harness->operationBus->execute(new OperationRequest(
            operation: 'user.create',
            input: [
                'username' => $humanUsername,
                'email' => 'governance@phramecms.test',
                'password' => $humanPassword,
                'role_ids' => [$adminRoleId],
            ],
            context: new ExecutionContext($bootstrapAdmin, 'prop-e2e-user'),
        ));
        $humanUser = E2eHarness::requireStringMap($userResult->data['user'] ?? null, 'human user');
        $humanUserId = $humanUser['id'] ?? null;
        self::assertIsString($humanUserId);

        $humanActor = new AuthenticatedActor($humanUserId, ActorType::Human);

        $agentTokenName = 'propose-only-agent';
        $tokenResult = $harness->operationBus->execute(new OperationRequest(
            operation: 'agent_token.create',
            input: [
                'name' => $agentTokenName,
                'scopes' => self::PROPOSE_ONLY_SCOPES,
                'on_behalf_of' => $humanUserId,
            ],
            context: new ExecutionContext($humanActor, 'prop-e2e-propose-token'),
        ));
        $tokenMeta = E2eHarness::requireStringMap($tokenResult->data['token'] ?? null, 'propose-only token');
        $agentTokenId = $tokenMeta['id'] ?? null;
        self::assertIsString($agentTokenId);
        $agentPlaintextToken = $tokenResult->data['plaintext_token'] ?? null;
        self::assertIsString($agentPlaintextToken);

        return [
            'humanUserId' => $humanUserId,
            'humanUsername' => $humanUsername,
            'humanPassword' => $humanPassword,
            'humanActor' => $humanActor,
            'agentTokenId' => $agentTokenId,
            'agentTokenName' => $agentTokenName,
            'agentPlaintextToken' => $agentPlaintextToken,
        ];
    }

    private function seedBaselineConfig(
        E2eHarness $harness,
        AuthenticatedActor $humanActor,
        string $brandName,
        string $siteName,
    ): void {
        $harness->operationBus->execute(new OperationRequest(
            operation: 'config.set',
            input: [
                'name' => 'admin.settings',
                'data' => [
                    'theme' => 'default',
                    'brand_name' => $brandName,
                ],
                'reason' => 'Seed initial admin.settings',
            ],
            context: new ExecutionContext($humanActor, 'prop-e2e-seed-admin-settings'),
        ));

        $harness->operationBus->execute(new OperationRequest(
            operation: 'config.set',
            input: [
                'name' => 'system.site',
                'data' => [
                    'site_name' => $siteName,
                    'maintenance_mode' => false,
                ],
                'reason' => 'Seed initial system.site',
            ],
            context: new ExecutionContext($humanActor, 'prop-e2e-seed-system-site'),
        ));
    }

    private function loginAdminHuman(E2eHarness $harness, string $username, string $password): string
    {
        $loginResp = $harness->adminLogin($username, $password);
        self::assertSame(302, $loginResp->getStatusCode());
        self::assertSame('/admin', $loginResp->getHeaderLine('Location'));

        $sessionCookie = E2eHarness::extractCookieValue($loginResp);
        self::assertNotSame('', $sessionCookie);

        return $sessionCookie;
    }

    /**
     * @return array<string, mixed>
     */
    private function getConfig(
        E2eHarness $harness,
        AuthenticatedActor $actor,
        string $name,
        string $correlationId,
    ): array {
        $result = $harness->operationBus->execute(new OperationRequest(
            operation: 'config.get',
            input: ['name' => $name],
            context: new ExecutionContext($actor, $correlationId),
        ));

        return E2eHarness::requireStringMap($result->data, 'config.get data');
    }

    /**
     * @return list<array<string, mixed>>
     */
    private function listSnapshots(
        E2eHarness $harness,
        AuthenticatedActor $actor,
        string $correlationId,
    ): array {
        $result = $harness->operationBus->execute(new OperationRequest(
            operation: 'config.snapshots',
            input: ['limit' => 50],
            context: new ExecutionContext($actor, $correlationId),
        ));

        return E2eHarness::requireMapList($result->data['snapshots'] ?? null, 'config snapshots');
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
        self::assertSame($uri, $contents[0]['uri'] ?? null);
        $text = $contents[0]['text'] ?? null;
        self::assertIsString($text);

        $decoded = json_decode($text, true, 512, JSON_THROW_ON_ERROR);

        return E2eHarness::requireStringMap($decoded, 'MCP resource JSON payload');
    }
}
