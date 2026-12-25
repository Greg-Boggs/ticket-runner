<?php

declare(strict_types=1);

namespace App\Controller;

use Symfony\Component\EventDispatcher\Attribute\AsEventListener;
use Symfony\Component\HttpKernel\Event\RequestEvent;
use Symfony\Component\HttpKernel\Exception\AccessDeniedHttpException;

/**
 * Another website can make your browser send a form to this app. The browser says so, and then the app refuses.
 *
 * This covers every page, so a new form cannot forget it.
 */
#[AsEventListener(priority: 100)]
final readonly class SameOrigin
{
    public function __invoke(RequestEvent $event): void
    {
        $request = $event->getRequest();
        if (!$request->isMethodSafe() && 'same-origin' !== $request->headers->get('Sec-Fetch-Site')) {
            throw new AccessDeniedHttpException('This did not come from a page of Ticket Runner, or your browser is too old to say so.');
        }
    }
}
