<?php

declare(strict_types=1);

namespace App\Controller;

use Symfony\Component\EventDispatcher\Attribute\AsEventListener;
use Symfony\Component\HttpKernel\Event\ResponseEvent;

/**
 * The pages show text from GitHub and from agents. If some of it ever got through as markup, the browser still would not run it.
 */
#[AsEventListener]
final readonly class SecurityHeaders
{
    public function __invoke(ResponseEvent $event): void
    {
        $headers = $event->getResponse()->headers;
        $headers->set('X-Content-Type-Options', 'nosniff');
        $headers->set('Referrer-Policy', 'no-referrer');
        // Symfony's own error page needs inline styles, and shows nothing from outside.
        if (!$event->getResponse()->isServerError()) {
            $headers->set('Content-Security-Policy', "default-src 'none'; style-src 'self'; script-src 'self'; connect-src 'self'; img-src 'self'; form-action 'self'; base-uri 'none'; frame-ancestors 'none'");
        }
    }
}
