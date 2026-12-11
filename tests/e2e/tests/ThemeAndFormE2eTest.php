<?php

declare(strict_types=1);

namespace PhrameCms\E2e\Tests;

use PhrameCms\Admin\AdminModule;
use PhrameCms\Admin\Widget\AdminJsonFieldWidget;
use PhrameCms\Admin\Widget\AdminMarkdownFieldWidget;
use PhrameCms\Core\Contract\ContainerBuilderInterface;
use PhrameCms\Core\Contract\ModuleInterface;
use PhrameCms\Core\Operation\ExecutionContext;
use PhrameCms\Core\Operation\OperationRequest;
use PhrameCms\Core\Security\ActorType;
use PhrameCms\E2e\Tests\Support\E2eDatabaseConfig;
use PhrameCms\E2e\Tests\Support\E2eHarness;
use PhrameCms\Form\FormDefinition;
use PhrameCms\Form\FormFieldDescriptor;
use PhrameCms\Form\FormModule;
use PhrameCms\Form\FormProcessor;
use PhrameCms\Form\FormViewBuilder;
use PhrameCms\Form\SchemaFormMapper;
use PhrameCms\Routing\Contract\RouteProviderInterface;
use PhrameCms\Routing\Http\RequestHelper;
use PhrameCms\Routing\Middleware\CsrfMiddleware;
use PhrameCms\Routing\Route;
use PhrameCms\Routing\RouteCollection;
use PhrameCms\Theme\Contract\HtmlResponderInterface;
use PhrameCms\Theme\Contract\SiteThemeInterface;
use PhrameCms\Theme\Contract\TemplateRendererInterface;
use PhrameCms\Theme\ThemeModule;
use PhrameCms\User\Security\AuthenticatedActor;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Psr\Container\ContainerInterface;
use Psr\Http\Message\ResponseFactoryInterface;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;
use Psr\Http\Message\StreamFactoryInterface;
use RuntimeException;

final class ThemeAndFormE2eTest extends TestCase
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
     * Covers RFC 003 scenarios 1 & 7 and RFC 004 scenarios 4 & 6:
     * - Public SiteThemeInterface rendering HTML & serving /theme/assets/* with ZERO AdminModule loaded
     * - Public CSRF-protected standalone form via @form/form.html.twig + FormProcessor + CsrfMiddleware
     * - Password field wiped on validation failure (never echoed back into HTML)
     * - Headless install exposing zero /theme/assets/* routes even with ThemeModule + FormModule loaded
     */
    #[DataProvider('connectionProvider')]
    public function testPublicSiteThemeStandaloneCsrfFormPasswordWipeAndHeadlessZeroRoutes(
        string $dsn,
        string $expectedDriver,
    ): void {
        E2eDatabaseConfig::assertDriverAvailable($dsn, $expectedDriver);
        E2eDatabaseConfig::resetDatabase($dsn);
        if (E2eDatabaseConfig::isExternalDsn($dsn)) {
            $this->externalDsn = $dsn;
        }

        // =====================================================================
        // Scenario A: Headless install (ThemeModule + FormModule, no SiteThemeInterface,
        // exposeSiteAssets: false) registers ZERO /theme/assets/* routes.
        // =====================================================================
        $headlessHarness = new E2eHarness(
            connectionDsn: $dsn,
            formModule: new FormModule(exposeSiteAssets: false),
            includeAdmin: false,
        );
        $this->activeHarness = $headlessHarness;

        $routes = $headlessHarness->kernel->container()->get(RouteCollection::class);
        self::assertInstanceOf(RouteCollection::class, $routes);
        foreach ($routes->all() as $route) {
            self::assertStringNotContainsString(
                '/theme/assets',
                $route->path,
                sprintf('Headless install must not register public theme asset route "%s".', $route->path),
            );
        }

        self::assertSame(404, $headlessHarness->httpRequest('GET', '/theme/assets/site.css')->getStatusCode());
        self::assertSame(404, $headlessHarness->httpRequest('GET', '/theme/assets/ext/form/form.js')->getStatusCode());
        self::assertSame(404, $headlessHarness->httpRequest('GET', '/admin/login')->getStatusCode());

        // =====================================================================
        // Scenario B: Public SiteThemeInterface + CSRF-protected standalone form
        // (@form/form.html.twig + FormProcessor + CsrfMiddleware) with ZERO AdminModule.
        // =====================================================================
        // Release first harness and container-holding locals before resetting external DB schema for Scenario B
        $this->activeHarness = null;
        unset($route, $routes, $headlessHarness);
        E2eDatabaseConfig::resetDatabase($dsn);
        $themeDir = $this->createTempDir();
        $templatesDir = $themeDir . '/templates';
        $assetsDir = $themeDir . '/assets';
        mkdir($templatesDir, 0o777, true);
        mkdir($assetsDir, 0o777, true);

        file_put_contents($assetsDir . '/site.css', 'body { font-family: system-ui; color: #111827; }');
        file_put_contents(
            $templatesDir . '/home.html.twig',
            <<<'TWIG'
            <!doctype html>
            <html lang="en">
            <head>
                <title>{{ theme.site_name }}</title>
                {% for href in theme.stylesheets %}<link rel="stylesheet" href="{{ href }}">{% endfor %}
            </head>
            <body>
                <main data-site-theme="{{ theme.id }}"><h1>{{ heading }}</h1></main>
            </body>
            </html>
            TWIG,
        );
        file_put_contents(
            $templatesDir . '/signup.html.twig',
            <<<'TWIG'
            <!doctype html>
            <html lang="en">
            <head>
                <title>Sign Up — {{ theme.site_name }}</title>
                {% for href in theme.stylesheets %}<link rel="stylesheet" href="{{ href }}">{% endfor %}
                {% for src in theme.scripts %}<script src="{{ src }}" defer></script>{% endfor %}
            </head>
            <body>
                <main>
                    {% if saved_email is defined and saved_email is not null %}
                        <p data-signup-ok="{{ saved_email }}">Welcome {{ saved_email }}</p>
                    {% else %}
                        {% include '@form/form.html.twig' with { form: form } only %}
                    {% endif %}
                </main>
            </body>
            </html>
            TWIG,
        );

        $publicSiteModule = self::createPublicSiteModule(
            theme: self::createSiteTheme(
                id: 'starter',
                label: 'Starter Public Theme',
                templatePaths: [$templatesDir],
                assets: [
                    'site.css' => [
                        'path' => $assetsDir . '/site.css',
                        'contentType' => 'text/css; charset=utf-8',
                    ],
                ],
                stylesheets: ['/theme/assets/site.css'],
            ),
        );

        $publicHarness = new E2eHarness(
            connectionDsn: $dsn,
            extraModules: [$publicSiteModule],
            themeModule: new ThemeModule(defaultSiteName: 'Acme Public'),
            formModule: new FormModule(exposeSiteAssets: true, siteAssetPathPrefixes: ['/signup']),
            includeAdmin: false,
        );
        $this->activeHarness = $publicHarness;

        // Confirm AdminModule is NOT loaded
        $loadedClasses = array_map(static fn(object $m): string => $m::class, $publicHarness->kernel->modules());
        self::assertNotContains(AdminModule::class, $loadedClasses);
        self::assertSame(404, $publicHarness->httpRequest('GET', '/admin/login')->getStatusCode());

        // 1. Public home page renders active SiteThemeInterface with HTML escaping & stylesheet link
        $homeResp = $publicHarness->httpRequest('GET', '/');
        self::assertSame(200, $homeResp->getStatusCode());
        $homeHtml = (string) $homeResp->getBody();
        self::assertStringContainsString('<title>Acme Public</title>', $homeHtml);
        self::assertStringContainsString('data-site-theme="starter"', $homeHtml);
        self::assertStringContainsString('<link rel="stylesheet" href="/theme/assets/site.css">', $homeHtml);
        self::assertStringContainsString('&lt;script&gt;alert(1)&lt;/script&gt;', $homeHtml);
        self::assertStringNotContainsString('<script>alert(1)</script>', $homeHtml);

        // 2. /theme/assets/site.css and /theme/assets/ext/form/form.js serve safely; traversal returns 404
        $siteCssResp = $publicHarness->httpRequest('GET', '/theme/assets/site.css');
        self::assertSame(200, $siteCssResp->getStatusCode());
        self::assertSame('text/css; charset=utf-8', $siteCssResp->getHeaderLine('Content-Type'));
        self::assertSame('nosniff', $siteCssResp->getHeaderLine('X-Content-Type-Options'));
        self::assertStringContainsString('font-family: system-ui', (string) $siteCssResp->getBody());
        self::assertSame(404, $publicHarness->httpRequest('GET', '/theme/assets/..%2Fsecret.env')->getStatusCode());

        $formJsResp = $publicHarness->httpRequest('GET', '/theme/assets/ext/form/form.js');
        self::assertSame(200, $formJsResp->getStatusCode());
        self::assertSame('application/javascript; charset=utf-8', $formJsResp->getHeaderLine('Content-Type'));
        self::assertStringContainsString('data-repeater', (string) $formJsResp->getBody());

        // 3. GET /signup renders @form/form.html.twig with CsrfMiddleware token and form.js script
        $signupGet = $publicHarness->formRequest('GET', '/signup');
        self::assertSame(200, $signupGet->getStatusCode());
        $signupHtml = (string) $signupGet->getBody();
        $csrfCookie = E2eHarness::extractCookieValue($signupGet, CsrfMiddleware::DEFAULT_COOKIE_NAME);
        $csrfToken = E2eHarness::extractHiddenCsrfToken($signupHtml);
        self::assertNotSame('', $csrfCookie);
        self::assertNotSame('', $csrfToken);
        self::assertStringContainsString('<script src="/theme/assets/ext/form/form.js" defer></script>', $signupHtml);
        self::assertStringContainsString('type="password"', $signupHtml);

        // 4. POST /signup without CSRF token fails with 403
        $missingCsrf = $publicHarness->formRequest('POST', '/signup', formData: [
            'email' => 'ada@example.test',
            'secret_pass' => 'SuperSecret123!',
        ]);
        self::assertSame(403, $missingCsrf->getStatusCode());

        // 5. POST /signup with valid CSRF + invalid email returns 422, preserves email, and WIPES password field
        $invalidSubmit = $publicHarness->formRequest(
            method: 'POST',
            uri: '/signup',
            formData: [
                '_csrf' => $csrfToken,
                'email' => 'not-an-email',
                'secret_pass' => 'SuperSecret123!',
            ],
            cookies: [CsrfMiddleware::DEFAULT_COOKIE_NAME => $csrfCookie],
        );
        self::assertSame(422, $invalidSubmit->getStatusCode());
        $invalidHtml = (string) $invalidSubmit->getBody();
        self::assertStringContainsString('value="not-an-email"', $invalidHtml);
        self::assertStringNotContainsString('SuperSecret123!', $invalidHtml);
        self::assertMatchesRegularExpression('/type="password"[^>]*name="secret_pass"[^>]*value=""/', $invalidHtml);

        // 6. POST /signup with valid CSRF + valid fields succeeds
        $validSubmit = $publicHarness->formRequest(
            method: 'POST',
            uri: '/signup',
            formData: [
                '_csrf' => $csrfToken,
                'email' => 'ada@example.test',
                'secret_pass' => 'SuperSecret123!',
            ],
            cookies: [CsrfMiddleware::DEFAULT_COOKIE_NAME => $csrfCookie],
        );
        self::assertSame(200, $validSubmit->getStatusCode());
        self::assertStringContainsString('data-signup-ok="ada@example.test"', (string) $validSubmit->getBody());
    }

    /**
     * Covers RFC 003 scenarios 2 & 3 and RFC 004 scenarios 5 & 8:
     * - Isolated admin vs site template overrides and asset overrides
     * - /admin/appearance hiding Public Site Theme on headless installs and switching site.settings via OperationBus
     *   when site themes are installed (immediately updating live public HTML)
     * - 'admin'-scoped widgets (AdminMarkdownFieldWidget, AdminJsonFieldWidget) never leaking into 'site' forms
     * - Admin content forms working end-to-end with phramecms/form + AdminMarkdownFieldWidget / AdminJsonFieldWidget
     */
    #[DataProvider('connectionProvider')]
    public function testIsolatedOverridesAppearanceSiteSwitchingScopedWidgetsAndAdminContentForms(
        string $dsn,
        string $expectedDriver,
    ): void {
        E2eDatabaseConfig::assertDriverAvailable($dsn, $expectedDriver);
        E2eDatabaseConfig::resetDatabase($dsn);
        if (E2eDatabaseConfig::isExternalDsn($dsn)) {
            $this->externalDsn = $dsn;
        }

        // =====================================================================
        // Part 1: Headless Admin install hides Public Site Theme on /admin/appearance
        // =====================================================================
        $headlessAdmin = new E2eHarness($dsn);
        $this->activeHarness = $headlessAdmin;
        $this->seedAdminUser($headlessAdmin);

        $headlessLogin = $headlessAdmin->adminLogin('admin', 'AdminPass123!');
        self::assertSame(302, $headlessLogin->getStatusCode());
        $headlessCookie = E2eHarness::extractCookieValue($headlessLogin);
        self::assertNotSame('', $headlessCookie);

        $headlessAppearance = $headlessAdmin->adminRequest('GET', '/admin/appearance', $headlessCookie);
        self::assertSame(200, $headlessAppearance->getStatusCode());
        $headlessAppearanceHtml = (string) $headlessAppearance->getBody();
        self::assertStringNotContainsString('Public Site Theme', $headlessAppearanceHtml);
        self::assertStringNotContainsString('/admin/appearance/site', $headlessAppearanceHtml);

        // =====================================================================
        // Part 2: Full stack with two SiteThemeInterface themes + isolated
        // templates/admin vs templates/site and assets/admin vs assets/site
        // =====================================================================
        // Release first harness before resetting external DB schema for Part 2
        $this->activeHarness = null;
        unset($headlessAdmin);
        E2eDatabaseConfig::resetDatabase($dsn);
        $root = $this->createTempDir();
        $starterTpl = $root . '/themes/starter/templates';
        $starterAssets = $root . '/themes/starter/assets';
        $editorialTpl = $root . '/themes/editorial/templates';
        $editorialAssets = $root . '/themes/editorial/assets';
        $siteTemplatesOverride = $root . '/templates/site';
        $adminTemplatesOverride = $root . '/templates/admin';
        $siteAssetsOverride = $root . '/assets/site';
        $adminAssetsOverride = $root . '/assets/admin';

        foreach ([
            $starterTpl,
            $starterAssets,
            $editorialTpl,
            $editorialAssets,
            $siteTemplatesOverride,
            $adminTemplatesOverride,
            $siteAssetsOverride,
            $adminAssetsOverride,
        ] as $dir) {
            mkdir($dir, 0o777, true);
        }

        file_put_contents($starterAssets . '/site.css', '/* starter theme css */');
        file_put_contents($editorialAssets . '/editorial.css', '/* editorial theme css */');
        file_put_contents($siteAssetsOverride . '/override.css', '/* site-only override css */');
        file_put_contents($adminAssetsOverride . '/override.css', '/* admin-only override css */');

        // Shared template name overridden differently in templates/site vs templates/admin
        file_put_contents($siteTemplatesOverride . '/banner.html.twig', '<div data-surface="site-override">SITE_BANNER</div>');
        file_put_contents($adminTemplatesOverride . '/banner.html.twig', '<div data-surface="admin-override">ADMIN_BANNER</div>');

        file_put_contents(
            $starterTpl . '/home.html.twig',
            '<!doctype html><html><head><title>{{ theme.site_name }}</title></head><body data-theme="starter">{% include "banner.html.twig" %}</body></html>',
        );
        file_put_contents(
            $editorialTpl . '/home.html.twig',
            '<!doctype html><html><head><title>{{ theme.site_name }}</title></head><body data-theme="editorial">{% include "banner.html.twig" %}</body></html>',
        );

        $starterTheme = self::createSiteTheme(
            id: 'starter',
            label: 'Starter Public Theme',
            templatePaths: [$starterTpl],
            assets: ['site.css' => ['path' => $starterAssets . '/site.css', 'contentType' => 'text/css; charset=utf-8']],
            stylesheets: ['/theme/assets/site.css'],
        );
        $editorialTheme = self::createSiteTheme(
            id: 'editorial',
            label: 'Editorial Public Theme',
            templatePaths: [$editorialTpl],
            assets: ['editorial.css' => ['path' => $editorialAssets . '/editorial.css', 'contentType' => 'text/css; charset=utf-8']],
            stylesheets: ['/theme/assets/editorial.css'],
        );

        $harness = new E2eHarness(
            connectionDsn: $dsn,
            extraModules: [self::createMultiThemeSiteModule([$starterTheme, $editorialTheme])],
            themeModule: new ThemeModule(
                siteTemplateOverridePaths: [$siteTemplatesOverride],
                siteAssetsOverrideDir: $siteAssetsOverride,
                defaultSiteTheme: 'starter',
                defaultSiteName: 'Initial Site',
            ),
            formModule: new FormModule(),
            adminModule: new AdminModule(
                templateOverridePaths: [$adminTemplatesOverride],
                assetsOverrideDir: $adminAssetsOverride,
            ),
        );
        $this->activeHarness = $harness;
        $this->seedAdminUser($harness);

        $container = $harness->kernel->container();

        // 1. Strict template & asset override isolation between site and admin
        $siteRenderer = $container->get(TemplateRendererInterface::class);
        $adminRenderer = $container->get(AdminModule::RENDERER_SERVICE);
        self::assertInstanceOf(TemplateRendererInterface::class, $siteRenderer);
        self::assertInstanceOf(TemplateRendererInterface::class, $adminRenderer);
        self::assertNotSame($siteRenderer, $adminRenderer);
        self::assertSame('<div data-surface="site-override">SITE_BANNER</div>', trim($siteRenderer->render('banner.html.twig')));
        self::assertSame('<div data-surface="admin-override">ADMIN_BANNER</div>', trim($adminRenderer->render('banner.html.twig')));

        $siteOverrideCss = $harness->httpRequest('GET', '/theme/assets/override.css');
        $adminOverrideCss = $harness->httpRequest('GET', '/admin/assets/override.css');
        self::assertSame(200, $siteOverrideCss->getStatusCode());
        self::assertSame(200, $adminOverrideCss->getStatusCode());
        self::assertSame('/* site-only override css */', (string) $siteOverrideCss->getBody());
        self::assertSame('/* admin-only override css */', (string) $adminOverrideCss->getBody());

        // 2. 'admin'-scoped widgets NEVER leak into 'site' forms, while applying cleanly in 'admin' forms
        $siteMapper = $container->get(SchemaFormMapper::class);
        $siteViewBuilder = $container->get(FormViewBuilder::class);
        $adminMapper = $container->get(AdminModule::FORM_MAPPER_SERVICE);
        $adminViewBuilder = $container->get(AdminModule::FORM_VIEW_BUILDER_SERVICE);
        self::assertInstanceOf(SchemaFormMapper::class, $siteMapper);
        self::assertInstanceOf(FormViewBuilder::class, $siteViewBuilder);
        self::assertInstanceOf(SchemaFormMapper::class, $adminMapper);
        self::assertInstanceOf(FormViewBuilder::class, $adminViewBuilder);
        self::assertNotSame($siteMapper, $adminMapper);
        self::assertNotSame($siteViewBuilder, $adminViewBuilder);

        $markdownDescriptor = new FormFieldDescriptor(
            name: 'body',
            label: 'Body',
            fieldType: 'text',
            inputType: 'textarea',
            textFormat: 'markdown',
        );
        $jsonDescriptor = new FormFieldDescriptor(
            name: 'metadata',
            label: 'Metadata',
            fieldType: 'json',
            inputType: 'json',
            schemaType: 'object',
        );

        $siteViews = $siteViewBuilder->buildFieldViews([$markdownDescriptor, $jsonDescriptor]);
        self::assertNull($siteViews[0]['widget_item_template']);
        self::assertNull($siteViews[1]['widget_item_template']);
        $siteRenderedFields = $siteRenderer->render('@form/fields.html.twig', ['fields' => $siteViews]);
        self::assertStringNotContainsString('data-markdown-editor', $siteRenderedFields);
        self::assertStringNotContainsString('data-markdown-toolbar', $siteRenderedFields);
        self::assertStringNotContainsString('data-json-editor', $siteRenderedFields);

        $adminViews = $adminViewBuilder->buildFieldViews([$markdownDescriptor, $jsonDescriptor]);
        self::assertSame(AdminMarkdownFieldWidget::ITEM_TEMPLATE, $adminViews[0]['widget_item_template']);
        self::assertSame(AdminJsonFieldWidget::ITEM_TEMPLATE, $adminViews[1]['widget_item_template']);

        // 3. /admin/appearance switches site.settings via OperationBus and updates live public site immediately
        $beforeSwitchHome = $harness->httpRequest('GET', '/');
        self::assertSame(200, $beforeSwitchHome->getStatusCode());
        self::assertStringContainsString('data-theme="starter"', (string) $beforeSwitchHome->getBody());
        self::assertStringContainsString('<title>Initial Site</title>', (string) $beforeSwitchHome->getBody());

        $loginResp = $harness->adminLogin('admin', 'AdminPass123!');
        self::assertSame(302, $loginResp->getStatusCode());
        $sessionCookie = E2eHarness::extractCookieValue($loginResp);
        self::assertNotSame('', $sessionCookie);

        $appearanceResp = $harness->adminRequest('GET', '/admin/appearance', $sessionCookie);
        self::assertSame(200, $appearanceResp->getStatusCode());
        $appearanceHtml = (string) $appearanceResp->getBody();
        self::assertStringContainsString('Public Site Theme', $appearanceHtml);
        self::assertStringContainsString('action="/admin/appearance/site"', $appearanceHtml);
        $csrf = E2eHarness::extractHiddenCsrfToken($appearanceHtml);
        self::assertNotSame('', $csrf);

        // Dry-run preview does not persist
        $dryRunResp = $harness->adminRequest('POST', '/admin/appearance/site', $sessionCookie, [
            '_csrf' => $csrf,
            'theme' => 'editorial',
            'site_name' => 'Editorial Live',
            'dry_run' => '1',
        ]);
        self::assertSame(200, $dryRunResp->getStatusCode());
        self::assertStringContainsString('Apply Public Site Settings Live', (string) $dryRunResp->getBody());
        self::assertStringContainsString('data-theme="starter"', (string) $harness->httpRequest('GET', '/')->getBody());

        // Live save persists site.settings and switches live public site immediately
        $saveSiteResp = $harness->adminRequest('POST', '/admin/appearance/site', $sessionCookie, [
            '_csrf' => $csrf,
            'theme' => 'editorial',
            'site_name' => 'Editorial Live',
            'reason' => 'Switch public theme in E2E',
        ]);
        self::assertSame(302, $saveSiteResp->getStatusCode());
        self::assertSame('/admin/appearance?status=site_saved', $saveSiteResp->getHeaderLine('Location'));

        $afterSwitchHome = $harness->httpRequest('GET', '/');
        self::assertSame(200, $afterSwitchHome->getStatusCode());
        $afterSwitchHtml = (string) $afterSwitchHome->getBody();
        self::assertStringContainsString('data-theme="editorial"', $afterSwitchHtml);
        self::assertStringContainsString('<title>Editorial Live</title>', $afterSwitchHtml);
        self::assertStringContainsString('SITE_BANNER', $afterSwitchHtml);

        // 4. Admin content forms end-to-end with phramecms/form + AdminMarkdownFieldWidget & AdminJsonFieldWidget
        $adminActor = new AuthenticatedActor('bootstrap-admin', ActorType::Human, ['*']);
        $ctx = new ExecutionContext($adminActor, 'e2e-article-schema');

        $harness->operationBus->execute(new OperationRequest('entity_type.create', ['id' => 'content', 'label' => 'Content'], $ctx));
        $harness->operationBus->execute(new OperationRequest('bundle.create', ['entity_type' => 'content', 'id' => 'article', 'label' => 'Article'], $ctx));

        $fields = [
            ['name' => 'title', 'type' => 'string', 'cardinality' => 1, 'label' => 'Title', 'required' => true, 'settings' => [], 'constraints' => []],
            ['name' => 'slug', 'type' => 'slug', 'cardinality' => 1, 'label' => 'Slug', 'required' => true, 'settings' => [], 'constraints' => []],
            ['name' => 'body', 'type' => 'text', 'cardinality' => 1, 'label' => 'Body', 'required' => true, 'settings' => ['format' => 'markdown'], 'constraints' => []],
            ['name' => 'metadata', 'type' => 'json', 'cardinality' => 1, 'label' => 'Metadata', 'required' => false, 'settings' => [], 'constraints' => []],
            ['name' => 'tags', 'type' => 'string', 'cardinality' => -1, 'label' => 'Tags', 'required' => false, 'settings' => [], 'constraints' => []],
        ];
        foreach ($fields as $weight => $field) {
            $harness->operationBus->execute(new OperationRequest('field_storage.create', [
                'entity_type' => 'content',
                'name' => $field['name'],
                'type' => $field['type'],
                'cardinality' => $field['cardinality'],
                'settings' => $field['settings'],
            ], $ctx));
            $harness->operationBus->execute(new OperationRequest('field_instance.attach', [
                'entity_type' => 'content',
                'bundle' => 'article',
                'field_name' => $field['name'],
                'label' => $field['label'],
                'required' => $field['required'],
                'weight' => $weight * 10,
                'constraints' => $field['constraints'],
            ], $ctx));
        }

        $createFormResp = $harness->adminRequest('GET', '/admin/content/content/article/create', $sessionCookie);
        self::assertSame(200, $createFormResp->getStatusCode());
        $createFormHtml = (string) $createFormResp->getBody();
        self::assertStringContainsString('data-markdown-editor', $createFormHtml);
        self::assertStringContainsString('data-json-editor', $createFormHtml);
        self::assertStringContainsString('data-repeater', $createFormHtml);
        self::assertStringContainsString('data-slug-target', $createFormHtml);
        self::assertStringContainsString('<script src="/admin/assets/ext/form/form.js" defer></script>', $createFormHtml);

        $adminFormJs = $harness->httpRequest('GET', '/admin/assets/ext/form/form.js');
        self::assertSame(200, $adminFormJs->getStatusCode());
        self::assertStringContainsString('phrame:repeater-row-added', (string) $adminFormJs->getBody());

        $formCsrf = E2eHarness::extractHiddenCsrfToken($createFormHtml);
        self::assertNotSame('', $formCsrf);

        $createPostResp = $harness->adminRequest('POST', '/admin/content/content/article/create', $sessionCookie, [
            '_csrf' => $formCsrf,
            'fields' => [
                'title' => 'Hello Phrame v0.3',
                'slug' => 'hello-phrame-v0-3',
                'body' => "# Heading\n\nMarkdown body.",
                'metadata' => '{"featured":true,"rating":5}',
                'tags' => ['php', 'cms'],
            ],
        ]);
        self::assertSame(302, $createPostResp->getStatusCode());
        $location = $createPostResp->getHeaderLine('Location');
        self::assertMatchesRegularExpression('#^/admin/content/content/article/([^/?]+)/edit#', $location);

        $editResp = $harness->adminRequest('GET', $location, $sessionCookie);
        self::assertSame(200, $editResp->getStatusCode());
        $editHtml = (string) $editResp->getBody();
        self::assertStringContainsString('Hello Phrame v0.3', $editHtml);
        self::assertStringContainsString('# Heading', $editHtml);
        self::assertStringContainsString('&quot;featured&quot;: true', $editHtml);
        self::assertStringContainsString('value="php"', $editHtml);
        self::assertStringContainsString('value="cms"', $editHtml);
    }

    private function seedAdminUser(E2eHarness $harness): void
    {
        $bootstrapAdmin = new AuthenticatedActor('bootstrap-admin', ActorType::Human, ['*']);

        $roleResult = $harness->operationBus->execute(new OperationRequest(
            operation: 'role.create',
            input: [
                'name' => 'admin',
                'label' => 'Administrator',
                'permissions' => ['*'],
            ],
            context: new ExecutionContext($bootstrapAdmin, 'e2e-seed-role'),
        ));
        $role = E2eHarness::requireStringMap($roleResult->data['role'] ?? null, 'role');
        $roleId = $role['id'] ?? null;
        if (!is_string($roleId) || $roleId === '') {
            throw new RuntimeException('Failed to create admin role.');
        }

        $harness->operationBus->execute(new OperationRequest(
            operation: 'user.create',
            input: [
                'username' => 'admin',
                'email' => 'admin@example.test',
                'password' => 'AdminPass123!',
                'role_ids' => [$roleId],
            ],
            context: new ExecutionContext($bootstrapAdmin, 'e2e-seed-admin'),
        ));
    }

    private static function createPublicSiteModule(SiteThemeInterface $theme): ModuleInterface
    {
        return new class ($theme) implements ModuleInterface {
            public function __construct(private readonly SiteThemeInterface $theme) {}

            public function name(): string
            {
                return 'e2e.public_site';
            }

            public function dependencies(): array
            {
                return [ThemeModule::NAME, FormModule::NAME];
            }

            public function register(ContainerBuilderInterface $builder): void
            {
                $theme = $this->theme;

                $builder->singleton(
                    'e2e.public_site.theme',
                    static fn(): SiteThemeInterface => $theme,
                    [SiteThemeInterface::SERVICE_TAG],
                );

                $builder->singleton(
                    'e2e.public_site.csrf',
                    static function (ContainerInterface $container): CsrfMiddleware {
                        $rf = $container->get(ResponseFactoryInterface::class);
                        $sf = $container->get(StreamFactoryInterface::class);
                        assert($rf instanceof ResponseFactoryInterface);
                        assert($sf instanceof StreamFactoryInterface);

                        return new CsrfMiddleware($rf, $sf, cookiePath: '/', secureCookie: false);
                    },
                );

                $builder->singleton(
                    'e2e.public_site.routes',
                    static fn(ContainerInterface $container): RouteProviderInterface => new class ($container) implements RouteProviderInterface {
                        public function __construct(private readonly ContainerInterface $container) {}

                        public function registerRoutes(RouteCollection $routes): void
                        {
                            $signupDefinition = new FormDefinition(
                                id: 'public_signup',
                                descriptors: [
                                    new FormFieldDescriptor(
                                        name: 'email',
                                        label: 'Email',
                                        fieldType: 'email',
                                        inputType: 'email',
                                        required: true,
                                        schemaType: 'string',
                                    ),
                                    new FormFieldDescriptor(
                                        name: 'secret_pass',
                                        label: 'Password',
                                        fieldType: 'string',
                                        inputType: 'password',
                                        required: true,
                                        schemaType: 'string',
                                        minLength: 8,
                                    ),
                                ],
                                action: '/signup',
                                method: 'POST',
                                submitLabel: 'Create Account',
                                jsonSchema: [
                                    'type' => 'object',
                                    'required' => ['email', 'secret_pass'],
                                    'properties' => [
                                        'email' => ['type' => 'string', 'format' => 'email'],
                                        'secret_pass' => ['type' => 'string', 'minLength' => 8],
                                    ],
                                    'additionalProperties' => false,
                                ],
                            );

                            $routes->add(new Route(
                                name: 'e2e.site.home',
                                methods: ['GET'],
                                path: '/',
                                handler: function (ServerRequestInterface $request): ResponseInterface {
                                    $responder = $this->container->get(HtmlResponderInterface::class);
                                    assert($responder instanceof HtmlResponderInterface);

                                    return $responder->html(
                                        'home.html.twig',
                                        ['heading' => '<script>alert(1)</script>'],
                                        currentPath: $request->getUri()->getPath(),
                                    );
                                },
                                meta: ['public' => true],
                            ));

                            $routes->add(new Route(
                                name: 'e2e.site.signup.form',
                                methods: ['GET'],
                                path: '/signup',
                                handler: function (ServerRequestInterface $request) use ($signupDefinition): ResponseInterface {
                                    $responder = $this->container->get(HtmlResponderInterface::class);
                                    $processor = $this->container->get(FormProcessor::class);
                                    assert($responder instanceof HtmlResponderInterface);
                                    assert($processor instanceof FormProcessor);

                                    $csrf = $request->getAttribute(CsrfMiddleware::TOKEN_ATTRIBUTE);
                                    $csrfToken = is_string($csrf) ? $csrf : '';

                                    return $responder->html(
                                        'signup.html.twig',
                                        ['form' => $processor->createView($signupDefinition, csrfToken: $csrfToken)],
                                        currentPath: $request->getUri()->getPath(),
                                    );
                                },
                                middlewares: ['e2e.public_site.csrf'],
                                meta: ['public' => true],
                            ));

                            $routes->add(new Route(
                                name: 'e2e.site.signup.submit',
                                methods: ['POST'],
                                path: '/signup',
                                handler: function (ServerRequestInterface $request) use ($signupDefinition): ResponseInterface {
                                    $responder = $this->container->get(HtmlResponderInterface::class);
                                    $processor = $this->container->get(FormProcessor::class);
                                    assert($responder instanceof HtmlResponderInterface);
                                    assert($processor instanceof FormProcessor);

                                    $csrf = $request->getAttribute(CsrfMiddleware::TOKEN_ATTRIBUTE);
                                    $csrfToken = is_string($csrf) ? $csrf : '';
                                    $submission = $processor->process(
                                        definition: $signupDefinition,
                                        rawBody: RequestHelper::extractFormData($request),
                                        csrfToken: $csrfToken,
                                    );

                                    if (!$submission->valid) {
                                        return $responder->html(
                                            'signup.html.twig',
                                            ['form' => $submission->view],
                                            status: 422,
                                            currentPath: $request->getUri()->getPath(),
                                        );
                                    }

                                    return $responder->html(
                                        'signup.html.twig',
                                        [
                                            'form' => $submission->view,
                                            'saved_email' => is_string($submission->data['email'] ?? null)
                                                ? $submission->data['email']
                                                : '',
                                        ],
                                        status: 200,
                                        currentPath: $request->getUri()->getPath(),
                                    );
                                },
                                middlewares: ['e2e.public_site.csrf'],
                                meta: ['public' => true],
                            ));
                        }
                    },
                    [RouteProviderInterface::SERVICE_TAG],
                );
            }

            public function boot(ContainerInterface $container): void {}
        };
    }

    /**
     * @param list<SiteThemeInterface> $themes
     */
    private static function createMultiThemeSiteModule(array $themes): ModuleInterface
    {
        return new class ($themes) implements ModuleInterface {
            /**
             * @param list<SiteThemeInterface> $themes
             */
            public function __construct(private readonly array $themes) {}

            public function name(): string
            {
                return 'e2e.multi_theme_site';
            }

            public function dependencies(): array
            {
                return [ThemeModule::NAME];
            }

            public function register(ContainerBuilderInterface $builder): void
            {
                foreach ($this->themes as $index => $theme) {
                    $builder->singleton(
                        'e2e.multi_theme_site.theme_' . $index,
                        static fn(): SiteThemeInterface => $theme,
                        [SiteThemeInterface::SERVICE_TAG],
                    );
                }

                $builder->singleton(
                    'e2e.multi_theme_site.routes',
                    static fn(ContainerInterface $container): RouteProviderInterface => new class ($container) implements RouteProviderInterface {
                        public function __construct(private readonly ContainerInterface $container) {}

                        public function registerRoutes(RouteCollection $routes): void
                        {
                            $routes->add(new Route(
                                name: 'e2e.multi_theme.home',
                                methods: ['GET'],
                                path: '/',
                                handler: function (ServerRequestInterface $request): ResponseInterface {
                                    $responder = $this->container->get(HtmlResponderInterface::class);
                                    assert($responder instanceof HtmlResponderInterface);

                                    return $responder->html(
                                        'home.html.twig',
                                        currentPath: $request->getUri()->getPath(),
                                    );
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
    }

    /**
     * @param list<string> $templatePaths
     * @param array<string, array{path: string, contentType: string}> $assets
     * @param list<string> $stylesheets
     */
    private static function createSiteTheme(
        string $id,
        string $label,
        array $templatePaths = [],
        array $assets = [],
        array $stylesheets = [],
    ): SiteThemeInterface {
        return new class ($id, $label, $templatePaths, $assets, $stylesheets) implements SiteThemeInterface {
            /**
             * @param list<string> $templatePaths
             * @param array<string, array{path: string, contentType: string}> $assets
             * @param list<string> $stylesheets
             */
            public function __construct(
                private readonly string $id,
                private readonly string $label,
                private readonly array $templatePaths,
                private readonly array $assets,
                private readonly array $stylesheets,
            ) {}

            public function id(): string
            {
                return $this->id;
            }

            public function label(): string
            {
                return $this->label;
            }

            public function templatePaths(): array
            {
                return $this->templatePaths;
            }

            public function assets(): array
            {
                return $this->assets;
            }

            public function stylesheets(): array
            {
                return $this->stylesheets;
            }

            public function scripts(): array
            {
                return [];
            }

            public function variables(): array
            {
                return [];
            }
        };
    }

    private function createTempDir(): string
    {
        $dir = sys_get_temp_dir() . '/phrame_cms_e2e_' . bin2hex(random_bytes(8));
        mkdir($dir, 0o777, true);
        $this->tempDirs[] = $dir;

        return $dir;
    }

    private static function removeDirectory(string $dir): void
    {
        if (!is_dir($dir)) {
            return;
        }

        $entries = scandir($dir);
        if (!is_array($entries)) {
            return;
        }

        foreach ($entries as $entry) {
            if ($entry === '.' || $entry === '..') {
                continue;
            }

            $path = $dir . '/' . $entry;
            if (is_link($path) || !is_dir($path)) {
                unlink($path);
            } else {
                self::removeDirectory($path);
            }
        }

        rmdir($dir);
    }
}
