<?php

declare(strict_types=1);

namespace MauticPlugin\N8nDispatchBundle\Entity;

use Doctrine\ORM\Mapping as ORM;
use Mautic\CoreBundle\Doctrine\Mapping\ClassMetadataBuilder;

/**
 * One step of a send, step by step, for the "Log" tab of the plugin settings: what the plugin did, in which order, and how it ended.
 * Rows are written by EventLogEntryRepository::record() (plain SQL), never through the entity manager, and dropped after
 * EventLogEntryRepository::KEEP_DAYS days. The table is created by N8nDispatchBundle::onPluginUpdate().
 */
class EventLogEntry
{
    public const TABLE_NAME = 'n8n_dispatch_event_log';

    public const LEVEL_INFO  = 'info';
    public const LEVEL_ERROR = 'error';

    public const SOURCE_CAMPAIGN = 'campaign';
    public const SOURCE_RESEND   = 'resend';
    public const SOURCE_EMAIL    = 'email';
    public const SOURCE_N8N      = 'n8n';
    public const SOURCE_POLL     = 'poll';
    public const SOURCE_INFOBIP  = 'infobip';
    public const SOURCE_DIALOG   = 'dialog';
    public const SOURCE_MIRROR   = 'mirror';
    public const SOURCE_ALERT    = 'alert';
    public const SOURCE_SWEEP    = 'sweep';

    private ?int $id = null;

    private \DateTimeImmutable $createdAt;

    private string $source = '';

    private string $step = '';

    private string $level = self::LEVEL_INFO;

    private ?int $contactId = null;

    private ?int $dispatchId = null;

    private ?string $message = null;

    /**
     * @param ORM\ClassMetadata<EventLogEntry> $metadata
     */
    public static function loadMetadata(ORM\ClassMetadata $metadata): void
    {
        $builder = new ClassMetadataBuilder($metadata);

        $builder->setTable(self::TABLE_NAME)
            ->setCustomRepositoryClass(EventLogEntryRepository::class);

        $builder->addId();

        $builder->addNamedField('createdAt', 'datetime_immutable', 'created_at', false);
        $builder->addNamedField('source', 'string', 'source', false);
        $builder->addNamedField('step', 'string', 'step', false);
        $builder->addNamedField('level', 'string', 'level', false);
        $builder->addNamedField('contactId', 'integer', 'contact_id', true);
        $builder->addNamedField('dispatchId', 'integer', 'dispatch_id', true);
        $builder->addNamedField('message', 'text', 'message', true);

        $builder->addIndex(['created_at'], 'n8n_dispatch_event_log_created');
        $builder->addIndex(['contact_id'], 'n8n_dispatch_event_log_contact');
        $builder->addIndex(['dispatch_id'], 'n8n_dispatch_event_log_dispatch');
    }
}
