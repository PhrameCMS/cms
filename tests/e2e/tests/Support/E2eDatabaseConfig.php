<?php

declare(strict_types=1);

namespace PhrameCms\E2e\Tests\Support;

use PhrameCms\Database\Driver\DbalConnection;
use PhrameCms\Database\Schema\IdentifierValidator;
use PHPUnit\Framework\Assert;
use RuntimeException;

final class E2eDatabaseConfig
{
    public const string ENV_VAR = 'PHRAME_TEST_DSN';

    public static function resolveExternalDsn(): ?string
    {
        $raw = $_SERVER[self::ENV_VAR] ?? $_ENV[self::ENV_VAR] ?? getenv(self::ENV_VAR);

        if (!is_string($raw)) {
            return null;
        }

        $trimmed = trim($raw);

        return $trimmed === '' ? null : $trimmed;
    }

    public static function expectedDriverName(string $dsn): string
    {
        $scheme = parse_url($dsn, PHP_URL_SCHEME);
        if (!is_string($scheme) || $scheme === '') {
            $colonPos = strpos($dsn, ':');
            if ($colonPos !== false) {
                $scheme = substr($dsn, 0, $colonPos);
            }
        }

        if (!is_string($scheme) || $scheme === '') {
            throw new RuntimeException(sprintf(
                'Unable to determine database driver scheme from %s.',
                self::ENV_VAR,
            ));
        }

        return match (strtolower($scheme)) {
            'pgsql', 'postgres', 'postgresql' => 'pgsql',
            'mysql', 'mariadb' => 'mysql',
            'sqlite', 'sqlite3' => 'sqlite',
            default => throw new RuntimeException(sprintf(
                'Unsupported %s driver scheme "%s". Expected pgsql, mysql, mariadb, or sqlite.',
                self::ENV_VAR,
                $scheme,
            )),
        };
    }

    /**
     * @return iterable<string, array{dsn: string, expectedDriver: string}>
     */
    public static function connectionProvider(): iterable
    {
        $externalDsn = self::resolveExternalDsn();
        if ($externalDsn !== null) {
            $driver = self::expectedDriverName($externalDsn);

            yield sprintf('External DB (%s)', $driver) => [
                'dsn' => $externalDsn,
                'expectedDriver' => $driver,
            ];

            return;
        }

        yield 'InMemoryConnection' => [
            'dsn' => 'memory',
            'expectedDriver' => 'in_memory',
        ];

        yield 'SQLite PDO (DbalConnection)' => [
            'dsn' => 'sqlite::memory:',
            'expectedDriver' => 'sqlite',
        ];
    }

    public static function assertDriverAvailable(string $dsn, string $expectedDriver): void
    {
        if ($expectedDriver === 'in_memory') {
            return;
        }

        $extension = match ($expectedDriver) {
            'pgsql' => 'pdo_pgsql',
            'mysql' => 'pdo_mysql',
            'sqlite' => 'pdo_sqlite',
            default => throw new RuntimeException(sprintf('Unsupported driver "%s".', $expectedDriver)),
        };

        if (extension_loaded($extension)) {
            return;
        }

        if (self::isExternalDsn($dsn) || getenv('CI') === 'true') {
            Assert::fail(sprintf(
                'ext-%s must be loaded to run the E2E suite against driver "%s".',
                $extension,
                $expectedDriver,
            ));
        }

        Assert::markTestSkipped(sprintf('ext-%s is not loaded in this local PHP environment.', $extension));
    }

    public static function isExternalDsn(string $dsn): bool
    {
        return $dsn !== 'memory' && $dsn !== 'memory://' && $dsn !== 'sqlite::memory:';
    }

    /**
     * Drops all user tables in an external target database so every E2E test runs
     * against a completely clean schema independent of execution order.
     */
    public static function resetDatabase(string $dsn): void
    {
        if (!self::isExternalDsn($dsn)) {
            return;
        }

        $cleanup = DbalConnection::fromDsn($dsn);
        $driver = $cleanup->driverName();

        if ($driver === 'pgsql') {
            $rows = $cleanup->select(
                'SELECT tablename AS table_name FROM pg_tables WHERE schemaname = current_schema()',
            );

            foreach ($rows as $row) {
                $table = $row['table_name'] ?? null;
                if (is_string($table) && IdentifierValidator::isValid($table)) {
                    $cleanup->execute(sprintf('DROP TABLE IF EXISTS "%s" CASCADE', $table));
                }
            }

            return;
        }

        if ($driver === 'mysql') {
            $rows = $cleanup->select(
                "SELECT table_name FROM information_schema.tables WHERE table_schema = DATABASE() AND table_type = 'BASE TABLE'",
            );

            if ($rows === []) {
                return;
            }

            $cleanup->execute('SET FOREIGN_KEY_CHECKS = 0');

            try {
                foreach ($rows as $row) {
                    $table = $row['table_name'] ?? $row['TABLE_NAME'] ?? null;
                    if (is_string($table) && IdentifierValidator::isValid($table)) {
                        $cleanup->execute(sprintf('DROP TABLE IF EXISTS `%s`', $table));
                    }
                }
            } finally {
                $cleanup->execute('SET FOREIGN_KEY_CHECKS = 1');
            }

            return;
        }

        if ($driver === 'sqlite') {
            $rows = $cleanup->select(
                "SELECT name AS table_name FROM sqlite_master WHERE type = 'table' AND name NOT LIKE 'sqlite_%'",
            );

            if ($rows === []) {
                return;
            }

            $cleanup->execute('PRAGMA foreign_keys = OFF');

            try {
                foreach ($rows as $row) {
                    $table = $row['table_name'] ?? null;
                    if (is_string($table) && IdentifierValidator::isValid($table)) {
                        $cleanup->execute(sprintf('DROP TABLE IF EXISTS "%s"', $table));
                    }
                }
            } finally {
                $cleanup->execute('PRAGMA foreign_keys = ON');
            }
        }
    }
}
