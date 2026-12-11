<?php

declare(strict_types=1);

namespace SFC\Staticfilecache\Tests\Unit\Fixtures;

use SFC\Staticfilecache\Cache\StaticDatabaseBackend;

/**
 * Concrete StaticDatabaseBackend that exposes internals for tests.
 *
 * @internal
 */
class TestStaticDatabaseBackend extends StaticDatabaseBackend
{
    /**
     * @return array{string, string}
     */
    public function getTableNames(): array
    {
        return [$this->cacheTable, $this->tagsTable];
    }

    public function realLifetime(?int $lifetime): int
    {
        return $this->getRealLifetime($lifetime);
    }

    /**
     * Small chunks to test the chunking.
     */
    protected const DELETE_CHUNK_SIZE = 2;

    public int $waits = 0;

    /**
     * @param string[] $identifiers
     */
    public function removeIdentifiers(array $identifiers): void
    {
        $this->removeByIdentifiers($identifiers);
    }

    /**
     * @template T
     *
     * @param callable(): T $operation
     *
     * @return T
     */
    public function retry(callable $operation): mixed
    {
        return $this->retryOnLock($operation);
    }

    protected function waitBeforeRetry(int $attempt): void
    {
        ++$this->waits;
    }
}
