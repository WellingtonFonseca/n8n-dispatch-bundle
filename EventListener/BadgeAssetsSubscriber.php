<?php

declare(strict_types=1);

namespace MauticPlugin\N8nDispatchBundle\EventListener;

use Mautic\CoreBundle\CoreEvents;
use Mautic\CoreBundle\Event\CustomContentEvent;
use Symfony\Component\EventDispatcher\EventSubscriberInterface;

/**
 * The badge system (Assets/css/badges.css, Assets/js/badge-color.js) on every admin page ('page.header.left'). Static files with a filemtime()
 * version, so the browser keeps them.
 */
class BadgeAssetsSubscriber implements EventSubscriberInterface
{
    public const CSS = 'Assets/css/badges.css';
    public const JS  = 'Assets/js/badge-color.js';

    public static function getSubscribedEvents(): array
    {
        return [
            CoreEvents::VIEW_INJECT_CUSTOM_CONTENT => 'injectViewCustomContent',
        ];
    }

    public function injectViewCustomContent(CustomContentEvent $customContentEvent): void
    {
        if ('page.header.left' !== $customContentEvent->getContext()) {
            return;
        }

        $customContentEvent->addContent(self::html());
    }

    public static function html(): string
    {
        return '<link rel="stylesheet" href="'.self::url(self::CSS).'"><script src="'.self::url(self::JS).'"></script>';
    }

    private static function url(string $path): string
    {
        $mtime = @filemtime(dirname(__DIR__).'/'.$path);

        return '/plugins/N8nDispatchBundle/'.$path.'?v='.(false !== $mtime ? $mtime : time());
    }
}
