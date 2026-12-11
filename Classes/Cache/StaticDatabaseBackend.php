<?php

declare(strict_types=1);

namespace SFC\Staticfilecache\Cache;

use Doctrine\DBAL\Exception\RetryableException;
use Psr\Log\LoggerAwareInterface;
use Psr\Log\LoggerAwareTrait;
use SFC\Staticfilecache\Service\ConfigurationService;
use TYPO3\CMS\Core\Cache\Backend\Typo3DatabaseBackend;
use TYPO3\CMS\Core\Cache\Frontend\FrontendInterface;
use TYPO3\CMS\Core\Database\ConnectionPool;
use TYPO3\CMS\Core\Information\Typo3Version;
use TYPO3\CMS\Core\Resource\ResourceFactory;
use TYPO3\CMS\Core\Utility\ExtensionManagementUtility;
use TYPO3\CMS\Core\Utility\GeneralUtility;

/**
 * General Cache functions for StaticFileCache.
 */
abstract class StaticDatabaseBackend extends Typo3DatabaseBackend implements LoggerAwareInterface
{
    use LoggerAwareTrait;

    /**
     * Number of identifiers per DELETE statement. Small chunks keep the row and
     * gap locks short (the core uses the max. bind parameters, e.g. 65535 for MySQL).
     */
    protected const DELETE_CHUNK_SIZE = 500;

    /**
     * Number of attempts for an operation that failed because of a deadlock or a lock wait timeout.
     */
    protected const LOCK_RETRY_ATTEMPTS = 3;

    protected ConfigurationService $configuration;

    /**
     * Avoid nested retries (the attempts would multiply).
     */
    protected bool $retryActive = false;

    /**
     * Constructs this backend.
     *
     * @param array<string, mixed> $options Configuration options - depends on the actual backend
     */
    public function __construct(array $options = [])
    {
        parent::__construct($options);
        $this->configuration = GeneralUtility::makeInstance(ConfigurationService::class);
    }

    /**
     * Set cache frontend instance and calculate data and tags table name.
     *
     * @param FrontendInterface $cache The frontend for this backend
     */
    public function setCache(FrontendInterface $cache): void
    {
        parent::setCache($cache);
        if ($this->configuration->isBool('renameTablesToOtherPrefix')) {
            $this->cacheTable = 'sfc_' . $this->cacheIdentifier;
            $this->tagsTable = 'sfc_' . $this->cacheIdentifier . '_tags';
        }
    }

    /**
     * Change the template to allow longer identifiers.
     */
    public function getTableDefinitions(): string
    {
        $large = $this->configuration->isBool('largeIdentifierInCacheTable') ? 'Large' : '';

        $cacheTableSql = file_get_contents(
            ExtensionManagementUtility::extPath('staticfilecache') .
            'Resources/Private/Sql/Cache/Backend/' . $large . 'Typo3DatabaseBackendCache.sql'
        );
        $requiredTableStructures = str_replace('###CACHE_TABLE###', $this->cacheTable, $cacheTableSql) . chr(10) . chr(10);
        $tagsTableSql = file_get_contents(
            ExtensionManagementUtility::extPath('staticfilecache') .
            'Resources/Private/Sql/Cache/Backend/' . $large . 'Typo3DatabaseBackendTags.sql'
        );

        return $requiredTableStructures . str_replace('###TAGS_TABLE###', $this->tagsTable, $tagsTableSql) . chr(10);
    }

    /**
     * Get the real life time.
     */
    protected function getRealLifetime(?int $lifetime): int
    {
        if (null === $lifetime) {
            $lifetime = $this->defaultLifetime;
        }
        if (0 === $lifetime || $lifetime > $this->maximumLifetime) {
            $lifetime = $this->maximumLifetime;
        }

        return (int) $lifetime;
    }

    /**
     * Remove the cache and tag rows of the given identifiers.
     *
     * The identifiers are sorted, so concurrent processes lock the rows in the same
     * order, and deleted in small chunks, so every statement holds its locks only
     * for a short time. A chunk that failed because of a deadlock is retried.
     *
     * @param string[] $identifiers
     */
    protected function removeByIdentifiers(array $identifiers): void
    {
        $identifiers = array_values(array_unique(array_map('strval', $identifiers)));
        sort($identifiers, SORT_STRING);

        $connectionPool = GeneralUtility::makeInstance(ConnectionPool::class);
        $cacheConnection = $connectionPool->getConnectionForTable($this->cacheTable);
        $tagsConnection = $connectionPool->getConnectionForTable($this->tagsTable);

        foreach (array_chunk($identifiers, static::DELETE_CHUNK_SIZE) as $chunk) {
            $this->retryOnLock(function () use ($cacheConnection, $tagsConnection, $chunk): void {
                $queryBuilder = $cacheConnection->createQueryBuilder();
                $queryBuilder->delete($this->cacheTable)
                    ->where($queryBuilder->expr()->in('identifier', $queryBuilder->quoteArrayBasedValueListToStringList($chunk)))
                    ->executeStatement();

                $queryBuilder = $tagsConnection->createQueryBuilder();
                $queryBuilder->delete($this->tagsTable)
                    ->where($queryBuilder->expr()->in('identifier', $queryBuilder->quoteArrayBasedValueListToStringList($chunk)))
                    ->executeStatement();
            });
        }
    }

    /**
     * Execute the operation and retry it, if the database aborted it because of a deadlock
     * or a lock wait timeout. The database rolls back the aborted statement, so the
     * operations (DELETE, DELETE + INSERT) could be executed again.
     *
     * @template T
     *
     * @param callable(): T $operation
     *
     * @return T
     */
    protected function retryOnLock(callable $operation): mixed
    {
        if ($this->retryActive) {
            // Nested call (e.g. set() calls remove()): the outer call handles the retry
            return $operation();
        }

        $this->retryActive = true;
        try {
            return $this->executeWithRetry($operation);
        } finally {
            $this->retryActive = false;
        }
    }

    /**
     * @template T
     *
     * @param callable(): T $operation
     *
     * @return T
     */
    protected function executeWithRetry(callable $operation): mixed
    {
        $attempt = 1;
        while (true) {
            try {
                return $operation();
            } catch (RetryableException $exception) {
                if ($attempt >= static::LOCK_RETRY_ATTEMPTS) {
                    throw $exception;
                }
                $this->logger?->warning('Retry StaticFileCache database operation after lock problem', [
                    'attempt' => $attempt,
                    'exception' => $exception->getMessage(),
                ]);
                $this->waitBeforeRetry($attempt);
                ++$attempt;
            }
        }
    }

    /**
     * Wait a short (random) time, so the competing transaction could finish.
     */
    protected function waitBeforeRetry(int $attempt): void
    {
        usleep(random_int(20, 100) * 1000 * $attempt);
    }
}
