<?php

declare(strict_types=1);

namespace MauticPlugin\N8nDispatchBundle\Twig;

use MauticPlugin\N8nDispatchBundle\Service\BadgeColor;
use Twig\Extension\AbstractExtension;
use Twig\TwigFilter;

/** `{{ status|badge_color }}` -> `badge-green` (Service/BadgeColor.php). */
final class BadgeColorExtension extends AbstractExtension
{
    public function getFilters(): array
    {
        return [new TwigFilter('badge_color', BadgeColor::cssClass(...))];
    }
}
