<?php

declare(strict_types=1);

namespace SFC\Staticfilecache\Tests\Unit\Command;

use SFC\Staticfilecache\Cache\Listener\NoIntScriptsListener;
use SFC\Staticfilecache\Cache\Listener\PageCacheableListener;
use SFC\Staticfilecache\Command\ExplanationCommand;
use SFC\Staticfilecache\Service\ExplanationService;
use SFC\Staticfilecache\Tests\Unit\AbstractTest;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Tester\CommandTester;
use TYPO3\CMS\Core\Http\Uri;
use TYPO3\CMS\Core\Site\Entity\Site;
use TYPO3\CMS\Core\Site\Entity\SiteLanguage;

/**
 * ExplanationCommandTest.
 *
 * @internal
 * @coversNothing
 */
final class ExplanationCommandTest extends AbstractTest
{
    private const URI = 'https://www.example.com/page/';

    public function testStaticCheckForPageUid(): void
    {
        $service = $this->createMock(ExplanationService::class);
        $service->expects(self::once())->method('resolvePage')->with(12, 1)->willReturn($this->getTarget());
        $service->method('evaluateStatic')->willReturn([
            'cachable' => false,
            'explanation' => [PageCacheableListener::class => 'static cache disabled on page'],
        ]);
        $service->expects(self::never())->method('evaluateRequest');
        $tester = new CommandTester(new ExplanationCommand($service));

        self::assertSame(Command::SUCCESS, $tester->execute(['pageUidOrUri' => '12', '--language' => '1']));

        $display = $tester->getDisplay();
        self::assertStringContainsString(self::URI, $display);
        self::assertStringContainsString('The page would not be cached', $display);
        self::assertStringContainsString('PageCacheableListener', $display);
        self::assertStringContainsString('static cache disabled on page', $display);
        self::assertStringContainsString('--request', $display);
    }

    public function testStaticCheckForUri(): void
    {
        $service = $this->createMock(ExplanationService::class);
        $service->expects(self::once())->method('resolveUri')->with(self::URI)->willReturn($this->getTarget());
        $service->method('evaluateStatic')->willReturn(['cachable' => true, 'explanation' => []]);
        $tester = new CommandTester(new ExplanationCommand($service));

        self::assertSame(Command::SUCCESS, $tester->execute(['pageUidOrUri' => self::URI]));
        self::assertStringContainsString('The page would be cached', $tester->getDisplay());
    }

    public function testDryRunRequest(): void
    {
        $service = $this->createStub(ExplanationService::class);
        $service->method('resolveUri')->willReturn($this->getTarget());
        $service->method('evaluateStatic')->willReturn(['cachable' => true, 'explanation' => []]);
        $service->method('evaluateRequest')->willReturn([
            'statusCode' => 200,
            'cachable' => false,
            'explanation' => ['The page has a not-cached content element: USER_INT'],
        ]);
        $tester = new CommandTester(new ExplanationCommand($service));

        self::assertSame(Command::SUCCESS, $tester->execute(['pageUidOrUri' => self::URI, '--request' => true]));

        $display = $tester->getDisplay();
        self::assertStringContainsString('Frontend dry run', $display);
        self::assertStringContainsString('Status code: 200', $display);
        self::assertStringContainsString('The page has a not-cached content element: USER_INT', $display);
    }

    public function testDryRunWithoutResult(): void
    {
        $service = $this->createStub(ExplanationService::class);
        $service->method('resolveUri')->willReturn($this->getTarget());
        $service->method('evaluateStatic')->willReturn(['cachable' => true, 'explanation' => []]);
        $service->method('evaluateRequest')->willReturn(['statusCode' => 301, 'cachable' => null, 'explanation' => []]);
        $tester = new CommandTester(new ExplanationCommand($service));

        self::assertSame(Command::FAILURE, $tester->execute(['pageUidOrUri' => self::URI, '--request' => true]));
        self::assertStringContainsString('no StaticFileCache dry run result', $tester->getDisplay());
    }

    public function testDryRunRequestFails(): void
    {
        $service = $this->createStub(ExplanationService::class);
        $service->method('resolveUri')->willReturn($this->getTarget());
        $service->method('evaluateStatic')->willReturn(['cachable' => true, 'explanation' => []]);
        $service->method('evaluateRequest')->willThrowException(new \RuntimeException('Connection refused'));
        $tester = new CommandTester(new ExplanationCommand($service));

        self::assertSame(Command::FAILURE, $tester->execute(['pageUidOrUri' => self::URI, '--request' => true]));
        self::assertStringContainsString('Connection refused', $tester->getDisplay());
    }

    public function testUnresolvableTarget(): void
    {
        $service = $this->createStub(ExplanationService::class);
        $service->method('resolvePage')->willThrowException(new \RuntimeException('No site found'));
        $tester = new CommandTester(new ExplanationCommand($service));

        self::assertSame(Command::FAILURE, $tester->execute(['pageUidOrUri' => '999']));
        self::assertStringContainsString('No site found', $tester->getDisplay());
    }

    /**
     * @return array<string, array{array<string, string>}>
     */
    public static function invalidInputProvider(): array
    {
        return [
            'text' => [['pageUidOrUri' => 'abc']],
            'zero' => [['pageUidOrUri' => '0']],
            'relative URI' => [['pageUidOrUri' => '/page/']],
            'other scheme' => [['pageUidOrUri' => 'ftp://www.example.com/page/']],
            'invalid language' => [['pageUidOrUri' => '12', '--language' => 'de']],
        ];
    }

    /**
     * @param array<string, string> $input
     */
    #[\PHPUnit\Framework\Attributes\DataProvider('invalidInputProvider')]
    public function testInvalidInput(array $input): void
    {
        $service = $this->createMock(ExplanationService::class);
        $service->expects(self::never())->method('resolvePage');
        $service->expects(self::never())->method('resolveUri');
        $tester = new CommandTester(new ExplanationCommand($service));

        self::assertSame(Command::INVALID, $tester->execute($input));
    }

    public function testShortRuleNameWithSuffix(): void
    {
        $service = $this->createStub(ExplanationService::class);
        $service->method('resolvePage')->willReturn($this->getTarget());
        $service->method('evaluateStatic')->willReturn([
            'cachable' => false,
            'explanation' => [NoIntScriptsListener::class . ':INT_SCRIPT.abc' => 'Not cached element'],
        ]);
        $tester = new CommandTester(new ExplanationCommand($service));

        $tester->execute(['pageUidOrUri' => '12']);

        self::assertStringContainsString('NoIntScriptsListener (INT_SCRIPT.abc)', $tester->getDisplay());
    }

    /**
     * @return array{uri: string, pageUid: int, site: Site, language: SiteLanguage}
     */
    private function getTarget(): array
    {
        return [
            'uri' => self::URI,
            'pageUid' => 12,
            'site' => new Site('main', 1, ['base' => 'https://www.example.com/', 'languages' => []]),
            'language' => new SiteLanguage(0, 'en_US.UTF-8', new Uri(self::URI), ['title' => 'English']),
        ];
    }
}
