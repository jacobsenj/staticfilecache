<?php

declare(strict_types=1);

namespace SFC\Staticfilecache\Tests\Unit\Cache\Listener;

use SFC\Staticfilecache\Cache\Listener\NoErrorPageSubRequestListener;
use SFC\Staticfilecache\Event\CacheRuleFallbackEvent;
use TYPO3\CMS\Core\Http\ServerRequest;

class NoErrorPageSubRequestListenerTest extends AbstractListenerTest
{
    public function testNoExplanation(): void
    {
        $listener = new NoErrorPageSubRequestListener();

        $event = new CacheRuleFallbackEvent(new ServerRequest(), [], false);
        $listener($event);

        self::assertEquals([], $event->getExplanation());
        self::assertEquals(false, $event->isSkipProcessing());
    }

    public function testExplanationAndSkip(): void
    {
        $listener = new NoErrorPageSubRequestListener();

        $request = (new ServerRequest())->withAttribute('originalRequest', new ServerRequest());
        $event = new CacheRuleFallbackEvent($request, [], false);
        $listener($event);

        self::assertArrayHasKey(NoErrorPageSubRequestListener::class, $event->getExplanation());
        self::assertEquals(true, $event->isSkipProcessing());
    }
}
