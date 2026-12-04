<?php

declare(strict_types=1);

namespace MauticPlugin\N8nDispatchBundle\Entity;

use Doctrine\ORM\Mapping as ORM;
use Mautic\CoreBundle\Doctrine\Mapping\ClassMetadataBuilder;
use Mautic\CoreBundle\Entity\FormEntity;
use MauticPlugin\N8nDispatchBundle\Resolver\LocaleConventions;
use MauticPlugin\N8nDispatchBundle\Entity\Validation\MappedVariables;
use MauticPlugin\N8nDispatchBundle\Entity\Validation\NumericVariables;
use MauticPlugin\N8nDispatchBundle\Entity\Validation\SmsProviderFields;
use MauticPlugin\N8nDispatchBundle\Entity\Validation\SequentialVariables;
use Symfony\Component\Validator\Constraints as Assert;
use Symfony\Component\Validator\Mapping\ClassMetadata;

/**
 * A reusable SMS message for the "Send via n8n (SMS)" Campaign Action:
 * the text plus its {{variable}} source mapping, the same two things
 * that action used to store inline on each campaign event. Moving them
 * here lets several campaigns point at one template, so editing the
 * message or a variable's source is done once instead of once per
 * campaign. 'variablesJson' keeps the exact same JSON shape documented
 * on Form/Type/EmailDispatchActionType.php, so VariableResolver reads it
 * unchanged.
 *
 * The table is created by N8nDispatchBundle::onPluginUpdate() — this
 * plugin was already installed before this entity existed, so the
 * install-time schema creation never runs for it.
 */
class SmsTemplate extends FormEntity
{
    public const TABLE_NAME = 'n8n_dispatch_sms_templates';

    // How the template is sent: through the n8n webhook, or through the Infobip plugin (infobipNumberId names one of its numbers).
    public const PROVIDER_N8N     = 'n8n';
    public const PROVIDER_INFOBIP = 'infobip';

    private ?int $id = null;

    private ?string $name = null;

    private string $language = LocaleConventions::DEFAULT_LOCALE;

    private ?string $description = null;

    private string $provider = self::PROVIDER_N8N;

    // Id of a number of the Infobip plugin (the "Router" of the form). A plain integer on purpose: no ORM association to a
    // class that is missing on an instance without that plugin.
    private ?int $infobipNumberId = null;

    private ?string $text = null;

    private ?string $variablesJson = null;

    /**
     * Same pattern as every other clonable core entity (e.g. PointBundle's
     * Trigger, EmailBundle's Email): FormEntity::__clone() resets the
     * publish/audit fields it owns, but knows nothing about this class's
     * own $id — left alone, `clone $entity` keeps the original row's id.
     * Doctrine then sees a non-empty id on an unmanaged entity and treats
     * it as *detached* rather than *new* (its id generator isn't
     * "natural" — see UnitOfWork::getEntityState()), so persist() on Save
     * throws instead of inserting a new row: Clone opens the form fine,
     * but Save silently does nothing.
     */
    public function __clone()
    {
        $this->id = null;

        parent::__clone();
    }

    /**
     * @param ORM\ClassMetadata<SmsTemplate> $metadata
     */
    public static function loadMetadata(ORM\ClassMetadata $metadata): void
    {
        $builder = new ClassMetadataBuilder($metadata);

        $builder->setTable(self::TABLE_NAME)
            ->setCustomRepositoryClass(SmsTemplateRepository::class);

        // id, name, description (+ FormEntity's isPublished/created/modified
        // columns, mapped by FormEntity's own loadMetadata()).
        $builder->addIdColumns();

        // Not addNamedField(): needs the 'default' column option so
        // ALTER TABLE ADD COLUMN (N8nDispatchBundle::onPluginUpdate(), for
        // installs that already have this table) backfills existing rows
        // with pt_BR — templates saved before the language existed keep
        // the formatting every dispatch already had.
        $builder->createField('language', 'string')
            ->columnName('language')
            ->option('default', LocaleConventions::DEFAULT_LOCALE)
            ->build();

        // Not addNamedField(): needs the 'default' column option, like language, so ALTER TABLE ADD COLUMN backfills
        // the rows already saved with n8n.
        $builder->createField('provider', 'string')
            ->columnName('provider')
            ->option('default', self::PROVIDER_N8N)
            ->build();

        $builder->createField('infobipNumberId', 'integer')
            ->columnName('infobip_number_id')
            ->nullable()
            ->build();

        $builder->addField('text', 'text');

        $builder->addNamedField('variablesJson', 'text', 'variables_json', true);
    }

    public static function loadValidatorMetadata(ClassMetadata $metadata): void
    {
        $metadata->addPropertyConstraint('name', new Assert\NotBlank([
            'message' => 'mautic.core.name.required',
        ]));

        $metadata->addPropertyConstraint('provider', new Assert\Choice([
            'choices' => [self::PROVIDER_N8N, self::PROVIDER_INFOBIP],
            'message' => 'mautic.n8ndispatch.smstemplate.error.provider_invalid',
        ]));

        $metadata->addConstraint(new Assert\Callback([SmsProviderFields::class, 'validate']));

        $metadata->addPropertyConstraint('text', new Assert\NotBlank([
            'message' => 'mautic.core.value.required',
        ]));

        // Positional placeholders only, {{1}}, {{2}}, ... (same rule as the HSM template).
        $metadata->addPropertyConstraint('text', new Assert\Callback([NumericVariables::class, 'validate']));

        // No skipped number and no {{0}}: the SMS uses the same positional pattern as the HSM.
        $metadata->addPropertyConstraint('text', new Assert\Callback([SequentialVariables::class, 'validate']));

        // Every placeholder needs a filled-in source on the variable rows below the text.
        $metadata->addPropertyConstraint('text', new Assert\Callback([MappedVariables::class, 'validate']));
    }

    public function getId(): ?int
    {
        return $this->id;
    }

    public function getName(): ?string
    {
        return $this->name;
    }

    public function setName(?string $name): self
    {
        $this->isChanged('name', $name);
        $this->name = $name;

        return $this;
    }

    public function getLanguage(): string
    {
        return $this->language;
    }

    public function setLanguage(string $language): self
    {
        $this->isChanged('language', $language);
        $this->language = $language;

        return $this;
    }

    public function getDescription(): ?string
    {
        return $this->description;
    }

    public function setDescription(?string $description): self
    {
        $this->isChanged('description', $description);
        $this->description = $description;

        return $this;
    }

    public function getProvider(): string
    {
        return $this->provider;
    }

    public function setProvider(string $provider): self
    {
        $this->isChanged('provider', $provider);
        $this->provider = $provider;

        return $this;
    }

    public function usesInfobip(): bool
    {
        return self::PROVIDER_INFOBIP === $this->provider;
    }

    public function getInfobipNumberId(): ?int
    {
        return $this->infobipNumberId;
    }

    public function setInfobipNumberId(?int $infobipNumberId): self
    {
        $this->isChanged('infobipNumberId', $infobipNumberId);
        $this->infobipNumberId = $infobipNumberId;

        return $this;
    }

    public function getText(): ?string
    {
        return $this->text;
    }

    public function setText(?string $text): self
    {
        $this->isChanged('text', $text);
        $this->text = $text;

        return $this;
    }

    public function getVariablesJson(): ?string
    {
        return $this->variablesJson;
    }

    public function setVariablesJson(?string $variablesJson): self
    {
        $this->isChanged('variablesJson', $variablesJson);
        $this->variablesJson = $variablesJson;

        return $this;
    }
}
