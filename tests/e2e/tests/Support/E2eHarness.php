<?php

declare(strict_types=1);

namespace PhrameCms\E2e\Tests\Support;

use Nyholm\Psr7\Factory\Psr17Factory;
use PhrameCms\Admin\AdminModule;
use PhrameCms\Api\ApiModule;
use PhrameCms\Cli\CliApplication;
use PhrameCms\Cli\CliModule;
use PhrameCms\Cli\ExitCode;
use PhrameCms\Config\ConfigModule;
use PhrameCms\Config\Contract\ConfigStorageInterface;
use PhrameCms\Config\Contract\SnapshotStoreInterface;
use PhrameCms\Config\Storage\DatabaseConfigStorage;
use PhrameCms\Config\Storage\DatabaseSnapshotStore;
use PhrameCms\Config\Storage\InMemoryConfigStorage;
use PhrameCms\Core\Contract\LogContextStoreInterface;
use PhrameCms\Core\Contract\LoggerChannelFactoryInterface;
use PhrameCms\Core\Contract\ModuleInterface;
use PhrameCms\Core\Contract\OperationInterface;
use PhrameCms\Core\Kernel;
use PhrameCms\Core\Operation\OperationBus;
use PhrameCms\Core\Operation\OperationRegistry;
use PhrameCms\Database\Contract\ConnectionInterface;
use PhrameCms\Database\DatabaseModule;
use PhrameCms\Entity\EntityModule;
use PhrameCms\Form\FormModule;
use PhrameCms\Logging\Config\LoggingConfig;
use PhrameCms\Logging\Config\LogSink;
use PhrameCms\Logging\LoggingModule;
use PhrameCms\Logging\Schema\LoggingSchemaInstaller;
use PhrameCms\Mcp\McpModule;
use PhrameCms\Proposal\ProposalModule;
use PhrameCms\Routing\HttpKernel;
use PhrameCms\Routing\Middleware\CsrfMiddleware;
use PhrameCms\Routing\RoutingModule;
use PhrameCms\Theme\ThemeModule;
use PhrameCms\User\Contract\AuditRepositoryInterface;
use PhrameCms\User\Http\SessionCookie;
use PhrameCms\User\UserModule;
use Psr\Container\ContainerInterface;
use Psr\Http\Message\ResponseInterface;
use RuntimeException;

final readonly class E2eHarness
{
    public Kernel $kernel;
    public ConnectionInterface $connection;
    public OperationBus $operationBus;
    public OperationRegistry $operationRegistry;
    public HttpKernel $httpKernel;
    public CliApplication $cli;
    public AuditRepositoryInterface $auditRepository;
    public LoggerChannelFactoryInterface $loggerFactory;
    public LogContextStoreInterface $logContext;
    public Psr17Factory $psr17;
    public InMemoryConfigStorage $syncStorage;

    /**
     * @param list<ModuleInterface> $extraModules
     */
    public function __construct(
        string $connectionDsn,
        array $extraModules = [],
        ?ThemeModule $themeModule = null,
        ?FormModule $formModule = null,
        ?AdminModule $adminModule = null,
        bool $includeAdmin = true,
        ?LoggingModule $loggingModule = null,
        bool $installLoggingSchema = false,
    ) {
        $syncStorage = new InMemoryConfigStorage();

        $modules = [
            $loggingModule ?? new LoggingModule(new LoggingConfig(
                sinks: [LogSink::Null],
                registerErrorHandlers: false,
            )),
            new DatabaseModule($connectionDsn),
            new ConfigModule(
                storage: static fn(ContainerInterface $c): ConfigStorageInterface => new DatabaseConfigStorage(
                    self::resolveService($c, ConnectionInterface::class),
                ),
                snapshotStore: static fn(ContainerInterface $c): SnapshotStoreInterface => new DatabaseSnapshotStore(
                    self::resolveService($c, ConnectionInterface::class),
                ),
                syncStorage: $syncStorage,
            ),
            new RoutingModule(),
            new UserModule(),
            new EntityModule(),
            $themeModule ?? new ThemeModule(),
            $formModule ?? new FormModule(),
            new ApiModule(),
            new McpModule(auditDefaultLimit: 100),
            new CliModule(),
            new ProposalModule(),
        ];

        if ($includeAdmin) {
            $modules[] = $adminModule ?? new AdminModule();
        }

        $this->kernel = new Kernel([
            ...$modules,
            ...$extraModules,
        ]);
        $this->kernel->boot();

        $container = $this->kernel->container();

        if ($installLoggingSchema && $container->has(LoggingSchemaInstaller::class)) {
            self::resolveService($container, LoggingSchemaInstaller::class)->install();
        }

        $this->syncStorage = $syncStorage;
        $this->connection = self::resolveService($container, ConnectionInterface::class);
        $this->operationBus = self::resolveService($container, OperationBus::class);
        $this->operationRegistry = self::resolveService($container, OperationRegistry::class);
        $this->httpKernel = self::resolveService($container, HttpKernel::class);
        $this->cli = self::resolveService($container, CliApplication::class);
        $this->auditRepository = self::resolveService($container, AuditRepositoryInterface::class);
        $this->loggerFactory = self::resolveService($container, LoggerChannelFactoryInterface::class);
        $this->logContext = self::resolveService($container, LogContextStoreInterface::class);
        $this->psr17 = self::resolveService($container, Psr17Factory::class);
    }

    /**
     * @param array<string, mixed>|string|null $body
     * @param array<string, string> $headers
     */
    public function httpRequest(
        string $method,
        string $uri,
        ?string $bearerToken = null,
        array|string|null $body = null,
        array $headers = [],
    ): ResponseInterface {
        $request = $this->psr17->createServerRequest($method, $uri);

        $queryString = parse_url($uri, PHP_URL_QUERY);
        if (is_string($queryString) && $queryString !== '') {
            parse_str($queryString, $queryParams);
            $request = $request->withQueryParams($queryParams);
        }

        if ($bearerToken !== null) {
            $request = $request->withHeader('Authorization', 'Bearer ' . $bearerToken);
        }

        foreach ($headers as $name => $value) {
            $request = $request->withHeader($name, $value);
        }

        if ($body !== null) {
            $raw = is_array($body) ? json_encode($body, JSON_THROW_ON_ERROR) : $body;
            if (!$request->hasHeader('Content-Type')) {
                $request = $request->withHeader('Content-Type', 'application/vnd.api+json');
            }
            $request = $request->withBody($this->psr17->createStream($raw));
        }

        return $this->httpKernel->handle($request);
    }

    /**
     * Sends an HTTP request to `/admin*` using optional session cookie, extra cookies,
     * and URL-encoded form data.
     *
     * @param array<string, mixed>|null $formData
     * @param array<string, string> $headers
     * @param array<string, string> $cookies
     */
    public function adminRequest(
        string $method,
        string $uri,
        ?string $sessionCookie = null,
        ?array $formData = null,
        array $headers = [],
        array $cookies = [],
    ): ResponseInterface {
        $request = $this->psr17->createServerRequest($method, $uri);

        $queryString = parse_url($uri, PHP_URL_QUERY);
        if (is_string($queryString) && $queryString !== '') {
            parse_str($queryString, $queryParams);
            $request = $request->withQueryParams($queryParams);
        }

        $cookieParams = $cookies;
        if ($sessionCookie !== null) {
            $cookieParams[SessionCookie::DEFAULT_NAME] = $sessionCookie;
        }
        if ($cookieParams !== []) {
            $request = $request->withCookieParams($cookieParams);
        }

        foreach ($headers as $name => $value) {
            $request = $request->withHeader($name, $value);
        }

        if ($formData !== null) {
            if (!$request->hasHeader('Content-Type')) {
                $request = $request->withHeader('Content-Type', 'application/x-www-form-urlencoded');
            }
            $request = $request
                ->withParsedBody($formData)
                ->withBody($this->psr17->createStream(http_build_query($formData)));
        }

        return $this->httpKernel->handle($request);
    }

    /**
     * Sends an HTTP form request (public or authenticated) using optional cookies
     * and URL-encoded form data.
     *
     * @param array<string, mixed>|null $formData
     * @param array<string, string> $headers
     * @param array<string, string> $cookies
     */
    public function formRequest(
        string $method,
        string $uri,
        ?array $formData = null,
        array $headers = [],
        array $cookies = [],
    ): ResponseInterface {
        return $this->adminRequest(
            method: $method,
            uri: $uri,
            sessionCookie: null,
            formData: $formData,
            headers: $headers,
            cookies: $cookies,
        );
    }

    /**
     * Performs a full GET /admin/login -> POST /admin/login flow carrying the issued
     * CsrfMiddleware double-submit cookie and hidden `_csrf` form token.
     */
    public function adminLogin(string $username, string $password): ResponseInterface
    {
        $formResp = $this->adminRequest('GET', '/admin/login');
        if ($formResp->getStatusCode() !== 200) {
            throw new RuntimeException(sprintf(
                'Expected HTTP 200 from GET /admin/login, got %d.',
                $formResp->getStatusCode(),
            ));
        }

        $csrfCookie = self::extractCookieValue($formResp, CsrfMiddleware::DEFAULT_COOKIE_NAME);
        $csrfToken = self::extractHiddenCsrfToken((string) $formResp->getBody());
        if ($csrfCookie === '' || $csrfToken === '') {
            throw new RuntimeException('Failed to extract login CSRF cookie or hidden token from GET /admin/login.');
        }

        return $this->adminRequest(
            method: 'POST',
            uri: '/admin/login',
            formData: [
                'username' => $username,
                'password' => $password,
                CsrfMiddleware::CSRF_FIELD => $csrfToken,
            ],
            cookies: [
                CsrfMiddleware::DEFAULT_COOKIE_NAME => $csrfCookie,
            ],
        );
    }

    public static function extractCookieValue(
        ResponseInterface $response,
        string $cookieName = SessionCookie::DEFAULT_NAME,
    ): string {
        $pattern = sprintf('/(?:^|;\s*)%s=([^;]+)/', preg_quote($cookieName, '/'));

        foreach ($response->getHeader('Set-Cookie') as $header) {
            if (preg_match($pattern, $header, $matches) === 1) {
                return $matches[1];
            }
        }

        return '';
    }

    public static function extractHiddenCsrfToken(string $html): string
    {
        if (preg_match('/name="_csrf"\s+value="([^"]+)"/', $html, $matches) === 1) {
            return $matches[1];
        }

        if (preg_match('/value="([^"]+)"\s+name="_csrf"/', $html, $matches) === 1) {
            return $matches[1];
        }

        return '';
    }

    /**
     * Sends a JSON-RPC 2.0 request to HTTP POST /mcp authenticated with a Bearer token.
     *
     * @param array<string, mixed> $params
     *
     * @return array<string, mixed>
     */
    public function mcpRequest(
        string $method,
        array $params,
        ?string $bearerToken,
        int|string $id = 1,
    ): array {
        $payload = [
            'jsonrpc' => '2.0',
            'id' => $id,
            'method' => $method,
            'params' => $params === [] ? (object) [] : $params,
        ];

        $response = $this->httpRequest(
            method: 'POST',
            uri: '/mcp',
            bearerToken: $bearerToken,
            body: json_encode($payload, JSON_THROW_ON_ERROR),
            headers: ['Content-Type' => 'application/json'],
        );

        if ($response->getStatusCode() !== 200) {
            throw new RuntimeException(sprintf(
                'Unexpected HTTP status %d from /mcp: %s',
                $response->getStatusCode(),
                (string) $response->getBody(),
            ));
        }

        return self::decodeJson($response);
    }

    /**
     * Calls an MCP tool via JSON-RPC `tools/call` and decodes its text JSON payload.
     *
     * @param array<string, mixed> $arguments
     *
     * @return array{isError: bool, payload: array<string, mixed>}
     */
    public function mcpCallTool(
        string $toolName,
        array $arguments,
        string $bearerToken,
        int|string $id = 1,
    ): array {
        $rpc = $this->mcpRequest(
            method: 'tools/call',
            params: [
                'name' => $toolName,
                'arguments' => $arguments === [] ? (object) [] : $arguments,
            ],
            bearerToken: $bearerToken,
            id: $id,
        );

        $result = self::requireStringMap($rpc['result'] ?? null, 'MCP tools/call result');
        $isError = $result['isError'] ?? null;
        if (!is_bool($isError)) {
            throw new RuntimeException('MCP tools/call result missing boolean "isError".');
        }

        $content = $result['content'] ?? null;
        if (!is_array($content) || !isset($content[0]) || !is_array($content[0])) {
            throw new RuntimeException('MCP tools/call result missing content[0].');
        }

        $text = $content[0]['text'] ?? null;
        if (!is_string($text)) {
            throw new RuntimeException('MCP tools/call content[0] missing string "text".');
        }

        $decoded = json_decode($text, true, 512, JSON_THROW_ON_ERROR);

        return [
            'isError' => $isError,
            'payload' => self::requireStringMap($decoded, 'MCP tool JSON payload'),
        ];
    }

    /**
     * @param list<string> $argv
     *
     * @return array{exitCode: ExitCode, stdout: string, stderr: string, json: ?array<string, mixed>}
     */
    public function cliRun(array $argv): array
    {
        $stdout = fopen('php://memory', 'w+b');
        $stderr = fopen('php://memory', 'w+b');

        if ($stdout === false || $stderr === false) {
            throw new RuntimeException('Unable to open php://memory streams for CLI execution.');
        }

        try {
            $exitCode = $this->cli->run($argv, $stdout, $stderr);
            rewind($stdout);
            rewind($stderr);
            $stdoutText = stream_get_contents($stdout);
            $stderrText = stream_get_contents($stderr);

            if (!is_string($stdoutText) || !is_string($stderrText)) {
                throw new RuntimeException('Failed reading captured CLI output.');
            }

            $json = null;
            if (in_array('--json', $argv, true) && trim($stdoutText) !== '') {
                $decoded = json_decode($stdoutText, true, 512, JSON_THROW_ON_ERROR);
                $json = self::requireStringMap($decoded, 'CLI --json output');
            }

            return [
                'exitCode' => $exitCode,
                'stdout' => $stdoutText,
                'stderr' => $stderrText,
                'json' => $json,
            ];
        } finally {
            fclose($stdout);
            fclose($stderr);
        }
    }

    /**
     * @return array<string, mixed>
     */
    public static function decodeJson(ResponseInterface $response): array
    {
        $decoded = json_decode((string) $response->getBody(), true, 512, JSON_THROW_ON_ERROR);

        return self::requireStringMap($decoded, 'HTTP JSON response');
    }

    /**
     * @return array<string, mixed>
     */
    public static function requireStringMap(mixed $value, string $label = 'value'): array
    {
        if (!is_array($value)) {
            throw new RuntimeException(sprintf('Expected %s to be an array, got %s.', $label, get_debug_type($value)));
        }

        $result = [];
        foreach ($value as $k => $v) {
            $result[(string) $k] = $v;
        }

        return $result;
    }

    /**
     * @return list<array<string, mixed>>
     */
    public static function requireMapList(mixed $value, string $label = 'list'): array
    {
        if (!is_array($value)) {
            throw new RuntimeException(sprintf('Expected %s to be a list, got %s.', $label, get_debug_type($value)));
        }

        $result = [];
        foreach ($value as $index => $item) {
            $result[] = self::requireStringMap($item, sprintf('%s[%s]', $label, (string) $index));
        }

        return $result;
    }

    /**
     * @return list<string>
     */
    public function registeredOperationNames(): array
    {
        return array_values(array_map(
            static fn(OperationInterface $operation): string => $operation->metadata()->name,
            $this->operationRegistry->all(),
        ));
    }

    /**
     * @template T of object
     *
     * @param class-string<T> $type
     *
     * @return T
     */
    private static function resolveService(ContainerInterface $container, string $type): object
    {
        $service = $container->get($type);
        if (!$service instanceof $type) {
            throw new RuntimeException(sprintf(
                'Service "%s" must be an instance of %s, got %s.',
                $type,
                $type,
                get_debug_type($service),
            ));
        }

        return $service;
    }
}
