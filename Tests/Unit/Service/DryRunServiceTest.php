<?php

declare(strict_types=1);

namespace SFC\Staticfilecache\Tests\Unit\Service;

use SFC\Staticfilecache\Service\DateTimeService;
use SFC\Staticfilecache\Service\DryRunService;
use SFC\Staticfilecache\Tests\Unit\AbstractTest;
use TYPO3\CMS\Core\Crypto\HashService;
use TYPO3\CMS\Core\Http\ServerRequest;

/**
 * DryRunServiceTest.
 *
 * @internal
 * @coversNothing
 */
final class DryRunServiceTest extends AbstractTest
{
    private const URI = 'https://www.example.com/page/';

    private int $time;

    protected function setUp(): void
    {
        parent::setUp();
        $GLOBALS['TYPO3_CONF_VARS']['SYS']['encryptionKey'] = 'test-encryption-key';
        $this->time = (new DateTimeService())->getCurrentTime();
    }

    public function testSignedRequestIsDryRun(): void
    {
        $service = $this->getService();

        self::assertTrue($service->isDryRunRequest($this->getRequest(self::URI, $service->createHeaderValue(self::URI))));
    }

    public function testRequestWithoutHeaderIsNoDryRun(): void
    {
        self::assertFalse($this->getService()->isDryRunRequest(new ServerRequest(self::URI)));
    }

    /**
     * @return array<string, array{string}>
     */
    public static function invalidHeaderProvider(): array
    {
        return [
            'no signature' => ['12345'],
            'no timestamp' => ['abc.def'],
            'wrong signature' => ['%TIME%.0000'],
        ];
    }

    #[\PHPUnit\Framework\Attributes\DataProvider('invalidHeaderProvider')]
    public function testInvalidHeaderIsNoDryRun(string $header): void
    {
        $header = str_replace('%TIME%', (string) $this->time, $header);

        self::assertFalse($this->getService()->isDryRunRequest($this->getRequest(self::URI, $header)));
    }

    public function testSignatureIsBoundToThePath(): void
    {
        $service = $this->getService();

        self::assertFalse($service->isDryRunRequest($this->getRequest('https://www.example.com/other/', $service->createHeaderValue(self::URI))));
    }

    public function testExpiredSignatureIsNoDryRun(): void
    {
        $service = $this->getService();
        $oldTime = (string) ($this->time - 61);
        $header = $oldTime . '.' . (new HashService())->hmac($oldTime . '|/page/', 'staticfilecache-dry-run', \TYPO3\CMS\Core\Crypto\HashAlgo::SHA256);

        self::assertFalse($service->isDryRunRequest($this->getRequest(self::URI, $header)));
    }

    public function testNoDryRunWithoutEncryptionKey(): void
    {
        $service = $this->getService();
        $header = $service->createHeaderValue(self::URI);
        $GLOBALS['TYPO3_CONF_VARS']['SYS']['encryptionKey'] = '';

        self::assertFalse($service->isDryRunRequest($this->getRequest(self::URI, $header)));
        $this->expectException(\RuntimeException::class);
        $service->createHeaderValue(self::URI);
    }

    private function getService(): DryRunService
    {
        return new DryRunService(new HashService(), new DateTimeService());
    }

    private function getRequest(string $uri, string $header): ServerRequest
    {
        return (new ServerRequest($uri))->withHeader(DryRunService::REQUEST_HEADER, $header);
    }
}
