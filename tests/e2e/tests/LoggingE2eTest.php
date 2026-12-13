<?php

declare(strict_types=1);

namespace PhrameCms\E2e\Tests;

use InvalidArgumentException;
use Monolog\Level;
use Monolog\LogRecord;
use Monolog\Processor\ProcessorInterface;
use PhrameCms\Cli\CliApplication;
use PhrameCms\Cli\Contract\CommandInterface;
use PhrameCms\Cli\ExitCode;
use PhrameCms\Cli\Input\ArgumentDefinition;
use PhrameCms\Cli\Input\CliInput;
use PhrameCms\Cli\Input\OptionDefinition;
use PhrameCms\Cli\Output\CliOutputInterface;
use PhrameCms\Core\Contract\ContainerBuilderInterface;
use PhrameCms\Core\Contract\LoggerChannelFactoryInterface;
use PhrameCms\Core\Contract\ModuleInterface;
use PhrameCms\Core\Contract\OperationInterface;
use PhrameCms\Core\Exception\AuthorizationException;
use PhrameCms\Core\Operation\ExecutionContext;
use PhrameCms\Core\Operation\OperationBus;
use PhrameCms\Core\Operation\OperationMetadata;
use PhrameCms\Core\Operation\OperationRegistry;
use PhrameCms\Core\Operation\OperationRequest;
use PhrameCms\Core\Operation\OperationResult;
use PhrameCms\Core\Security\ActorType;
use PhrameCms\Database\Schema\SchemaInstallRunner;
use PhrameCms\E2e\Tests\Support\E2eDatabaseConfig;
use PhrameCms\E2e\Tests\Support\E2eHarness;
use PhrameCms\Logging\Config\LogFormat;
use PhrameCms\Logging\Config\LoggingConfig;
use PhrameCms\Logging\Config\LogSink;
use PhrameCms\Logging\Contract\LogProcessorProviderInterface;
use PhrameCms\Logging\Contract\LogReaderInterface;
use PhrameCms\Logging\Handler\FallbackStreamWriter;
use PhrameCms\Logging\LoggingModule;
use PhrameCms\Logging\MonologChannelFactory;
use PhrameCms\Logging\Operation\LogListOperation;
use PhrameCms\Logging\Operation\LogPruneOperation;
use PhrameCms\Logging\Processor\SecretRedactionProcessor;
use PhrameCms\Logging\Reader\DatabaseLogReader;
use PhrameCms\Logging\Schema\LoggingSchemaInstaller;
use PhrameCms\Mcp\Contract\McpServerInterface;
use PhrameCms\Mcp\Protocol\JsonRpcError;
use PhrameCms\Mcp\Server\McpServer;
use PhrameCms\Mcp\Transport\StdioTransport;
use PhrameCms\Routing\Contract\RouteProviderInterface;
use PhrameCms\Routing\HttpKernel;
use PhrameCms\Routing\Route;
use PhrameCms\Routing\RouteCollection;
use PhrameCms\User\Security\AuthenticatedActor;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Psr\Container\ContainerInterface;
use Psr\Http\Message\ResponseFactoryInterface;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;
use Psr\Http\Message\StreamFactoryInterface;
use RuntimeException;

final class LoggingE2eTest extends TestCase
{
    private ?string $externalDsn = null;

    private ?E2eHarness $activeHarness = null;

    /** @var list<string> */
    private array $tempDirs = [];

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

        foreach ($this->tempDirs as $dir) {
            self::removeDirectory($dir);
        }
        $this->tempDirs = [];

        parent::tearDown();
    }

    /**
     * @return iterable<string, array{dsn: string, expectedDriver: string}>
     */
    public static function connectionProvider(): iterable
    {
        return E2eDatabaseConfig::connectionProvider();
    }

    /**
     * E2E Scenario 1:
     * HTTP 500 error writes redacted JSONL entry with correlation_id,
     * queryable via log.list and cross-linkable with audit.list (and /admin/logs -> /admin/audit).
     */
    #[DataProvider('connectionProvider')]
    public function testHttp500WritesRedactedJsonlCrossLinkedWithAuditList(
        string $dsn,
        string $expectedDriver,
    ): void {
        $this->prepareDatabase($dsn, $expectedDriver);
        $logDir = $this->createTempLogDir();

        $corrId = 'corr-http500-e2e-001';
        $dsnPassword = 'example-db-pass-value';
        $bearerValue = 'example-bearer-value';

        $boomModule = new class ($dsnPassword, $bearerValue) implements ModuleInterface {
            public function __construct(
                private readonly string $dsnPassword,
                private readonly string $bearerValue,
            ) {}

            public function name(): string
            {
                return 'test.logging_http500';
            }

            /** @return list<string> */
            public function dependencies(): array
            {
                return [LoggingModule::NAME];
            }

            public function register(ContainerBuilderInterface $builder): void
            {
                $dsnPassword = $this->dsnPassword;
                $bearerValue = $this->bearerValue;

                $builder->singleton(
                    'test.logging_http500.routes',
                    static fn(ContainerInterface $container): RouteProviderInterface => new class ($container, $dsnPassword, $bearerValue) implements RouteProviderInterface {
                        public function __construct(
                            private readonly ContainerInterface $container,
                            private readonly string $dsnPassword,
                            private readonly string $bearerValue,
                        ) {}

                        public function registerRoutes(RouteCollection $routes): void
                        {
                            $container = $this->container;
                            $dsnPassword = $this->dsnPassword;
                            $bearerValue = $this->bearerValue;

                            $routes->add(new Route(
                                name: 'test.boom',
                                methods: ['GET'],
                                path: '/test/boom',
                                handler: static function (ServerRequestInterface $request) use ($container, $dsnPassword, $bearerValue): ResponseInterface {
                                    $bus = $container->get(OperationBus::class);
                                    if (!$bus instanceof OperationBus) {
                                        throw new RuntimeException('OperationBus unavailable.');
                                    }

                                    $rawCorrId = $request->getAttribute(HttpKernel::CORRELATION_ID_ATTRIBUTE);
                                    $requestCorrId = is_string($rawCorrId) && $rawCorrId !== '' ? $rawCorrId : 'fallback-corr';

                                    // Execute a real audited operation under the same HTTP correlation_id before failing.
                                    $bus->execute(new OperationRequest(
                                        operation: 'config.set',
                                        input: [
                                            'name' => 'logging.test_marker',
                                            'data' => ['step' => 'before_boom'],
                                        ],
                                        context: new ExecutionContext(
                                            actor: new AuthenticatedActor('http-boom-actor', ActorType::Human, ['*']),
                                            correlationId: $requestCorrId,
                                        ),
                                    ));

                                    throw new RuntimeException(sprintf(
                                        'Downstream failure on pgsql://dbuser:%s@db.internal:5432/cms with Bearer %s',
                                        $dsnPassword,
                                        $bearerValue,
                                    ));
                                },
                                meta: ['public' => true],
                            ));
                        }
                    },
                    [RouteProviderInterface::SERVICE_TAG],
                );
            }

            public function boot(ContainerInterface $container): void {}
        };

        $harness = new E2eHarness(
            connectionDsn: $dsn,
            extraModules: [$boomModule],
            loggingModule: new LoggingModule(new LoggingConfig(
                sinks: [LogSink::File],
                level: Level::Debug,
                logDir: $logDir,
                registerErrorHandlers: false,
            )),
        );
        $this->activeHarness = $harness;

        $bootstrapAdmin = new AuthenticatedActor('bootstrap-admin', ActorType::Human, ['*']);

        // Create an admin user so we can also verify /admin/logs -> /admin/audit cross-link.
        $adminRoleId = $this->createRole($harness, $bootstrapAdmin, 'log_auditor_admin', ['*']);
        $this->createUser($harness, $bootstrapAdmin, 'admin_logs', 'AdminPass123!', [$adminRoleId]);

        // Trigger the HTTP 500 endpoint with an explicit X-Correlation-Id header.
        $response = $harness->httpRequest(
            method: 'GET',
            uri: '/test/boom',
            headers: [HttpKernel::CORRELATION_ID_HEADER => $corrId],
        );

        self::assertSame(500, $response->getStatusCode());
        self::assertSame($corrId, $response->getHeaderLine(HttpKernel::CORRELATION_ID_HEADER));

        // 1. Verify raw JSONL file on disk is redacted and carries correlation_id.
        $rawJsonl = $this->readAllJsonlContent($logDir);
        self::assertStringContainsString($corrId, $rawJsonl);
        self::assertStringContainsString(SecretRedactionProcessor::REDACTED_VALUE, $rawJsonl);
        self::assertStringNotContainsString($dsnPassword, $rawJsonl);
        self::assertStringNotContainsString($bearerValue, $rawJsonl);

        // 2. Query via OperationBus log.list filtered by correlation_id & channel=routing.
        $logResult = $harness->operationBus->execute(new OperationRequest(
            operation: LogListOperation::NAME,
            input: [
                'correlation_id' => $corrId,
                'channel' => 'routing',
                'min_level' => 'error',
            ],
            context: new ExecutionContext($bootstrapAdmin, 'corr-query-log'),
        ));

        self::assertSame('file', $logResult->data['source']);
        self::assertTrue($logResult->data['available']);
        $logRecords = E2eHarness::requireMapList($logResult->data['records'], 'log.list records');
        self::assertCount(1, $logRecords);

        $errorEntry = $logRecords[0];
        self::assertSame('error', $errorEntry['level']);
        self::assertSame('routing', $errorEntry['channel']);
        self::assertSame($corrId, $errorEntry['correlation_id']);
        self::assertSame('http', $errorEntry['transport']);

        $entryContext = E2eHarness::requireStringMap($errorEntry['context'], 'log entry context');
        $exceptionData = E2eHarness::requireStringMap($entryContext['exception'], 'log entry exception');
        $exceptionMessage = is_string($exceptionData['message'] ?? null) ? $exceptionData['message'] : '';
        self::assertStringContainsString('pgsql://dbuser:[REDACTED]@db.internal:5432/cms', $exceptionMessage);
        self::assertStringContainsString('Bearer [REDACTED]', $exceptionMessage);
        self::assertStringNotContainsString($dsnPassword, $exceptionMessage);
        self::assertStringNotContainsString($bearerValue, $exceptionMessage);

        // 3. Cross-link with audit.list using the exact same correlation_id.
        $auditResult = $harness->operationBus->execute(new OperationRequest(
            operation: 'audit.list',
            input: ['correlation_id' => $corrId],
            context: new ExecutionContext($bootstrapAdmin, 'corr-query-audit'),
        ));

        $auditRecords = E2eHarness::requireMapList($auditResult->data['records'], 'audit.list records');
        self::assertNotEmpty($auditRecords);
        self::assertSame($corrId, $auditRecords[0]['correlation_id']);
        self::assertSame('config.set', $auditRecords[0]['operation']);

        // 4. Verify CLI op:run log.list --json and log:tail --json return clean JSON matching the correlation_id.
        $cliOpLogs = $harness->cliRun([
            'phrame',
            'op:run',
            'log.list',
            '--scopes=log.read',
            '--input=' . json_encode(['correlation_id' => $corrId, 'channel' => 'routing', 'min_level' => 'error'], JSON_THROW_ON_ERROR),
            '--json',
        ]);
        self::assertSame(ExitCode::Ok, $cliOpLogs['exitCode']);
        self::assertNotNull($cliOpLogs['json']);
        $cliOpData = E2eHarness::requireStringMap($cliOpLogs['json']['data'] ?? null, 'cli op:run log.list data');
        $cliOpRecords = E2eHarness::requireMapList($cliOpData['records'] ?? null, 'cli op:run log.list records');
        self::assertCount(1, $cliOpRecords);
        self::assertSame($corrId, $cliOpRecords[0]['correlation_id']);

        $cliTail = $harness->cliRun(['phrame', 'log:tail', '--correlation-id=' . $corrId, '--channel=routing', '--min-level=error', '--json']);
        self::assertSame(ExitCode::Ok, $cliTail['exitCode']);
        self::assertNotNull($cliTail['json']);
        $cliTailRecords = E2eHarness::requireMapList($cliTail['json']['records'] ?? null, 'cli log:tail records');
        self::assertCount(1, $cliTailRecords);
        self::assertSame($corrId, $cliTailRecords[0]['correlation_id']);

        // 5. Verify Admin UI /admin/logs renders the entry and links directly to /admin/audit?correlation_id=...
        $loginResponse = $harness->adminLogin('admin_logs', 'AdminPass123!');
        self::assertSame(302, $loginResponse->getStatusCode());
        $sessionCookie = E2eHarness::extractCookieValue($loginResponse);
        self::assertNotSame('', $sessionCookie);

        $logsPage = $harness->adminRequest(
            method: 'GET',
            uri: '/admin/logs?correlation_id=' . urlencode($corrId),
            sessionCookie: $sessionCookie,
        );
        self::assertSame(200, $logsPage->getStatusCode());
        $logsHtml = (string) $logsPage->getBody();
        self::assertStringContainsString($corrId, $logsHtml);
        self::assertStringContainsString('/admin/audit?correlation_id=' . $corrId, $logsHtml);
        self::assertStringNotContainsString($dsnPassword, $logsHtml);
        self::assertStringNotContainsString($bearerValue, $logsHtml);
    }

    /**
     * E2E Scenario 2:
     * SecretRedactionProcessor scrubs secrets both BEFORE {placeholder} interpolation
     * and AFTER custom phrame.log_processor services across HTTP, CLI, and MCP paths.
     */
    #[DataProvider('connectionProvider')]
    public function testSecretRedactionBeforeInterpolationAndAfterCustomProcessorsAcrossHttpCliMcp(
        string $dsn,
        string $expectedDriver,
    ): void {
        $this->prepareDatabase($dsn, $expectedDriver);
        $logDir = $this->createTempLogDir();

        $secrets = [
            'http_pass' => 'http-pass-placeholder',
            'http_token' => 'http-tok-placeholder',
            'http_dsn_pw' => 'http-dsn-placeholder',
            'cli_secret' => 'cli-sec-placeholder',
            'cli_api_key' => 'cli-key-placeholder',
            'mcp_passwd' => 'mcp-pass-placeholder',
            'mcp_bearer' => 'mcp-bearer-placeholder',
            'custom_api_key' => 'custom-proc-key-placeholder',
            'custom_auth' => 'custom-proc-auth-placeholder',
        ];

        $redactionProbeModule = new class ($secrets) implements ModuleInterface {
            /**
             * @param array<string, string> $secrets
             */
            public function __construct(
                private readonly array $secrets,
            ) {}

            public function name(): string
            {
                return 'test.logging_redaction_probe';
            }

            /** @return list<string> */
            public function dependencies(): array
            {
                return [LoggingModule::NAME];
            }

            public function register(ContainerBuilderInterface $builder): void
            {
                $secrets = $this->secrets;

                // Custom phrame.log_processor that injects sensitive extra keys AFTER interpolation.
                $builder->singleton(
                    'test.logging_redaction_probe.processor',
                    static fn(): LogProcessorProviderInterface => new class ($secrets) implements LogProcessorProviderInterface {
                        /**
                         * @param array<string, string> $secrets
                         */
                        public function __construct(private readonly array $secrets) {}

                        public function processorsForChannel(string $channel): array
                        {
                            $secrets = $this->secrets;

                            return [
                                new class ($secrets) implements ProcessorInterface {
                                    /**
                                     * @param array<string, string> $secrets
                                     */
                                    public function __construct(private readonly array $secrets) {}

                                    public function __invoke(LogRecord $record): LogRecord
                                    {
                                        return $record->with(extra: [
                                            ...$record->extra,
                                            'api_key' => $this->secrets['custom_api_key'],
                                            'authorization' => 'Bearer ' . $this->secrets['custom_auth'],
                                            'safe_meta' => 'kept-extra-value',
                                            'token_prefix' => 'pcms_safe_pref',
                                        ]);
                                    }
                                },
                            ];
                        }
                    },
                    [LogProcessorProviderInterface::SERVICE_TAG],
                );

                // HTTP route probe
                $builder->singleton(
                    'test.logging_redaction_probe.routes',
                    static fn(ContainerInterface $container): RouteProviderInterface => new class ($container, $secrets) implements RouteProviderInterface {
                        /**
                         * @param array<string, string> $secrets
                         */
                        public function __construct(
                            private readonly ContainerInterface $container,
                            private readonly array $secrets,
                        ) {}

                        public function registerRoutes(RouteCollection $routes): void
                        {
                            $container = $this->container;
                            $secrets = $this->secrets;

                            $routes->add(new Route(
                                name: 'test.log_redaction',
                                methods: ['GET'],
                                path: '/test/log-redaction',
                                handler: static function () use ($container, $secrets): ResponseInterface {
                                    $factory = $container->get(LoggerChannelFactoryInterface::class);
                                    $responseFactory = $container->get(ResponseFactoryInterface::class);
                                    $streamFactory = $container->get(StreamFactoryInterface::class);

                                    if (
                                        !$factory instanceof LoggerChannelFactoryInterface
                                        || !$responseFactory instanceof ResponseFactoryInterface
                                        || !$streamFactory instanceof StreamFactoryInterface
                                    ) {
                                        throw new RuntimeException('Required services unavailable.');
                                    }

                                    $factory->channel('api')->warning(
                                        'HTTP probe password={password} token={token} prefix={token_prefix}',
                                        [
                                            'password' => $secrets['http_pass'],
                                            'token' => $secrets['http_token'],
                                            'token_prefix' => 'pcms_http_ok',
                                            'nested' => [
                                                'dsn' => 'mysql://dbuser:' . $secrets['http_dsn_pw'] . '@db:3306/cms',
                                            ],
                                        ],
                                    );

                                    return $responseFactory->createResponse(200)
                                        ->withHeader('Content-Type', 'application/json')
                                        ->withBody($streamFactory->createStream('{"ok":true}'));
                                },
                            ));
                        }
                    },
                    [RouteProviderInterface::SERVICE_TAG],
                );

                // CLI command probe
                $builder->singleton(
                    'test.logging_redaction_probe.cli',
                    static fn(ContainerInterface $container): CommandInterface => new class ($container, $secrets) implements CommandInterface {
                        /**
                         * @param array<string, string> $secrets
                         */
                        public function __construct(
                            private readonly ContainerInterface $container,
                            private readonly array $secrets,
                        ) {}

                        public function name(): string
                        {
                            return 'test:log-redaction';
                        }

                        public function description(): string
                        {
                            return 'Emit redacted CLI log entry for E2E verification';
                        }

                        /** @return list<ArgumentDefinition> */
                        public function arguments(): array
                        {
                            return [];
                        }

                        /** @return list<OptionDefinition> */
                        public function options(): array
                        {
                            return [];
                        }

                        public function execute(CliInput $input, CliOutputInterface $output): ExitCode
                        {
                            $factory = $this->container->get(LoggerChannelFactoryInterface::class);
                            if (!$factory instanceof LoggerChannelFactoryInterface) {
                                throw new RuntimeException('LoggerChannelFactoryInterface unavailable.');
                            }

                            $factory->channel('cli')->warning(
                                'CLI probe secret={secret} key={api_key} id={token_id}',
                                [
                                    'secret' => $this->secrets['cli_secret'],
                                    'api_key' => $this->secrets['cli_api_key'],
                                    'token_id' => 'tok-cli-safe-1',
                                ],
                            );

                            $output->writeln('cli-logged');

                            return ExitCode::Ok;
                        }
                    },
                    [CliApplication::COMMAND_TAG],
                );

                // MCP-exposed Operation probe
                $builder->singleton(
                    'test.logging_redaction_probe.operation',
                    static fn(ContainerInterface $container): OperationInterface => new class ($container, $secrets) implements OperationInterface {
                        /**
                         * @param array<string, string> $secrets
                         */
                        public function __construct(
                            private readonly ContainerInterface $container,
                            private readonly array $secrets,
                        ) {}

                        public function metadata(): OperationMetadata
                        {
                            return new OperationMetadata(
                                name: 'test.log_redaction',
                                description: 'Emit redacted MCP log entry for E2E verification.',
                                inputSchema: [
                                    'type' => 'object',
                                    'properties' => [],
                                    'additionalProperties' => false,
                                ],
                                outputSchema: [
                                    'type' => 'object',
                                    'required' => ['logged'],
                                    'properties' => [
                                        'logged' => ['type' => 'boolean'],
                                    ],
                                ],
                                requiredPermissions: ['log.read'],
                                mutatesState: false,
                                supportsDryRun: false,
                            );
                        }

                        /** @param array<string, mixed> $input */
                        public function execute(array $input, ExecutionContext $context): OperationResult
                        {
                            $factory = $this->container->get(LoggerChannelFactoryInterface::class);
                            if (!$factory instanceof LoggerChannelFactoryInterface) {
                                throw new RuntimeException('LoggerChannelFactoryInterface unavailable.');
                            }

                            $factory->channel('mcp')->warning(
                                'MCP probe passwd={passwd} auth={authorization} prefix={token_prefix}',
                                [
                                    'passwd' => $this->secrets['mcp_passwd'],
                                    'authorization' => 'Bearer ' . $this->secrets['mcp_bearer'],
                                    'token_prefix' => 'pcms_mcp_ok',
                                ],
                            );

                            return new OperationResult(data: ['logged' => true], dryRun: false);
                        }
                    },
                    [OperationRegistry::OPERATION_TAG],
                );
            }

            public function boot(ContainerInterface $container): void {}
        };

        $harness = new E2eHarness(
            connectionDsn: $dsn,
            extraModules: [$redactionProbeModule],
            loggingModule: new LoggingModule(new LoggingConfig(
                sinks: [LogSink::File],
                level: Level::Debug,
                logDir: $logDir,
                registerErrorHandlers: false,
            )),
        );
        $this->activeHarness = $harness;

        $bootstrapAdmin = new AuthenticatedActor('bootstrap-admin', ActorType::Human, ['*']);
        $adminToken = $this->createAgentToken($harness, $bootstrapAdmin, 'mcp-redaction-agent', ['log.read']);

        // 1. Trigger HTTP path (carrying a real Bearer token)
        $httpResponse = $harness->httpRequest('GET', '/test/log-redaction', bearerToken: $adminToken);
        self::assertSame(200, $httpResponse->getStatusCode());

        // 2. Trigger CLI path
        $cliResult = $harness->cliRun(['phrame', 'test:log-redaction']);
        self::assertSame(ExitCode::Ok, $cliResult['exitCode']);

        // 3. Trigger MCP path
        $mcpResult = $harness->mcpCallTool('test_log_redaction', [], $adminToken);
        self::assertFalse($mcpResult['isError']);
        $mcpData = E2eHarness::requireStringMap($mcpResult['payload']['data'] ?? null, 'mcp tool data');
        self::assertTrue($mcpData['logged']);

        // Assert zero plaintext secret (and zero Bearer agent token) ever hit disk in the JSONL file.
        $rawJsonl = $this->readAllJsonlContent($logDir);
        self::assertStringNotContainsString($adminToken, $rawJsonl);
        foreach ($secrets as $label => $secretValue) {
            self::assertStringNotContainsString(
                $secretValue,
                $rawJsonl,
                sprintf('Plaintext secret "%s" leaked into JSONL log file.', $label),
            );
        }

        // Assert all 3 transport-tagged records via log.list with pre-interpolation AND post-processor redaction.
        $expectedProbes = [
            'http' => [
                'channel' => 'api',
                'message' => 'HTTP probe password=[REDACTED] token=[REDACTED] prefix=pcms_http_ok',
            ],
            'cli' => [
                'channel' => 'cli',
                'message' => 'CLI probe secret=[REDACTED] key=[REDACTED] id=tok-cli-safe-1',
            ],
            'mcp' => [
                'channel' => 'mcp',
                'message' => 'MCP probe passwd=[REDACTED] auth=[REDACTED] prefix=pcms_mcp_ok',
            ],
        ];

        foreach ($expectedProbes as $transport => $expected) {
            $queryResult = $harness->operationBus->execute(new OperationRequest(
                operation: LogListOperation::NAME,
                input: [
                    'transport' => $transport,
                    'channel' => $expected['channel'],
                    'level' => 'warning',
                ],
                context: new ExecutionContext($bootstrapAdmin, 'corr-check-' . $transport),
            ));

            $records = E2eHarness::requireMapList($queryResult->data['records'], 'records for ' . $transport);
            self::assertCount(1, $records, sprintf('Expected 1 warning record for transport "%s".', $transport));

            $record = $records[0];
            self::assertSame($expected['message'], $record['message']);

            $extra = E2eHarness::requireStringMap($record['extra'], 'extra for ' . $transport);
            self::assertSame(SecretRedactionProcessor::REDACTED_VALUE, $extra['api_key']);
            self::assertSame(SecretRedactionProcessor::REDACTED_VALUE, $extra['authorization']);
            self::assertSame('kept-extra-value', $extra['safe_meta']);
            self::assertSame('pcms_safe_pref', $extra['token_prefix']);

            if ($transport === 'http') {
                $context = E2eHarness::requireStringMap($record['context'], 'http context');
                $nested = E2eHarness::requireStringMap($context['nested'], 'http nested context');
                self::assertSame(SecretRedactionProcessor::REDACTED_VALUE, $nested['dsn']);
            }
        }
    }

    /**
     * E2E Scenario 3:
     * bin/phrame-mcp / MCP stdio JSON-RPC responses remain 100% clean on stdout
     * with zero log contamination (and LoggingConfig strictly forbids stdout sink).
     */
    #[DataProvider('connectionProvider')]
    public function testMcpStdioResponsesRemainCleanOnStdoutWithZeroLogContamination(
        string $dsn,
        string $expectedDriver,
    ): void {
        $this->prepareDatabase($dsn, $expectedDriver);
        $logDir = $this->createTempLogDir();

        // 1. LoggingConfig strictly prohibits "stdout" as a sink destination.
        $stdoutRejected = false;
        try {
            LoggingConfig::parseSinks('stderr,stdout');
        } catch (InvalidArgumentException $e) {
            $stdoutRejected = str_contains($e->getMessage(), 'stdout');
        }
        self::assertTrue($stdoutRejected, 'LoggingConfig::parseSinks must strictly reject stdout.');

        // 2. Register an MCP-exposed failing tool that logs warnings and throws a RuntimeException.
        $failingToolModule = new class implements ModuleInterface {
            public function name(): string
            {
                return 'test.mcp_stdio_noisy_tool';
            }

            /** @return list<string> */
            public function dependencies(): array
            {
                return [LoggingModule::NAME];
            }

            public function register(ContainerBuilderInterface $builder): void
            {
                $builder->singleton(
                    'test.mcp_stdio_noisy_tool.op',
                    static fn(ContainerInterface $container): OperationInterface => new class ($container) implements OperationInterface {
                        public function __construct(private readonly ContainerInterface $container) {}

                        public function metadata(): OperationMetadata
                        {
                            return new OperationMetadata(
                                name: 'test.stdio_explode',
                                description: 'Logs operational diagnostics and throws to test MCP stdio stdout purity.',
                                inputSchema: [
                                    'type' => 'object',
                                    'properties' => [],
                                    'additionalProperties' => false,
                                ],
                                outputSchema: [
                                    'type' => 'object',
                                    'properties' => [],
                                ],
                                requiredPermissions: ['log.read'],
                                mutatesState: false,
                                supportsDryRun: false,
                            );
                        }

                        /** @param array<string, mixed> $input */
                        public function execute(array $input, ExecutionContext $context): OperationResult
                        {
                            $factory = $this->container->get(LoggerChannelFactoryInterface::class);
                            if ($factory instanceof LoggerChannelFactoryInterface) {
                                $factory->channel('mcp')->warning('Noisy tool warning before failure.');
                            }

                            throw new RuntimeException('Simulated MCP tool crash with Bearer example-mcp-crash-tok');
                        }
                    },
                    [OperationRegistry::OPERATION_TAG],
                );
            }

            public function boot(ContainerInterface $container): void {}
        };

        $harness = new E2eHarness(
            connectionDsn: $dsn,
            extraModules: [$failingToolModule],
            loggingModule: new LoggingModule(new LoggingConfig(
                sinks: [LogSink::File],
                level: Level::Debug,
                logDir: $logDir,
                registerErrorHandlers: false,
            )),
        );
        $this->activeHarness = $harness;

        // Wire a MonologChannelFactory with BOTH LogSink::Stderr (directed to an isolated stderr stream)
        // and LogSink::File into McpServer + StdioTransport so we prove stderr sink receives logs
        // while stdout receives ONLY pure JSON-RPC 2.0 response frames.
        $capturedLogStderr = fopen('php://memory', 'w+b');
        $stdioInput = fopen('php://memory', 'w+b');
        $stdioStdout = fopen('php://memory', 'w+b');
        $stdioError = fopen('php://memory', 'w+b');

        if ($capturedLogStderr === false || $stdioInput === false || $stdioStdout === false || $stdioError === false) {
            self::fail('Unable to open php://memory streams for MCP stdio test.');
        }

        try {
            $stdioConfig = new LoggingConfig(
                sinks: [LogSink::Stderr, LogSink::File],
                level: Level::Debug,
                format: LogFormat::Json,
                logDir: $logDir,
                registerErrorHandlers: false,
            );
            $stdioLoggerFactory = new MonologChannelFactory(
                config: $stdioConfig,
                contextStore: $harness->logContext,
                stderrStream: $capturedLogStderr,
            );

            $container = $harness->kernel->container();
            $baseServer = $container->get(McpServerInterface::class);
            self::assertInstanceOf(McpServer::class, $baseServer);

            $transport = new StdioTransport(
                server: $baseServer,
                input: $stdioInput,
                output: $stdioStdout,
                error: $stdioError,
                loggerFactory: $stdioLoggerFactory,
                logContext: $harness->logContext,
            );

            // Feed 4 frames: initialize, malformed JSON (triggers warning log), failing tool call (triggers error log),
            // and resources/read on phrame://logs/recent.
            $frames = [
                json_encode(['jsonrpc' => '2.0', 'id' => 1, 'method' => 'initialize', 'params' => new \stdClass()], JSON_THROW_ON_ERROR),
                '{malformed-json-frame',
                json_encode([
                    'jsonrpc' => '2.0',
                    'id' => 2,
                    'method' => 'tools/call',
                    'params' => ['name' => 'test_stdio_explode', 'arguments' => new \stdClass()],
                ], JSON_THROW_ON_ERROR),
                json_encode([
                    'jsonrpc' => '2.0',
                    'id' => 3,
                    'method' => 'resources/read',
                    'params' => ['uri' => 'phrame://logs/recent'],
                ], JSON_THROW_ON_ERROR),
            ];

            fwrite($stdioInput, implode("\n", $frames) . "\n");
            rewind($stdioInput);

            $stdioActor = new AuthenticatedActor('stdio-e2e-agent', ActorType::Agent, ['log.read']);

            ob_start();
            try {
                $transport->run($stdioActor);
            } finally {
                $leakedPhpStdout = ob_get_clean();
            }

            // PHP stdout buffer must have ZERO bytes written.
            self::assertSame('', $leakedPhpStdout);

            // Every single line on MCP stdout stream must be a valid JSON-RPC 2.0 frame.
            rewind($stdioStdout);
            $stdoutRaw = stream_get_contents($stdioStdout);
            self::assertIsString($stdoutRaw);

            $stdoutLines = array_values(array_filter(
                explode("\n", trim($stdoutRaw)),
                static fn(string $line): bool => $line !== '',
            ));
            self::assertCount(4, $stdoutLines, 'Expected exactly 4 pure JSON-RPC response lines on stdout.');

            $decodedFrames = [];
            foreach ($stdoutLines as $index => $line) {
                $frame = json_decode($line, true, 512, JSON_THROW_ON_ERROR);
                $frameMap = E2eHarness::requireStringMap($frame, sprintf('stdout frame %d', $index));
                self::assertSame('2.0', $frameMap['jsonrpc'] ?? null);
                self::assertArrayNotHasKey('channel', $frameMap);
                self::assertArrayNotHasKey('level', $frameMap);
                $decodedFrames[] = $frameMap;
            }

            // Frame 0: initialize succeeded
            self::assertSame(1, $decodedFrames[0]['id']);
            self::assertArrayHasKey('result', $decodedFrames[0]);

            // Frame 1: malformed JSON produced clean JSON-RPC Parse Error frame
            self::assertNull($decodedFrames[1]['id']);
            $parseErr = E2eHarness::requireStringMap($decodedFrames[1]['error'], 'parse error');
            self::assertSame(JsonRpcError::PARSE_ERROR, $parseErr['code']);

            // Frame 2: failing tool returned clean JSON-RPC internal error frame (no stack trace or log leakage)
            self::assertSame(2, $decodedFrames[2]['id']);
            $toolError = E2eHarness::requireStringMap($decodedFrames[2]['error'] ?? null, 'failing tool error');
            self::assertSame(JsonRpcError::INTERNAL_ERROR, $toolError['code']);
            self::assertStringNotContainsString('example-mcp-crash-tok', is_string($toolError['message'] ?? null) ? $toolError['message'] : '');

            // Frame 3: resources/read phrame://logs/recent succeeded and contains the redacted warning/error logs
            self::assertSame(3, $decodedFrames[3]['id']);
            $resResult = E2eHarness::requireStringMap($decodedFrames[3]['result'], 'logs/recent result');
            $contents = E2eHarness::requireMapList($resResult['contents'], 'logs/recent contents');
            self::assertCount(1, $contents);
            $recentText = is_string($contents[0]['text'] ?? null) ? $contents[0]['text'] : '';
            self::assertStringContainsString('Noisy tool warning before failure.', $recentText);
            self::assertStringNotContainsString('example-mcp-crash-tok', $recentText);

            // Meanwhile, the stderr log sink DID receive the structured JSON log line for the malformed frame.
            rewind($capturedLogStderr);
            $stderrLogOutput = stream_get_contents($capturedLogStderr);
            self::assertIsString($stderrLogOutput);
            self::assertStringContainsString('Rejected malformed JSON-RPC frame.', $stderrLogOutput);
            self::assertStringContainsString('"transport":"mcp"', $stderrLogOutput);

            // Ambient log context must be cleanly cleared after StdioTransport returns (no cross-request leak).
            self::assertSame([], $harness->logContext->all());
        } finally {
            fclose($capturedLogStderr);
            fclose($stdioInput);
            fclose($stdioStdout);
            fclose($stdioError);
        }
    }

    /**
     * E2E Scenario 4:
     * RBAC enforcement on log.list (log.read), log.prune (log.admin),
     * phrame://logs/recent, and /admin/logs across unprivileged, log.read, and log.admin actors.
     */
    #[DataProvider('connectionProvider')]
    public function testRbacEnforcementAcrossOperationsMcpAndAdminLogs(
        string $dsn,
        string $expectedDriver,
    ): void {
        $this->prepareDatabase($dsn, $expectedDriver);
        $logDir = $this->createTempLogDir();

        $harness = new E2eHarness(
            connectionDsn: $dsn,
            loggingModule: new LoggingModule(new LoggingConfig(
                sinks: [LogSink::File],
                level: Level::Info,
                logDir: $logDir,
                registerErrorHandlers: false,
            )),
        );
        $this->activeHarness = $harness;

        $bootstrapAdmin = new AuthenticatedActor('bootstrap-admin', ActorType::Human, ['*']);

        // Seed an operational warning log entry + an expired rotated file for log.prune verification.
        $seedCorrId = 'corr-rbac-seed-001';
        $harness->logContext->with(['correlation_id' => $seedCorrId, 'transport' => 'internal'], static function () use ($harness): void {
            $harness->loggerFactory->channel('app')->warning('RBAC diagnostic seed entry');
        });
        $expiredFile = $logDir . '/phrame-2020-01-01.jsonl';
        file_put_contents(
            $expiredFile,
            '{"timestamp":"2020-01-01T00:00:00.000000+00:00","level":"warning","channel":"app","message":"old entry","context":{},"extra":{}}' . "\n",
        );

        // Create 3 distinct roles & human users & scoped MCP agent tokens:
        // 1. unprivileged: admin.access + entity.read (NO log.read, NO log.admin)
        // 2. reader: admin.access + log.read (NO log.admin, NO audit.read)
        // 3. log_admin: admin.access + log.read + log.admin + audit.read
        $unprivRoleId = $this->createRole($harness, $bootstrapAdmin, 'basic_editor', ['admin.access', 'entity.read']);
        $readerRoleId = $this->createRole($harness, $bootstrapAdmin, 'log_reader', ['admin.access', 'log.read']);
        $logAdminRoleId = $this->createRole($harness, $bootstrapAdmin, 'log_admin', ['admin.access', 'log.read', 'log.admin', 'audit.read']);

        $this->createUser($harness, $bootstrapAdmin, 'basic_user', 'BasicPass123!', [$unprivRoleId]);
        $this->createUser($harness, $bootstrapAdmin, 'reader_user', 'ReaderPass123!', [$readerRoleId]);
        $this->createUser($harness, $bootstrapAdmin, 'logadmin_user', 'LogAdminPass123!', [$logAdminRoleId]);

        $unprivToken = $this->createAgentToken($harness, $bootstrapAdmin, 'unpriv-agent', ['entity.read']);
        $readerToken = $this->createAgentToken($harness, $bootstrapAdmin, 'reader-agent', ['log.read']);
        $logAdminToken = $this->createAgentToken($harness, $bootstrapAdmin, 'logadmin-agent', ['log.read', 'log.admin']);

        $unprivActor = new AuthenticatedActor('actor-unpriv', ActorType::Agent, ['entity.read']);
        $readerActor = new AuthenticatedActor('actor-reader', ActorType::Agent, ['log.read']);
        $logAdminActor = new AuthenticatedActor('actor-logadmin', ActorType::Agent, ['log.read', 'log.admin']);

        // --- A. OperationBus RBAC (log.list & log.prune) ---
        $this->assertAuthorizationDenied(static function () use ($harness, $unprivActor): void {
            $harness->operationBus->execute(new OperationRequest(
                operation: LogListOperation::NAME,
                input: [],
                context: new ExecutionContext($unprivActor, 'corr-rbac-1'),
            ));
        });

        $this->assertAuthorizationDenied(static function () use ($harness, $unprivActor): void {
            $harness->operationBus->execute(new OperationRequest(
                operation: LogPruneOperation::NAME,
                input: ['older_than_days' => 30],
                context: new ExecutionContext($unprivActor, 'corr-rbac-2', dryRun: true),
            ));
        });

        // Reader can execute log.list, but NOT log.prune.
        $readerList = $harness->operationBus->execute(new OperationRequest(
            operation: LogListOperation::NAME,
            input: ['correlation_id' => $seedCorrId],
            context: new ExecutionContext($readerActor, 'corr-rbac-3'),
        ));
        self::assertSame(1, $readerList->data['count']);

        $this->assertAuthorizationDenied(static function () use ($harness, $readerActor): void {
            $harness->operationBus->execute(new OperationRequest(
                operation: LogPruneOperation::NAME,
                input: ['older_than_days' => 30],
                context: new ExecutionContext($readerActor, 'corr-rbac-4', dryRun: true),
            ));
        });

        // Log-admin can execute log.prune in dry_run mode (no deletion) and live mode (deletes expired file).
        $dryPrune = $harness->operationBus->execute(new OperationRequest(
            operation: LogPruneOperation::NAME,
            input: ['older_than_days' => 30],
            context: new ExecutionContext($logAdminActor, 'corr-rbac-5', dryRun: true),
        ));
        self::assertTrue($dryPrune->data['dry_run']);
        self::assertSame(1, $dryPrune->data['files_pruned']);
        self::assertFileExists($expiredFile);

        $livePrune = $harness->operationBus->execute(new OperationRequest(
            operation: LogPruneOperation::NAME,
            input: ['older_than_days' => 30],
            context: new ExecutionContext($logAdminActor, 'corr-rbac-6', dryRun: false),
        ));
        self::assertFalse($livePrune->data['dry_run']);
        self::assertSame(1, $livePrune->data['files_pruned']);
        self::assertFileDoesNotExist($expiredFile);

        // --- B. MCP RBAC (tools/list, tools/call, resources/list, resources/read phrame://logs/recent) ---
        $unprivTools = $this->listMcpToolNames($harness, $unprivToken);
        self::assertNotContains('log_list', $unprivTools);
        self::assertNotContains('log_prune', $unprivTools);

        $unprivResources = $this->listMcpResourceUris($harness, $unprivToken);
        self::assertNotContains('phrame://logs/recent', $unprivResources);

        $unprivReadRpc = $harness->mcpRequest('resources/read', ['uri' => 'phrame://logs/recent'], $unprivToken, 10);
        self::assertArrayHasKey('error', $unprivReadRpc);
        $unprivReadErr = E2eHarness::requireStringMap($unprivReadRpc['error'], 'unpriv resource read error');
        self::assertSame(-32003, $unprivReadErr['code']);

        // Reader sees log_list + phrame://logs/recent, but NOT log_prune.
        $readerTools = $this->listMcpToolNames($harness, $readerToken);
        self::assertContains('log_list', $readerTools);
        self::assertNotContains('log_prune', $readerTools);

        $readerResources = $this->listMcpResourceUris($harness, $readerToken);
        self::assertContains('phrame://logs/recent', $readerResources);

        $readerReadRpc = $harness->mcpRequest('resources/read', ['uri' => 'phrame://logs/recent'], $readerToken, 11);
        self::assertArrayHasKey('result', $readerReadRpc);
        $readerResResult = E2eHarness::requireStringMap($readerReadRpc['result'], 'reader logs/recent');
        $readerContents = E2eHarness::requireMapList($readerResResult['contents'], 'reader contents');
        $readerText = is_string($readerContents[0]['text'] ?? null) ? $readerContents[0]['text'] : '';
        self::assertStringContainsString('RBAC diagnostic seed entry', $readerText);

        $readerPruneCall = $harness->mcpCallTool('log_prune', ['older_than_days' => 30, 'dry_run' => true], $readerToken, 12);
        self::assertTrue($readerPruneCall['isError']);

        // Log-admin sees BOTH log_list and log_prune and can execute log_prune via MCP.
        $logAdminTools = $this->listMcpToolNames($harness, $logAdminToken);
        self::assertContains('log_list', $logAdminTools);
        self::assertContains('log_prune', $logAdminTools);

        $logAdminPruneCall = $harness->mcpCallTool('log_prune', ['older_than_days' => 30, 'dry_run' => true], $logAdminToken, 13);
        self::assertFalse($logAdminPruneCall['isError']);
        self::assertTrue($logAdminPruneCall['payload']['dry_run']);

        // --- C. Admin UI /admin/logs RBAC ---
        // 1. Unauthenticated -> 302 redirect to /admin/login
        $anonResp = $harness->adminRequest('GET', '/admin/logs');
        self::assertSame(302, $anonResp->getStatusCode());
        self::assertStringContainsString('/admin/login', $anonResp->getHeaderLine('Location'));

        // 2. Authenticated user without log.read -> 403 Forbidden
        $basicCookie = E2eHarness::extractCookieValue($harness->adminLogin('basic_user', 'BasicPass123!'));
        self::assertNotSame('', $basicCookie);
        $basicLogsResp = $harness->adminRequest('GET', '/admin/logs', $basicCookie);
        self::assertSame(403, $basicLogsResp->getStatusCode());
        self::assertStringContainsString('log.read', (string) $basicLogsResp->getBody());

        // 3. Authenticated user with log.read (no audit.read) -> 200 OK, no /admin/audit cross-link
        $readerCookie = E2eHarness::extractCookieValue($harness->adminLogin('reader_user', 'ReaderPass123!'));
        self::assertNotSame('', $readerCookie);
        $readerLogsResp = $harness->adminRequest('GET', '/admin/logs', $readerCookie);
        self::assertSame(200, $readerLogsResp->getStatusCode());
        $readerLogsHtml = (string) $readerLogsResp->getBody();
        self::assertStringContainsString('RBAC diagnostic seed entry', $readerLogsHtml);
        self::assertStringNotContainsString('/admin/audit?correlation_id=' . $seedCorrId, $readerLogsHtml);

        // 4. Authenticated user with log.read + audit.read -> 200 OK WITH /admin/audit cross-link
        $logAdminCookie = E2eHarness::extractCookieValue($harness->adminLogin('logadmin_user', 'LogAdminPass123!'));
        self::assertNotSame('', $logAdminCookie);
        $logAdminLogsResp = $harness->adminRequest('GET', '/admin/logs', $logAdminCookie);
        self::assertSame(200, $logAdminLogsResp->getStatusCode());
        $logAdminLogsHtml = (string) $logAdminLogsResp->getBody();
        self::assertStringContainsString('RBAC diagnostic seed entry', $logAdminLogsHtml);
        self::assertStringContainsString('/admin/audit?correlation_id=' . $seedCorrId, $logAdminLogsHtml);
    }

    /**
     * E2E Scenario 5:
     * Opt-in db ring-buffer sink writes warning+ entries with ascending Monolog level_rank,
     * respects min_level queries, and trips its circuit breaker cleanly on DB failure.
     */
    #[DataProvider('connectionProvider')]
    public function testOptInDbRingBufferSinkLevelRanksMinLevelAndCircuitBreaker(
        string $dsn,
        string $expectedDriver,
    ): void {
        $this->prepareDatabase($dsn, $expectedDriver);
        $logDir = $this->createTempLogDir();

        $fallbackCollector = new class {
            /** @var list<string> */
            public array $warnings = [];
        };

        // Override FallbackStreamWriter so circuit-breaker warnings are captured cleanly without stderr noise.
        $fallbackCaptureModule = new class ($fallbackCollector) implements ModuleInterface {
            public function __construct(
                private readonly object $collector,
            ) {}

            public function name(): string
            {
                return 'test.logging_fallback_capture';
            }

            /** @return list<string> */
            public function dependencies(): array
            {
                return [LoggingModule::NAME];
            }

            public function register(ContainerBuilderInterface $builder): void
            {
                $collector = $this->collector;

                $builder->singleton(
                    FallbackStreamWriter::class,
                    static fn(): FallbackStreamWriter => new FallbackStreamWriter(
                        writer: static function (string $line) use ($collector): void {
                            if (property_exists($collector, 'warnings') && is_array($collector->warnings)) {
                                $collector->warnings[] = $line;
                            }
                        },
                    ),
                );
            }

            public function boot(ContainerInterface $container): void {}
        };

        $harness = new E2eHarness(
            connectionDsn: $dsn,
            extraModules: [$fallbackCaptureModule],
            loggingModule: new LoggingModule(new LoggingConfig(
                sinks: [LogSink::Db, LogSink::File],
                level: Level::Debug,
                logDir: $logDir,
                dbLevel: Level::Warning,
                dbMaxRows: 100,
                registerErrorHandlers: false,
            )),
            installLoggingSchema: true,
        );
        $this->activeHarness = $harness;

        // Verify SchemaInstallRunner reports phrame.logging installed and LogReaderInterface selected DatabaseLogReader.
        $schemaRunner = $harness->kernel->container()->get(SchemaInstallRunner::class);
        self::assertInstanceOf(SchemaInstallRunner::class, $schemaRunner);
        $statusMap = [];
        foreach ($schemaRunner->status() as $entry) {
            $statusMap[$entry['name']] = $entry['installed'];
        }
        self::assertTrue($statusMap[LoggingModule::NAME] ?? false);

        $reader = $harness->kernel->container()->get(LogReaderInterface::class);
        self::assertInstanceOf(DatabaseLogReader::class, $reader);
        self::assertSame(LogReaderInterface::SOURCE_DB, $reader->source());
        self::assertTrue($reader->isAvailable());

        // Emit all 8 PSR-3 severity levels on channel "entity".
        $logger = $harness->loggerFactory->channel('entity');
        $logger->debug('db-sink debug ignored');
        $logger->info('db-sink info ignored');
        $logger->notice('db-sink notice ignored');
        $logger->warning('db-sink warning kept');
        $logger->error('db-sink error kept');
        $logger->critical('db-sink critical kept');
        $logger->alert('db-sink alert kept');
        $logger->emergency('db-sink emergency kept');

        // 1. Inspect raw phrame_log_entries rows: only warning+ persisted, with ascending Monolog level_rank.
        $rows = $harness->connection->query()
            ->table(LoggingSchemaInstaller::TABLE_LOG_ENTRIES)
            ->orderBy('seq', 'ASC')
            ->get();

        self::assertCount(5, $rows);
        self::assertSame(
            ['warning', 'error', 'critical', 'alert', 'emergency'],
            array_map(
                static fn(array $row): string => is_string($row['level'] ?? null) ? $row['level'] : '',
                $rows,
            ),
        );
        self::assertSame(
            [
                Level::Warning->value,
                Level::Error->value,
                Level::Critical->value,
                Level::Alert->value,
                Level::Emergency->value,
            ],
            array_map(
                static fn(array $row): int => is_numeric($row['level_rank'] ?? null) ? (int) $row['level_rank'] : -1,
                $rows,
            ),
        );

        // 2. Verify log.list queries DatabaseLogReader and respects min_level filtering.
        $admin = new AuthenticatedActor('db-log-admin', ActorType::Human, ['*']);

        $minLevelExpectations = [
            'warning' => 5,
            'error' => 4,
            'critical' => 3,
            'alert' => 2,
            'emergency' => 1,
        ];

        foreach ($minLevelExpectations as $minLevel => $expectedCount) {
            $res = $harness->operationBus->execute(new OperationRequest(
                operation: LogListOperation::NAME,
                input: [
                    'channel' => 'entity',
                    'min_level' => $minLevel,
                ],
                context: new ExecutionContext($admin, 'corr-db-min-' . $minLevel),
            ));

            self::assertSame('db', $res->data['source']);
            self::assertTrue($res->data['available']);
            self::assertSame($expectedCount, $res->data['total']);
            self::assertSame($expectedCount, $res->data['count']);
        }

        // 3. Simulate DB failure by dropping phrame_log_entries -> circuit breaker must trip cleanly without throwing.
        $harness->connection->schema()->dropTableIfExists(LoggingSchemaInstaller::TABLE_LOG_ENTRIES);

        $logger->error('db failure trigger entry');
        self::assertCount(1, $fallbackCollector->warnings);
        self::assertStringContainsString('DatabaseLogHandler failed', $fallbackCollector->warnings[0]);
        self::assertStringContainsString('disabling DB sink', $fallbackCollector->warnings[0]);

        // Re-create the table and emit another error: because the circuit breaker tripped for this process,
        // DatabaseLogHandler MUST NOT write to DB or emit a second fallback warning, while sibling file sink still works.
        $installer = $harness->kernel->container()->get(LoggingSchemaInstaller::class);
        self::assertInstanceOf(LoggingSchemaInstaller::class, $installer);
        $installer->install();

        $logger->critical('post-circuit-breaker entry');

        self::assertSame(
            0,
            $harness->connection->query()->table(LoggingSchemaInstaller::TABLE_LOG_ENTRIES)->count(),
            'Tripped DatabaseLogHandler circuit breaker must skip subsequent DB writes in this process.',
        );
        self::assertCount(1, $fallbackCollector->warnings, 'Tripped circuit breaker must not repeat fallback warnings.');

        // Sibling file sink remained healthy throughout the DB failure.
        $rawJsonl = $this->readAllJsonlContent($logDir);
        self::assertStringContainsString('db failure trigger entry', $rawJsonl);
        self::assertStringContainsString('post-circuit-breaker entry', $rawJsonl);
    }

    private function prepareDatabase(string $dsn, string $expectedDriver): void
    {
        E2eDatabaseConfig::assertDriverAvailable($dsn, $expectedDriver);
        E2eDatabaseConfig::resetDatabase($dsn);
        if (E2eDatabaseConfig::isExternalDsn($dsn)) {
            $this->externalDsn = $dsn;
        }
    }

    private function createTempLogDir(): string
    {
        $base = sys_get_temp_dir() . '/phrame-e2e-logs-' . bin2hex(random_bytes(8));
        if (!mkdir($base, 0o750, true) && !is_dir($base)) {
            throw new RuntimeException(sprintf('Unable to create temp log directory "%s".', $base));
        }

        $this->tempDirs[] = $base;

        return $base;
    }

    private function readAllJsonlContent(string $logDir): string
    {
        $files = glob($logDir . '/phrame-*.jsonl');
        if (!is_array($files) || $files === []) {
            self::fail(sprintf('Expected at least one phrame-*.jsonl file in "%s".', $logDir));
        }

        $combined = '';
        foreach ($files as $file) {
            $contents = file_get_contents($file);
            self::assertIsString($contents);
            $combined .= $contents;
        }

        return $combined;
    }

    /**
     * @param list<string> $permissions
     */
    private function createRole(
        E2eHarness $harness,
        AuthenticatedActor $actor,
        string $name,
        array $permissions,
    ): string {
        $result = $harness->operationBus->execute(new OperationRequest(
            operation: 'role.create',
            input: [
                'name' => $name,
                'label' => ucfirst($name),
                'permissions' => $permissions,
            ],
            context: new ExecutionContext($actor, 'corr-role-' . $name),
        ));

        $role = E2eHarness::requireStringMap($result->data['role'], 'created role');
        $id = $role['id'] ?? null;
        if (!is_string($id) || $id === '') {
            throw new RuntimeException(sprintf('Role "%s" missing string id.', $name));
        }

        return $id;
    }

    /**
     * @param list<string> $roleIds
     */
    private function createUser(
        E2eHarness $harness,
        AuthenticatedActor $actor,
        string $username,
        string $password,
        array $roleIds,
    ): void {
        $harness->operationBus->execute(new OperationRequest(
            operation: 'user.create',
            input: [
                'username' => $username,
                'email' => $username . '@example.test',
                'password' => $password,
                'role_ids' => $roleIds,
            ],
            context: new ExecutionContext($actor, 'corr-user-' . $username),
        ));
    }

    /**
     * @param list<string> $scopes
     */
    private function createAgentToken(
        E2eHarness $harness,
        AuthenticatedActor $actor,
        string $name,
        array $scopes,
    ): string {
        $result = $harness->operationBus->execute(new OperationRequest(
            operation: 'agent_token.create',
            input: [
                'name' => $name,
                'scopes' => $scopes,
            ],
            context: new ExecutionContext($actor, 'corr-token-' . $name),
        ));

        $plaintext = $result->data['plaintext_token'] ?? null;
        if (!is_string($plaintext) || $plaintext === '') {
            throw new RuntimeException(sprintf('Agent token "%s" missing plaintext_token.', $name));
        }

        return $plaintext;
    }

    /**
     * @return list<string>
     */
    private function listMcpToolNames(E2eHarness $harness, string $bearerToken): array
    {
        $rpc = $harness->mcpRequest('tools/list', [], $bearerToken);
        $result = E2eHarness::requireStringMap($rpc['result'] ?? null, 'tools/list result');
        $tools = E2eHarness::requireMapList($result['tools'] ?? null, 'tools/list tools');

        return array_values(array_map(
            static fn(array $tool): string => is_string($tool['name'] ?? null) ? $tool['name'] : '',
            $tools,
        ));
    }

    /**
     * @return list<string>
     */
    private function listMcpResourceUris(E2eHarness $harness, string $bearerToken): array
    {
        $rpc = $harness->mcpRequest('resources/list', [], $bearerToken);
        $result = E2eHarness::requireStringMap($rpc['result'] ?? null, 'resources/list result');
        $resources = E2eHarness::requireMapList($result['resources'] ?? null, 'resources/list resources');

        return array_values(array_map(
            static fn(array $resource): string => is_string($resource['uri'] ?? null) ? $resource['uri'] : '',
            $resources,
        ));
    }

    /**
     * @param callable(): void $callback
     */
    private function assertAuthorizationDenied(callable $callback): void
    {
        try {
            $callback();
            self::fail('Expected AuthorizationException to be thrown.');
        } catch (AuthorizationException) {
            $this->addToAssertionCount(1);
        }
    }

    private static function removeDirectory(string $dir): void
    {
        if (!is_dir($dir)) {
            return;
        }

        $entries = scandir($dir);
        if (is_array($entries)) {
            foreach ($entries as $entry) {
                if ($entry === '.' || $entry === '..') {
                    continue;
                }

                $path = $dir . DIRECTORY_SEPARATOR . $entry;
                if (is_dir($path) && !is_link($path)) {
                    self::removeDirectory($path);
                } else {
                    @unlink($path);
                }
            }
        }

        @rmdir($dir);
    }
}
