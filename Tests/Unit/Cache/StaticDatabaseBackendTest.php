<?php

declare(strict_types=1);

namespace SFC\Staticfilecache\Tests\Unit\Cache;

use Doctrine\DBAL\Driver\Exception as DriverException;
use Doctrine\DBAL\Exception\DeadlockException;
use SFC\Staticfilecache\Tests\Unit\AbstractTest;
use SFC\Staticfilecache\Tests\Unit\Fixtures\TestStaticDatabaseBackend;
use TYPO3\CMS\Core\Cache\Frontend\FrontendInterface;
use TYPO3\CMS\Core\Package\PackageInterface;
use TYPO3\CMS\Core\Package\PackageManager;
use TYPO3\CMS\Core\Utility\ExtensionManagementUtility;

/**
 * StaticDatabaseBackendTest.
 *
 * @internal
 * @coversNothing
 */
final class StaticDatabaseBackendTest extends AbstractTest
{
    private ?PackageManager $originalPackageManager = null;

    protected function tearDown(): void
    {
        if (null !== $this->originalPackageManager) {
            ExtensionManagementUtility::setPackageManager($this->originalPackageManager);
            $this->originalPackageManager = null;
        }
        parent::tearDown();
    }

    public function testDefaultTableNames(): void
    {
        $this->setExtensionConfiguration();
        $backend = $this->getBackend();

        self::assertSame(['cache_staticfilecache', 'cache_staticfilecache_tags'], $backend->getTableNames());
    }

    public function testRenamedTableNames(): void
    {
        $this->setExtensionConfiguration(['renameTablesToOtherPrefix' => '1']);
        $backend = $this->getBackend();

        self::assertSame(['sfc_staticfilecache', 'sfc_staticfilecache_tags'], $backend->getTableNames());
    }

    public function testGetTableDefinitions(): void
    {
        $this->setExtensionConfiguration();
        $this->registerExtensionPath();
        $definitions = $this->getBackend()->getTableDefinitions();

        self::assertStringContainsString('CREATE TABLE cache_staticfilecache (', $definitions);
        self::assertStringContainsString('CREATE TABLE cache_staticfilecache_tags (', $definitions);
        self::assertStringContainsString('identifier varchar(500)', $definitions);
        self::assertStringNotContainsString('###', $definitions);
    }

    public function testGetLargeTableDefinitions(): void
    {
        $this->setExtensionConfiguration(['largeIdentifierInCacheTable' => '1', 'renameTablesToOtherPrefix' => '1']);
        $this->registerExtensionPath();
        $definitions = $this->getBackend()->getTableDefinitions();

        self::assertStringContainsString('CREATE TABLE sfc_staticfilecache (', $definitions);
        self::assertStringContainsString('CREATE TABLE sfc_staticfilecache_tags (', $definitions);
        self::assertStringContainsString('identifier varchar(10000)', $definitions);
    }

    public function testRealLifetime(): void
    {
        $this->setExtensionConfiguration();
        $backend = $this->getBackend();
        $maximumLifetime = $backend->realLifetime(0);

        self::assertSame(100, $backend->realLifetime(null));
        self::assertSame(50, $backend->realLifetime(50));
        self::assertGreaterThan(100, $maximumLifetime);
        self::assertSame($maximumLifetime, $backend->realLifetime($maximumLifetime + 1));
    }

    public function testRemoveByIdentifiersInChunks(): void
    {
        $this->setExtensionConfiguration();
        $connection = $this->createDatabase(
            'CREATE TABLE cache_staticfilecache (id INTEGER PRIMARY KEY, identifier TEXT, expires INTEGER, content BLOB)',
            'CREATE TABLE cache_staticfilecache_tags (id INTEGER PRIMARY KEY, identifier TEXT, tag TEXT)',
        );
        foreach (['e', 'a', 'd', 'b', 'c', 'keep'] as $identifier) {
            $connection->insert('cache_staticfilecache', ['identifier' => $identifier, 'expires' => 0, 'content' => '']);
            $connection->insert('cache_staticfilecache_tags', ['identifier' => $identifier, 'tag' => 'pageId_1']);
        }
        // Five identifiers (incl. a duplicate) with a chunk size of two
        $this->getBackend()->removeIdentifiers(['e', 'a', 'd', 'b', 'c', 'a']);

        self::assertSame(['keep'], $connection->select(['identifier'], 'cache_staticfilecache')->fetchFirstColumn());
        self::assertSame(['keep'], $connection->select(['identifier'], 'cache_staticfilecache_tags')->fetchFirstColumn());
    }

    public function testRetryAfterDeadlock(): void
    {
        $this->setExtensionConfiguration();
        $backend = $this->getBackend();
        $calls = 0;

        $result = $backend->retry(function () use (&$calls): string {
            if (++$calls < 3) {
                throw $this->getDeadlockException();
            }

            return 'done';
        });

        self::assertSame('done', $result);
        self::assertSame(3, $calls);
        self::assertSame(2, $backend->waits);
    }

    public function testRetryGivesUpAfterMaximumAttempts(): void
    {
        $this->setExtensionConfiguration();
        $backend = $this->getBackend();
        $calls = 0;

        $exception = null;
        try {
            $backend->retry(function () use (&$calls): void {
                ++$calls;
                throw $this->getDeadlockException();
            });
        } catch (DeadlockException $exception) {
        }

        self::assertInstanceOf(DeadlockException::class, $exception);
        self::assertSame(3, $calls);

        // The backend is usable again after the failed retry
        self::assertSame('ok', $backend->retry(static fn(): string => 'ok'));
    }

    public function testNoRetryForOtherExceptions(): void
    {
        $this->setExtensionConfiguration();
        $backend = $this->getBackend();
        $calls = 0;

        $this->expectException(\RuntimeException::class);
        try {
            $backend->retry(static function () use (&$calls): void {
                ++$calls;
                throw new \RuntimeException('Other problem');
            });
        } finally {
            self::assertSame(1, $calls);
        }
    }

    public function testNestedRetryDoesNotMultiplyAttempts(): void
    {
        $this->setExtensionConfiguration();
        $backend = $this->getBackend();
        $innerCalls = 0;

        try {
            $backend->retry(function () use ($backend, &$innerCalls): void {
                $backend->retry(function () use (&$innerCalls): void {
                    ++$innerCalls;
                    throw $this->getDeadlockException();
                });
            });
        } catch (DeadlockException) {
        }

        self::assertSame(3, $innerCalls);
    }

    private function getDeadlockException(): DeadlockException
    {
        $driverException = new class ('Deadlock found when trying to get lock', 1213) extends \Exception implements DriverException {
            public function getSQLState(): string
            {
                return '40001';
            }
        };

        return new DeadlockException($driverException, null);
    }

    private function registerExtensionPath(): void
    {
        $this->originalPackageManager = (new \ReflectionProperty(ExtensionManagementUtility::class, 'packageManager'))->getValue();

        $package = $this->createStub(PackageInterface::class);
        $package->method('getPackagePath')->willReturn(\dirname(__DIR__, 3) . '/');
        $packageManager = $this->createStub(PackageManager::class);
        $packageManager->method('isPackageActive')->willReturn(true);
        $packageManager->method('getPackage')->willReturn($package);
        ExtensionManagementUtility::setPackageManager($packageManager);
    }

    private function getBackend(): TestStaticDatabaseBackend
    {
        $backend = new TestStaticDatabaseBackend(['defaultLifetime' => 100]);
        $cache = $this->createStub(FrontendInterface::class);
        $cache->method('getIdentifier')->willReturn('staticfilecache');
        $backend->setCache($cache);

        return $backend;
    }
}
