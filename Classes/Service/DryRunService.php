<?php

declare(strict_types=1);

namespace SFC\Staticfilecache\Service;

use Psr\Http\Message\ServerRequestInterface;
use TYPO3\CMS\Core\Crypto\HashAlgo;
use TYPO3\CMS\Core\Crypto\HashService;

/**
 * Signed "dry run" requests: the frontend evaluates the cache rules and
 * returns the result in response headers, but does not write to the cache.
 *
 * The header is signed with the TYPO3 encryption key, so only the instance
 * itself (e.g. the explanation command) could trigger a dry run.
 */
class DryRunService
{
    public const REQUEST_HEADER = 'X-SFC-Dry-Run';
    public const RESULT_HEADER = 'X-SFC-Dry-Run-Result';
    public const EXPLANATION_HEADER = 'X-SFC-Dry-Run-Explanation';

    public const RESULT_CACHABLE = 'cachable';
    public const RESULT_NOT_CACHABLE = 'not cachable';

    /**
     * Maximum age of a signature in seconds.
     */
    protected const MAX_AGE = 60;

    protected const HMAC_SECRET = 'staticfilecache-dry-run';

    public function __construct(
        protected readonly HashService $hashService,
        protected readonly DateTimeService $dateTimeService,
    ) {}

    /**
     * @throws \RuntimeException if there is no encryption key
     */
    public function createHeaderValue(string $uri): string
    {
        if (!$this->hasEncryptionKey()) {
            throw new \RuntimeException('A dry run needs the TYPO3 encryption key ($GLOBALS[\'TYPO3_CONF_VARS\'][\'SYS\'][\'encryptionKey\']).', 1765446001);
        }
        $time = (string) $this->dateTimeService->getCurrentTime();

        return $time . '.' . $this->sign($time, (string) parse_url($uri, PHP_URL_PATH));
    }

    public function isDryRunRequest(ServerRequestInterface $request): bool
    {
        $value = $request->getHeaderLine(self::REQUEST_HEADER);
        if ('' === $value || !str_contains($value, '.') || !$this->hasEncryptionKey()) {
            return false;
        }

        [$time, $signature] = explode('.', $value, 2);
        if (!ctype_digit($time) || abs($this->dateTimeService->getCurrentTime() - (int) $time) > self::MAX_AGE) {
            return false;
        }

        return hash_equals($this->sign($time, $request->getUri()->getPath()), $signature);
    }

    /**
     * Without encryption key the signature would only depend on public information.
     */
    protected function hasEncryptionKey(): bool
    {
        return '' !== (string) ($GLOBALS['TYPO3_CONF_VARS']['SYS']['encryptionKey'] ?? '');
    }

    protected function sign(string $time, string $path): string
    {
        $path = '' === $path ? '/' : $path;

        return $this->hashService->hmac($time . '|' . $path, self::HMAC_SECRET, HashAlgo::SHA256);
    }
}
