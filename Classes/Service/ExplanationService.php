<?php

declare(strict_types=1);

namespace SFC\Staticfilecache\Service;

use Psr\EventDispatcher\EventDispatcherInterface;
use SFC\Staticfilecache\Event\CacheRuleEvent;
use TYPO3\CMS\Core\Context\Context;
use TYPO3\CMS\Core\Context\LanguageAspectFactory;
use TYPO3\CMS\Core\Context\UserAspect;
use TYPO3\CMS\Core\Context\WorkspaceAspect;
use TYPO3\CMS\Core\Domain\Repository\PageRepository;
use TYPO3\CMS\Core\Http\RequestFactory;
use TYPO3\CMS\Core\Http\Response;
use TYPO3\CMS\Core\Http\ServerRequest;
use TYPO3\CMS\Core\Routing\PageArguments;
use TYPO3\CMS\Core\Routing\SiteMatcher;
use TYPO3\CMS\Core\Routing\SiteRouteResult;
use TYPO3\CMS\Core\Site\Entity\Site;
use TYPO3\CMS\Core\Site\Entity\SiteLanguage;
use TYPO3\CMS\Core\Site\SiteFinder;
use TYPO3\CMS\Frontend\Cache\CacheInstruction;
use TYPO3\CMS\Frontend\Page\PageInformation;

/**
 * "What if" evaluation of the cache rules for a page or URI, without the cache tables.
 *
 * - Static check: dispatches the CacheRuleEvent with a request built from the
 *   site configuration and the page record (anonymous visitor, no rendering).
 * - Dry run: calls the URI with a signed header, the frontend evaluates all
 *   rules after the rendering and reports the result without writing to the cache.
 */
class ExplanationService
{
    /**
     * Aspects that are reset to an anonymous visitor for the static check.
     */
    protected const VISITOR_ASPECTS = ['backend.user', 'frontend.user', 'workspace'];

    public function __construct(
        protected readonly SiteFinder $siteFinder,
        protected readonly SiteMatcher $siteMatcher,
        protected readonly EventDispatcherInterface $eventDispatcher,
        protected readonly Context $context,
        protected readonly DryRunService $dryRunService,
        protected readonly RequestFactory $requestFactory,
        protected readonly ConfigurationService $configurationService,
    ) {}

    /**
     * @return array{uri: string, pageUid: int, site: Site, language: SiteLanguage}
     *
     * @throws \Exception if there is no site, language or URI for the page
     */
    public function resolvePage(int $pageUid, int $languageId = 0): array
    {
        $site = $this->siteFinder->getSiteByPageId($pageUid);
        $language = $site->getLanguageById($languageId);
        $uri = (string) $site->getRouter()->generateUri($pageUid, ['_language' => $language]);

        return ['uri' => $uri, 'pageUid' => $pageUid, 'site' => $site, 'language' => $language];
    }

    /**
     * @return array{uri: string, pageUid: int, site: Site, language: SiteLanguage}
     *
     * @throws \Exception if the URI does not match a site and page
     */
    public function resolveUri(string $uri): array
    {
        $request = new ServerRequest($uri, 'GET');
        $routeResult = $this->siteMatcher->matchRequest($request);
        $site = $routeResult instanceof SiteRouteResult ? $routeResult->getSite() : null;
        $language = $routeResult instanceof SiteRouteResult ? $routeResult->getLanguage() : null;
        if (!$site instanceof Site || !$language instanceof SiteLanguage) {
            throw new \RuntimeException('The URI does not match a site configuration and language.', 1765446101);
        }

        $pageArguments = $site->getRouter()->matchRequest($request, $routeResult);
        if (!$pageArguments instanceof PageArguments) {
            throw new \RuntimeException('The URI does not match a page.', 1765446102);
        }

        return ['uri' => $uri, 'pageUid' => $pageArguments->getPageId(), 'site' => $site, 'language' => $language];
    }

    /**
     * Static check without rendering: rules that need the rendered page
     * (e.g. not cached content elements, the response code) are not evaluated.
     *
     * @param array{uri: string, pageUid: int, site: Site, language: SiteLanguage} $target
     *
     * @return array{cachable: bool, explanation: array<string, string>}
     */
    public function evaluateStatic(array $target): array
    {
        $pageInformation = new PageInformation();
        $pageInformation->setId($target['pageUid']);
        $pageRecord = $this->getPageRecord($target['pageUid'], $target['language']);
        if ([] === $pageRecord) {
            return [
                'cachable' => false,
                'explanation' => [self::class => 'The page does not exist or is not visible (hidden, start/end time, access restriction)'],
            ];
        }
        $pageInformation->setPageRecord($pageRecord);

        $request = (new ServerRequest($target['uri'], 'GET'))
            ->withAttribute('site', $target['site'])
            ->withAttribute('language', $target['language'])
            ->withAttribute('frontend.page.information', $pageInformation)
            ->withAttribute('frontend.cache.instruction', new CacheInstruction());

        $backupRequest = $GLOBALS['TYPO3_REQUEST'] ?? null;
        $backupAspects = [];
        foreach (self::VISITOR_ASPECTS as $name) {
            $backupAspects[$name] = $this->context->getAspect($name);
        }

        try {
            // Evaluate the rules for an anonymous visitor (the CLI has e.g. a backend user)
            $GLOBALS['TYPO3_REQUEST'] = $request;
            $this->context->setAspect('backend.user', new UserAspect());
            $this->context->setAspect('frontend.user', new UserAspect());
            $this->context->setAspect('workspace', new WorkspaceAspect());

            $event = new CacheRuleEvent($request, [], false, new Response());
            $this->eventDispatcher->dispatch($event);
        } finally {
            foreach ($backupAspects as $name => $aspect) {
                $this->context->setAspect($name, $aspect);
            }
            $GLOBALS['TYPO3_REQUEST'] = $backupRequest;
        }

        return [
            'cachable' => !$event->isSkipProcessing() && empty($event->getExplanation()),
            'explanation' => $event->getExplanation(),
        ];
    }

    /**
     * Dry run: call the URI with a signed header. The static file is skipped via the StaticFileCache cookie.
     *
     * @return array{statusCode: int, cachable: ?bool, explanation: string[]}
     *
     * @throws \Exception if the request fails
     */
    public function evaluateRequest(string $uri): array
    {
        if ('' === (string) parse_url($uri, PHP_URL_HOST)) {
            throw new \RuntimeException('The URI "' . $uri . '" has no host. Please use a site base with scheme and host.', 1765446103);
        }

        $response = $this->requestFactory->request($uri, 'GET', [
            'headers' => [
                DryRunService::REQUEST_HEADER => $this->dryRunService->createHeaderValue($uri),
                'Cookie' => CookieService::FE_COOKIE_NAME . '=typo_user_logged_in',
                'User-Agent' => $this->configurationService->get('overrideClientUserAgent') ?: 'TYPO3 StaticFileCache explanation',
            ],
            'http_errors' => false,
            'allow_redirects' => false,
        ]);

        $result = $response->getHeaderLine(DryRunService::RESULT_HEADER);

        return [
            'statusCode' => $response->getStatusCode(),
            'cachable' => '' === $result ? null : DryRunService::RESULT_CACHABLE === $result,
            'explanation' => $response->getHeader(DryRunService::EXPLANATION_HEADER),
        ];
    }

    /**
     * @return array<string, mixed>
     */
    protected function getPageRecord(int $pageUid, SiteLanguage $language): array
    {
        $context = new Context();
        $context->setAspect('language', LanguageAspectFactory::createFromSiteLanguage($language));

        return (new PageRepository($context))->getPage($pageUid, true);
    }
}
