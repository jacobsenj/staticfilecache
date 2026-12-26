<?php

declare(strict_types=1);

namespace SFC\Staticfilecache\Cache\Listener;

use SFC\Staticfilecache\Event\CacheRuleFallbackEvent;

/**
 * Skip the fallback for internal sub-requests of the PageContentErrorHandler.
 *
 * The error handler does not copy all headers of the sub-response (e.g. Content-Encoding
 * in TYPO3 v13), so a compressed static file would be delivered without a matching header.
 */
class NoErrorPageSubRequestListener
{
    public function __invoke(CacheRuleFallbackEvent $event): void
    {
        if (null !== $event->getRequest()->getAttribute('originalRequest')) {
            $event->addExplanation(__CLASS__, 'Internal sub-request for an error page');
            $event->setSkipProcessing(true);
        }
    }
}
