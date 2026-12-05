<?php

declare(strict_types=1);

use Mautic\CoreBundle\DependencyInjection\MauticCoreExtension;
use Symfony\Component\DependencyInjection\Loader\Configurator\ContainerConfigurator;

use function Symfony\Component\DependencyInjection\Loader\Configurator\service;

return function (ContainerConfigurator $configurator): void {
    $services = $configurator->services()
        ->defaults()
        ->autowire()
        ->autoconfigure()
        ->public();

    // Integration/N8nDispatchIntegration.php is excluded here: its constructor takes a fixed,
    // untyped-by-convention list of core service ids (same pattern every Mautic Integration
    // uses, e.g. MauticClearbitBundle), so it's registered explicitly in Config/config.php's
    // services.integrations block instead of relying on autowiring to guess the right services.
    // Service/Provider/Dialog/ names the DialogHSM plugin's classes: it is registered below only where they exist.
    $excludes = [
        'Integration/N8nDispatchIntegration.php',
        'Service/Provider/Dialog',
        // Values made with `new` at the moment of a send, not services: their constructors take plain values.
        'Service/Provider/HsmSendRequest.php',
        'Service/Provider/HsmSendResult.php',
        // Same for the SMS; Service/Provider/Infobip/ names the Infobip plugin's classes: registered below only where they exist.
        'Service/Provider/Infobip',
        'Service/Provider/SmsSendRequest.php',
        'Service/Provider/SmsSendResult.php',
    ];

    $services->load('MauticPlugin\\N8nDispatchBundle\\', '../')
        ->exclude('../{'.implode(',', array_merge(MauticCoreExtension::DEFAULT_EXCLUDES, $excludes)).'}');

    // Entity/ is in DEFAULT_EXCLUDES; repositories still have to be services
    // (CommonRepository is a ServiceEntityRepository) — same as core bundles.
    $services->load('MauticPlugin\\N8nDispatchBundle\\Entity\\', '../Entity/*Repository.php')
        ->tag(Doctrine\Bundle\DoctrineBundle\DependencyInjection\Compiler\ServiceRepositoryCompilerPass::REPOSITORY_SERVICE_TAG);

    // A plain string argument cannot be autowired.
    $services->set(MauticPlugin\N8nDispatchBundle\Service\BackgroundCommandLauncher::class)
        ->args(['%kernel.project_dir%', null]);

    // The jobs are in lanes. A lane takes one job per tick and its jobs lock each other; lanes never block each other.
    // The status poll and the Mirror resync share a lane (both call n8n, one at a time; the first due one takes the
    // turn). The failure sweep reads only our table, so a long resync must not hide its alert: a lane of its own.
    $services->set(MauticPlugin\N8nDispatchBundle\Service\JobScheduler::class)
        ->args([
            [
                [service(MauticPlugin\N8nDispatchBundle\Service\FailureSweepJob::class)],
                [service(MauticPlugin\N8nDispatchBundle\Service\StatusPollJob::class), service(MauticPlugin\N8nDispatchBundle\Service\MirrorResyncJob::class)],
            ],
            service(MauticPlugin\N8nDispatchBundle\Entity\PollRunRepository::class),
            service(MauticPlugin\N8nDispatchBundle\Service\BackgroundCommandLauncher::class),
            service(Psr\Log\LoggerInterface::class),
        ]);

    // One pacer per class: it remembers when the last call started, and the status poll and the Mirror resync must not
    // count each other's calls.
    $services->set(MauticPlugin\N8nDispatchBundle\Service\CallPacer::class)->share(false);

    // Core registers its cache helper only under this id, so autowiring by class finds nothing.
    $services->set(MauticPlugin\N8nDispatchBundle\Service\Alert\AlertThrottle::class)
        ->args([service('mautic.helper.cache_storage')]);

    // Doctrine does not pick up an EventSubscriber by autoconfiguration here (core tags its own the same way).
    $services->get(MauticPlugin\N8nDispatchBundle\EventListener\TemplateRenameSubscriber::class)
        ->tag('doctrine.event_subscriber');

    // The DialogHSM plugin is optional. Where its classes exist the gateway is the real one; anywhere else it is the
    // null gateway and nothing of Service/Provider/Dialog/ is read or autoloaded. The class name is a string on purpose:
    // ::class would not autoload either, but a string cannot be mistaken for a use of the class.
    $gateway = class_exists('MauticPlugin\\DialogHSMBundle\\Integration\\DialogHSMIntegration')
        ? MauticPlugin\N8nDispatchBundle\Service\Provider\Dialog\DialogHsmGateway::class
        : MauticPlugin\N8nDispatchBundle\Service\Provider\NullHsmProviderGateway::class;

    $services->set($gateway);
    $services->alias(MauticPlugin\N8nDispatchBundle\Service\Provider\HsmProviderGateway::class, $gateway);

    // The Infobip plugin is optional too: same rule for the SMS gateway.
    // InfobipEvents is checked too: an older Infobip plugin (before the report webhook) lacks it, and the gateway and subscriber need it.
    $smsGateway = class_exists('MauticPlugin\\MauticInfobipBundle\\Integration\\MauticInfobipIntegration') && class_exists('MauticPlugin\\MauticInfobipBundle\\InfobipEvents')
        ? MauticPlugin\N8nDispatchBundle\Service\Provider\Infobip\InfobipSmsGateway::class
        : MauticPlugin\N8nDispatchBundle\Service\Provider\NullSmsProviderGateway::class;

    $services->set($smsGateway);
    $services->alias(MauticPlugin\N8nDispatchBundle\Service\Provider\SmsProviderGateway::class, $smsGateway);

    // The delivery reports Infobip posts to its plugin's webhook are applied to the dispatch log by this subscriber: also only where the plugin exists.
    if (MauticPlugin\N8nDispatchBundle\Service\Provider\Infobip\InfobipSmsGateway::class === $smsGateway) {
        $services->set(MauticPlugin\N8nDispatchBundle\Service\Provider\Infobip\InfobipReportSubscriber::class);
        // The hourly recovery of the reports the webhook missed (cron: n8ndispatch:infobip:recover).
        $services->set(MauticPlugin\N8nDispatchBundle\Service\Provider\Infobip\InfobipStatusRecovery::class);
        $services->set(MauticPlugin\N8nDispatchBundle\Service\Provider\Infobip\InfobipRecoverCommand::class);
    }

    // Mautic's standard CRUD controller (Controller/SmsTemplateController.php,
    // Controller/HsmTemplateController.php) resolves its model by the
    // 'mautic.<bundle>.model.<name>' id convention.
    $services->alias('mautic.n8ndispatch.model.smstemplate', MauticPlugin\N8nDispatchBundle\Model\SmsTemplateModel::class);
    $services->alias('mautic.n8ndispatch.model.hsmtemplate', MauticPlugin\N8nDispatchBundle\Model\HsmTemplateModel::class);
};
