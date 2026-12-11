<?php

declare(strict_types=1);

namespace SFC\Staticfilecache\Tests\Unit\Service;

use Psr\EventDispatcher\EventDispatcherInterface;
use SFC\Staticfilecache\Event\CacheRuleEvent;
use SFC\Staticfilecache\Service\ConfigurationService;
use SFC\Staticfilecache\Service\DryRunService;
use SFC\Staticfilecache\Service\ExplanationService;
use SFC\Staticfilecache\Tests\Unit\AbstractTest;
use TYPO3\CMS\Core\Context\Context;
use TYPO3\CMS\Core\Context\AspectInterface;
use TYPO3\CMS\Core\Http\RequestFactory;
use TYPO3\CMS\Core\Http\Response;
use TYPO3\CMS\Core\Http\Uri;
use TYPO3\CMS\Core\Routing\RouteResultInterface;
use TYPO3\CMS\Core\Routing\SiteMatcher;
use TYPO3\CMS\Core\Site\Entity\Site;
use TYPO3\CMS\Core\Site\Entity\SiteLanguage;
use TYPO3\CMS\Core\Site\SiteFinder;
use TYPO3\CMS\Frontend\Page\PageInformation;

/**
 * ExplanationServiceTest.
 *
 * @internal
 * @coversNothing
 */
#[\PHPUnit\Framework\Attributes\AllowMockObjectsWithoutExpectations]
final class ExplanationServiceTest extends AbstractTest
{
    private const URI = 'https://www.example.com/page/';

    /**
     * @var CacheRuleEvent[]
     */
    private array $events = [];

    private Context $context;

    protected function setUp(): void
    {
        parent::setUp();
        $this->context = new Context();
    }

    public function testStaticCheckDispatchesRuleEventForAnonymousVisitor(): void
    {
        $backendUser = new class implements AspectInterface {
            public function get(string $name): mixed
            {
                return 'isLoggedIn' === $name;
            }
        };
        $this->context->setAspect('backend.user', $backendUser);
        $GLOBALS['TYPO3_REQUEST'] = null;

        $loggedInDuringEvaluation = null;
        $service = $this->getService(['uid' => 12, 'doktype' => 1], function (CacheRuleEvent $event) use (&$loggedInDuringEvaluation): void {
            $loggedInDuringEvaluation = $this->context->getPropertyFromAspect('backend.user', 'isLoggedIn');
            $event->addExplanation('rule', 'Not cachable');
        });

        $result = $service->evaluateStatic($this->getTarget());

        self::assertFalse($result['cachable']);
        self::assertSame(['rule' => 'Not cachable'], $result['explanation']);
        self::assertFalse($loggedInDuringEvaluation);
        // The original context and request are restored
        self::assertSame($backendUser, $this->context->getAspect('backend.user'));
        self::assertNull($GLOBALS['TYPO3_REQUEST']);

        $request = $this->events[0]->getRequest();
        self::assertSame(self::URI, (string) $request->getUri());
        self::assertSame('GET', $request->getMethod());
        self::assertSame(['uid' => 12, 'doktype' => 1], $request->getAttribute('frontend.page.information')->getPageRecord());
        self::assertInstanceOf(PageInformation::class, $request->getAttribute('frontend.page.information'));
        self::assertSame(200, $this->events[0]->getResponse()->getStatusCode());
    }

    public function testStaticCheckWithoutExplanationIsCachable(): void
    {
        $result = $this->getService(['uid' => 12])->evaluateStatic($this->getTarget());

        self::assertTrue($result['cachable']);
        self::assertSame([], $result['explanation']);
    }

    public function testStaticCheckWithSkipProcessingIsNotCachable(): void
    {
        $service = $this->getService(['uid' => 12], static fn(CacheRuleEvent $event) => $event->setSkipProcessing(true));

        self::assertFalse($service->evaluateStatic($this->getTarget())['cachable']);
    }

    public function testStaticCheckForMissingPage(): void
    {
        $result = $this->getService([])->evaluateStatic($this->getTarget());

        self::assertFalse($result['cachable']);
        self::assertStringContainsString('does not exist or is not visible', (string) current($result['explanation']));
        self::assertSame([], $this->events);
    }

    public function testDryRunRequest(): void
    {
        $requestFactory = $this->createMock(RequestFactory::class);
        $requestFactory->expects(self::once())->method('request')
            ->with(self::URI, 'GET', self::callback(static fn(array $options): bool => 'signed' === $options['headers'][DryRunService::REQUEST_HEADER]
                    && 'staticfilecache=typo_user_logged_in' === $options['headers']['Cookie']
                    && false === $options['allow_redirects']
                    && false === $options['http_errors']))
            ->willReturn((new Response())
                ->withHeader(DryRunService::RESULT_HEADER, DryRunService::RESULT_NOT_CACHABLE)
                ->withHeader(DryRunService::EXPLANATION_HEADER, ['First', 'Second']));

        $result = $this->getService([], null, $requestFactory)->evaluateRequest(self::URI);

        self::assertSame(['statusCode' => 200, 'cachable' => false, 'explanation' => ['First', 'Second']], $result);
    }

    public function testDryRunRequestWithoutResultHeader(): void
    {
        $requestFactory = $this->createStub(RequestFactory::class);
        $requestFactory->method('request')->willReturn(new Response(null, 301));

        $result = $this->getService([], null, $requestFactory)->evaluateRequest(self::URI);

        self::assertSame(['statusCode' => 301, 'cachable' => null, 'explanation' => []], $result);
    }

    public function testDryRunNeedsHost(): void
    {
        $this->expectException(\RuntimeException::class);

        $this->getService([])->evaluateRequest('/page/');
    }

    public function testResolveUriWithoutSite(): void
    {
        $siteMatcher = $this->createStub(SiteMatcher::class);
        $siteMatcher->method('matchRequest')->willReturn($this->createStub(RouteResultInterface::class));

        $this->expectException(\RuntimeException::class);
        $this->expectExceptionCode(1765446101);

        $this->getService([], null, null, $siteMatcher)->resolveUri(self::URI);
    }

    /**
     * @param array<string, mixed> $pageRecord
     */
    private function getService(array $pageRecord, ?\Closure $listener = null, ?RequestFactory $requestFactory = null, ?SiteMatcher $siteMatcher = null): ExplanationService
    {
        $eventDispatcher = new class ($this->events, $listener) implements EventDispatcherInterface {
            /**
             * @param CacheRuleEvent[] $events
             */
            public function __construct(private array &$events, private readonly ?\Closure $listener) {}

            public function dispatch(object $event): object
            {
                $this->events[] = $event;
                if (null !== $this->listener) {
                    ($this->listener)($event);
                }

                return $event;
            }
        };

        $dryRunService = $this->createStub(DryRunService::class);
        $dryRunService->method('createHeaderValue')->willReturn('signed');
        $configurationService = $this->createStub(ConfigurationService::class);

        return new class ($pageRecord, $this->createStub(SiteFinder::class), $siteMatcher ?? $this->createStub(SiteMatcher::class), $eventDispatcher, $this->context, $dryRunService, $requestFactory ?? $this->createStub(RequestFactory::class), $configurationService) extends ExplanationService {
            /**
             * @param array<string, mixed> $pageRecord
             */
            public function __construct(private readonly array $pageRecord, SiteFinder $siteFinder, SiteMatcher $siteMatcher, EventDispatcherInterface $eventDispatcher, Context $context, DryRunService $dryRunService, RequestFactory $requestFactory, ConfigurationService $configurationService)
            {
                parent::__construct($siteFinder, $siteMatcher, $eventDispatcher, $context, $dryRunService, $requestFactory, $configurationService);
            }

            protected function getPageRecord(int $pageUid, SiteLanguage $language): array
            {
                return $this->pageRecord;
            }
        };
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
