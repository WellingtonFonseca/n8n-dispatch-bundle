<?php

declare(strict_types=1);

namespace MauticPlugin\N8nDispatchBundle\EventListener;

use Mautic\CampaignBundle\Entity\Campaign;
use Mautic\CampaignBundle\Entity\LeadEventLog;
use Mautic\CampaignBundle\Event\PendingEvent;
use Mautic\LeadBundle\Entity\Lead;
use Mautic\LeadBundle\Model\DoNotContact as DncModel;
use Mautic\PluginBundle\Helper\IntegrationHelper;
use MauticPlugin\N8nDispatchBundle\Entity\DispatchTracking;
use MauticPlugin\N8nDispatchBundle\Entity\HsmTemplate;
use MauticPlugin\N8nDispatchBundle\Model\HsmTemplateModel;
use MauticPlugin\N8nDispatchBundle\N8nDispatchEvents;
use MauticPlugin\N8nDispatchBundle\Resolver\LocaleConventions;
use MauticPlugin\N8nDispatchBundle\Resolver\VariableResolver;
use MauticPlugin\N8nDispatchBundle\Service\DispatchFailureReasons;
use MauticPlugin\N8nDispatchBundle\Service\Provider\HsmProviderGateway;
use MauticPlugin\N8nDispatchBundle\Service\Provider\HsmProviderOutcome;
use MauticPlugin\N8nDispatchBundle\Service\Provider\HsmSendRequest;
use MauticPlugin\N8nDispatchBundle\Service\Provider\HsmSendResult;
use MauticPlugin\N8nDispatchBundle\Service\Provider\NullHsmProviderGateway;
use MauticPlugin\N8nDispatchBundle\Service\StatusTracker;
use Psr\Log\LoggerInterface;
use Symfony\Contracts\HttpClient\HttpClientInterface;
use MauticPlugin\N8nDispatchBundle\Entity\EventLogEntry;
use MauticPlugin\N8nDispatchBundle\Service\Log\EventLog;

/**
 * Handles the "Send via n8n (HSM)" Campaign Action — same
 * status/dispatch/outcome shape as CampaignTriggerSubscriber (Email) and
 * SmsCampaignTriggerSubscriber (SMS); the flow it shares with SMS (status
 * branches, Do Not Contact and phone checks, the HTTP call, the outcome on
 * the log) is in AbstractTemplateDispatchSubscriber, and the full
 * 'test'/'production'/'paused' rationale in CampaignTriggerSubscriber's docblock.
 *
 * Differences from both of those:
 * - No message text sent anywhere — HSM has no Mautic-side template
 *   content, WhatsApp already has the real template on its side. But
 *   'router', 'hsmTemplate' (the WhatsApp-side template descriptor
 *   itself, e.g. "lembrete_aula_v1" — not to be confused with
 *   'hsmTemplateId' below, this listener's own local variable naming
 *   follows the entity's Entity/HsmTemplate.php::getHsmTemplate()),
 *   'type' (WhatsApp send shape — text, image, carousel, ...; see that
 *   entity's own TYPE_TEXT docblock), and 'variables' (resolved from the
 *   template's own {{name}}-mapped 'variablesJson', same convention
 *   Email/SMS use — see that entity's own docblock for why it carries a
 *   'text' field despite never sending it) all come from the HsmTemplate
 *   the event points at ('hsmTemplateId' property — which HsmTemplate
 *   entity a campaign picked, an int, set by Form/Type/
 *   HsmDispatchActionType.php's own 'hsmTemplateId' field), read fresh
 *   on every run so an edit to the template reaches every campaign using
 *   it — same reasoning as SmsCampaignTriggerSubscriber's own move.
 *   Events saved before templates existed have no 'hsmTemplateId' and
 *   still carry their own inline 'router'/'hsmId'/'variablesJson' (the
 *   inline property kept its original pre-rename key, 'hsmId' — it's
 *   historical serialized data already on disk, nothing to gain from
 *   renaming it retroactively; and, since 'type' never existed as an
 *   inline field, always default to HsmTemplate::TYPE_TEXT) — those keep
 *   working as-is until the event is re-saved with a template picked.
 *   Replaces the positional ($1, $2, ...) variable picker this action's
 *   own form used to have, dropped when router/hsmTemplate/variables all
 *   moved onto the template.
 * - No native Mautic history entity: unlike Email (Stat/email_stats) and
 *   SMS (Stat/sms_message_stats), Mautic core has no HSM/WhatsApp bundle
 *   at all to hook a Stat into (see the plugin's original architecture
 *   decision — this is exactly why HSM needs the Campaign Action pattern
 *   in the first place). The dispatch outcome still lands on the
 *   contact's Timeline through this plugin's own generic
 *   'n8ndispatch'-metadata card (same timelineTemplate as Email/SMS), just
 *   without a second, natively-categorized entry alongside it.
 */
class HsmCampaignTriggerSubscriber extends AbstractTemplateDispatchSubscriber
{
    public function __construct(
        IntegrationHelper $integrationHelper,
        HttpClientInterface $httpClient,
        LoggerInterface $logger,
        VariableResolver $variableResolver,
        DncModel $dncModel,
        private HsmTemplateModel $hsmTemplateModel,
        DispatchFailureReasons $failureReasons,
        ?StatusTracker $statusTracker = null,
        private HsmProviderGateway $providerGateway = new NullHsmProviderGateway(),
        ?EventLog $eventLog = null,
    ) {
        parent::__construct($integrationHelper, $httpClient, $logger, $variableResolver, $dncModel, $failureReasons, $statusTracker, $eventLog);
    }

    public static function getSubscribedEvents(): array
    {
        return [
            N8nDispatchEvents::ON_CAMPAIGN_TRIGGER_HSM_SEND => 'onHsmSend',
        ];
    }

    public function onHsmSend(PendingEvent $event): void
    {
        $this->handle($event);
    }

    protected function context(): string
    {
        return 'n8ndispatch.hsm.send';
    }

    protected function action(): string
    {
        return 'hsm.send';
    }

    protected function label(): string
    {
        return 'HSM';
    }

    protected function channel(): string
    {
        return DispatchTracking::CHANNEL_HSM;
    }

    protected function trackedIds(): array
    {
        return [
            ['body' => 'logSendHsmId', 'meta' => 'logSendHsmId', 'ref' => DispatchTracking::REF_HSM_ID],
            // The Meta broker's own id for the message — its status is separate
            // from the Mirror's (logSendHsmId), so it is kept and tracked on its own.
            ['body' => 'uuid', 'meta' => 'logSendHsmUuid', 'ref' => DispatchTracking::REF_HSM_UUID],
        ];
    }

    /**
     * Unlike Email/SMS, n8n's workflow side for this channel doesn't
     * reliably return a real body yet (confirmed live: a 200 with an empty
     * body, meaning the request landed but nothing indicates whether a
     * WhatsApp send actually happened) — until it does, an empty response is
     * a failure too, not just a status code >= 300, on request.
     */
    protected function emptyAnswerFails(): bool
    {
        return true;
    }

    protected function step(PendingEvent $event, array $config): ?array
    {
        $router        = (string) ($config['router'] ?? '');
        $hsmTemplate   = (string) ($config['hsmId'] ?? '');
        $hsmType       = HsmTemplate::TYPE_TEXT;
        $variablesJson = (string) ($config['variablesJson'] ?? '{}');
        $templateId    = (int) ($config['hsmTemplateId'] ?? 0);
        $language      = LocaleConventions::DEFAULT_LOCALE;
        $cards         = [];
        $provider      = HsmTemplate::PROVIDER_N8N;
        $numberId      = null;
        $templateLanguage = '';

        if ($templateId > 0) {
            $template = $this->hsmTemplateModel->getEntity($templateId);

            // Checked before the status branch on purpose: a deleted
            // template is a configuration error worth surfacing in 'test'
            // too, not only once the step is flipped to 'production'.
            if (null === $template) {
                EventLog::note($this->eventLog, EventLogEntry::SOURCE_CAMPAIGN, $this->label().' step failed: HSM template #'.$templateId.' not found', null, null, null, true);
                $event->failAll($this->failureReasons->translated(DispatchFailureReasons::HSM_TEMPLATE_NOT_FOUND, ['%id%' => $templateId]));

                return null;
            }

            $router        = (string) $template->getRouter();
            $hsmTemplate   = (string) $template->getHsmTemplate();
            $hsmType       = $template->getType();
            $variablesJson = (string) ($template->getVariablesJson() ?? '{}');
            $language      = $template->getLanguage();
            $cards         = $template->usesCards() ? $template->getCardsPayload() : [];
            $provider      = $template->getProvider();
            $numberId      = $template->getWhatsappNumberId();
            $templateLanguage = (string) $template->getTemplateLanguage();
        }

        return ['router' => $router, 'hsmTemplate' => $hsmTemplate, 'type' => $hsmType, 'variablesJson' => $variablesJson, 'language' => $language, 'cards' => $cards, 'provider' => $provider, 'numberId' => $numberId, 'templateLanguage' => $templateLanguage];
    }

    protected function sendsThroughProvider(array $step): bool
    {
        return HsmTemplate::PROVIDER_DIALOGHSM === $step['provider'];
    }

    /**
     * The DialogHSM takes the message and tracks it from there (its own log, timeline entry and webhook): our part ends at its
     * answer, as for the Email sent through Mautic's own mailer. A message it refuses fails this contact with its reason.
     */
    protected function dispatchThroughProvider(PendingEvent $event, LeadEventLog $log, Lead $contact, Campaign $campaign, string $status, array $step, string $phone, array $variables): void
    {
        $request = $this->providerRequest($contact, $phone, $step, $variables, $campaign->getId(), $event->getEvent()->getId(), $log->getId());
        $empty   = $request->firstEmptyVariable();

        // The Meta refuses a parameter with no text: the call would only fail and leave a failed log on the other plugin.
        $result = null === $empty
            ? $this->providerGateway->send($request)
            : HsmSendResult::refused($this->failureReasons->text(DispatchFailureReasons::VARIABLE_EMPTY, ['%number%' => (string) $empty]));

        $log->appendToMetadata(['n8ndispatch' => HsmProviderOutcome::card($request, $status, $result)]);

        $contactId = (int) $contact->getId();

        if ($result->accepted) {
            EventLog::note($this->eventLog, EventLogEntry::SOURCE_CAMPAIGN, $this->label().' step passed', $contactId, (int) $log->getId());
            $event->pass($log);

            return;
        }

        EventLog::note($this->eventLog, EventLogEntry::SOURCE_CAMPAIGN, $this->label().' step failed', $contactId, (int) $log->getId(), $this->failureReasons->reason((string) $result->error), true);
        $event->fail($log, $this->failureReasons->reason((string) $result->error));
    }

    /**
     * @param array<string, mixed>  $step
     * @param array<string, string> $variables
     */
    private function providerRequest(Lead $contact, string $phone, array $step, array $variables, ?int $campaignId, ?int $campaignEventId, ?int $logId = null): HsmSendRequest
    {
        // The mapping rows of the buttons are named button_<position>_<kind> (button_1_url): they are not {{n}} of the body.
        $buttons = [];

        foreach ($variables as $name => $value) {
            if (1 === preg_match('/^button_(\d+)_([a-z_]+)$/', (string) $name, $m)) {
                $buttons[(int) $m[1]] = ['type' => $m[2], 'value' => (string) $value];
                unset($variables[$name]);
            }
        }

        return new HsmSendRequest(
            contactId: (int) $contact->getId(),
            phone: $phone,
            // The language the 360dialog gave the template; templates saved before it existed keep the old value.
            language: '' !== ($step['templateLanguage'] ?? '') ? $step['templateLanguage'] : $step['language'],
            template: $step['hsmTemplate'],
            type: $step['type'],
            variables: $variables,
            cards: $step['cards'],
            numberId: (int) $step['numberId'],
            campaignId: $campaignId,
            campaignEventId: $campaignEventId,
            buttonVariables: $buttons,
            logId: $logId,
        );
    }

    protected function buildPayload(Lead $contact, string $phone, string $status, array $step, array $variables): array
    {
        // Test and paused steps show what would go to the provider, in the shape a real send leaves on the log.
        if ($this->sendsThroughProvider($step)) {
            return HsmProviderOutcome::card($this->providerRequest($contact, $phone, $step, $variables, null, null), $status, null);
        }

        // Rows of the buttons of a DialogHSM template (button_<n>_<kind>) left after switching the provider to n8n: not for the webhook.
        foreach (array_keys($variables) as $key) {
            if (str_starts_with((string) $key, 'button_')) {
                unset($variables[$key]);
            }
        }

        $payload = [
            'contact_id'                    => $contact->getId(),
            'contact_email'                 => $contact->getEmail(),
            'contact_phone'                 => $phone,
            'contact_name'                  => $contact->getName(),
            // Same fields, same reasoning as CampaignTriggerSubscriber's
            // own buildPayload() — see that one's docblock.
            'contact_inst_id_lyceum'        => $this->variableResolver->resolveContactField($contact, 'inst_id_lyceum'),
            'contact_inst_id_company'       => $this->variableResolver->resolveContactField($contact, 'inst_id_company'),
            'contact_inst_alias'            => $this->variableResolver->resolveContactField($contact, 'inst_alias'),
            'enro_academic_record'          => $this->variableResolver->resolveContactField($contact, 'enro_academic_record'),
            'status'                        => $status,
            // See CampaignTriggerSubscriber::buildPayload().
            'language'                      => $step['language'],
            'hsm_router'                    => $step['router'],
            'hsm_template'                  => $step['hsmTemplate'],
            'hsm_type'                      => $step['type'],
            'variables'                     => $variables,
        ];

        // Carousel and image only (step() leaves [] for the other types): [{card_index, header_image_link}, ...],
        // card_index being the image's position.
        if ([] !== $step['cards']) {
            $payload['cards'] = $step['cards'];
        }

        return $payload;
    }
}
