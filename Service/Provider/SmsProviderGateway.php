<?php

declare(strict_types=1);

namespace MauticPlugin\N8nDispatchBundle\Service\Provider;

/**
 * What the SMS templates need from another plugin that can send them (today the Infobip plugin).
 *
 * This is the only door to that plugin: no other class of this plugin may name one of its classes. An instance
 * without it must boot and work as before, so the container gets NullSmsProviderGateway there (Config/services.php).
 */
interface SmsProviderGateway
{
    /**
     * Whether the other plugin is installed and published. Every screen and every send asks this first.
     */
    public function isAvailable(): bool;

    /**
     * The numbers a template can pick (the published ones), by the name the person sees. Empty when the plugin is not available.
     *
     * @return array<int, string> id => name
     */
    public function numbers(): array;

    /**
     * The name of one number, or null when it is missing, unpublished or the plugin is not available.
     */
    public function numberName(int $id): ?string;

    /**
     * Hands one SMS to the other plugin. Never throws: a refusal, a missing number and a failure all are a refused result with the reason.
     */
    public function send(SmsSendRequest $request): SmsSendResult;
}
