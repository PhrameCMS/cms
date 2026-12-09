<?php

declare(strict_types=1);

namespace PhrameCms\E2e\Tests\Support;

use PhrameCms\Core\Contract\ContainerBuilderInterface;
use PhrameCms\Core\Contract\ModuleInterface;
use PhrameCms\Entity\Contract\EntityUrlProviderInterface;
use PhrameCms\Entity\EntityModule;
use PhrameCms\Entity\Workflow\WorkflowState;
use Psr\Container\ContainerInterface;

/**
 * Sample public-site module that depends only on `phramecms/entity` (never `phramecms/admin`)
 * and exposes canonical public entity URLs via the `phrame.entity_url_provider` tag.
 */
final readonly class PublicArticleUrlModule implements ModuleInterface
{
    public const string NAME = 'e2e.public_article_urls';

    public function name(): string
    {
        return self::NAME;
    }

    /** @return list<string> */
    public function dependencies(): array
    {
        return [EntityModule::NAME];
    }

    public function register(ContainerBuilderInterface $builder): void
    {
        $builder->singleton(
            self::NAME . '.provider',
            static fn(): EntityUrlProviderInterface => new class implements EntityUrlProviderInterface {
                public function resolveUrl(
                    string $entityType,
                    string $bundle,
                    string $id,
                    array $fields,
                    string $state,
                ): ?string {
                    if ($entityType !== 'content' || $bundle !== 'article' || $state !== WorkflowState::Published->value) {
                        return null;
                    }

                    $slug = is_string($fields['slug'] ?? null) ? trim($fields['slug']) : '';
                    if ($slug === '') {
                        return null;
                    }

                    return match ($slug) {
                        'unsafe-js' => 'javascript:alert(1)',
                        'unsafe-proto' => '//evil.example/phish',
                        'unsafe-data' => 'data:text/html,<script>alert(1)</script>',
                        default => '/articles/' . rawurlencode($slug),
                    };
                }
            },
            [EntityUrlProviderInterface::SERVICE_TAG],
        );
    }

    public function boot(ContainerInterface $container): void {}
}
