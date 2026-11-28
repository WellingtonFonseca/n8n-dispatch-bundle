<?php

declare(strict_types=1);

namespace MauticPlugin\N8nDispatchBundle\Service;

/**
 * The meaning -> color map of the badges (Assets/css/badges.css): the CSS classes are named by color (badge-green), the data keep their
 * meaning (test, production, paused...). Twin of Assets/js/badge-color.js: keep the two in step.
 */
final class BadgeColor
{
    private const MAP = [
        'green'     => ['production', 'success', 'active', 'published', 'completed', 'sent'],
        'red'       => ['failed', 'danger', 'unpublished', 'error', 'bounced', 'remove'],
        'orange'    => ['pending', 'paused', 'warning', 'distinct', 'condition', 'working', 'queued', 'rebuilding'],
        'blue'      => ['info', 'flag', 'restart', 'version', 'translation', 'duplicate'],
        'purple'    => ['test', 'action', 'abtest', 'clone'],
        'teal'      => ['emailtype', 'settings'],
        'gray'      => ['neutral', 'inactive', 'locked', 'move', 'empty'],
        'cool-gray' => ['draft'],
    ];

    /** The color name of a meaning ('production' -> 'green'); an unknown meaning is gray. */
    public static function of(string $meaning): string
    {
        foreach (self::MAP as $color => $meanings) {
            if (in_array($meaning, $meanings, true)) {
                return $color;
            }
        }

        return 'gray';
    }

    /** The CSS class of a meaning ('production' -> 'badge-green'). */
    public static function cssClass(string $meaning): string
    {
        return 'badge-'.self::of($meaning);
    }
}
