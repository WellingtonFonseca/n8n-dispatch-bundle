<?php

declare(strict_types=1);

namespace MauticPlugin\N8nDispatchBundle\Tests\Unit\EventListener;

use Doctrine\Common\Collections\ArrayCollection;
use Mautic\CampaignBundle\Entity\Campaign;
use Mautic\CampaignBundle\Entity\Event;
use Mautic\CampaignBundle\Entity\LeadEventLog;
use Mautic\CampaignBundle\Event\PendingEvent;
use Mautic\CampaignBundle\EventCollector\Accessor\Event\ActionAccessor;
use Mautic\LeadBundle\Entity\DoNotContact;
use Mautic\LeadBundle\Entity\Lead;
use Mautic\LeadBundle\Model\DoNotContact as DncModel;
use Mautic\PluginBundle\Entity\Integration as IntegrationSettings;
use Mautic\PluginBundle\Helper\IntegrationHelper;
use MauticPlugin\N8nDispatchBundle\Entity\SmsTemplate;
use MauticPlugin\N8nDispatchBundle\EventListener\SmsCampaignTriggerSubscriber;
use MauticPlugin\N8nDispatchBundle\Integration\N8nDispatchIntegration;
use MauticPlugin\N8nDispatchBundle\Model\SmsTemplateModel;
use MauticPlugin\N8nDispatchBundle\Resolver\VariableResolver;
use MauticPlugin\N8nDispatchBundle\Service\DispatchFailureReasons;
use MauticPlugin\N8nDispatchBundle\Service\Provider\NullSmsProviderGateway;
use MauticPlugin\N8nDispatchBundle\Service\StatusTracker;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\TestCase;
use Psr\Log\LoggerInterface;
use Symfony\Contracts\HttpClient\HttpClientInterface;
use Symfony\Contracts\HttpClient\ResponseInterface;

#[Group('area:dispatch-email')]
#[Group('area:dispatch-sms')]
#[Group('area:dispatch-hsm')]
#[Group('risk:CRITICO')]
#[Group('risk:DADOS')]
class SmsCampaignTriggerSubscriberTest extends TestCase
{
    private IntegrationHelper $integrationHelper;

    private HttpClientInterface $httpClient;

    private LoggerInterface $logger;

    private VariableResolver $variableResolver;

    private DncModel $dncModel;

    private SmsTemplateModel $smsTemplateModel;

    private StatusTracker $statusTracker;

    private SmsCampaignTriggerSubscriber $subscriber;

    protected function setUp(): void
    {
        $this->integrationHelper = $this->createMock(IntegrationHelper::class);
        $this->httpClient        = $this->createMock(HttpClientInterface::class);
        $this->logger            = $this->createMock(LoggerInterface::class);
        $this->variableResolver  = $this->createMock(VariableResolver::class);
        $this->dncModel          = $this->createMock(DncModel::class);
        // Default every test to "contactable" so the existing dispatch/
        // pass-path tests don't each have to configure this themselves —
        // tests specifically about the DNC gate override it.
        $this->dncModel->method('isContactable')->willReturn(DoNotContact::IS_CONTACTABLE);
        $this->smsTemplateModel = $this->createMock(SmsTemplateModel::class);

        $this->statusTracker = $this->createMock(StatusTracker::class);

        $this->subscriber = new SmsCampaignTriggerSubscriber(
            $this->integrationHelper,
            $this->httpClient,
            $this->logger,
            $this->variableResolver,
            $this->dncModel,
            $this->smsTemplateModel,
            new DispatchFailureReasons(new EnUsTranslator()),
            new NullSmsProviderGateway(),
            $this->statusTracker,
        );

        $this->variableResolver->method('resolveAll')->willReturn(['foo' => 'bar']);
    }

    private function mockIntegration(bool $isPublished, array $keys): void
    {
        $settings = $this->createMock(IntegrationSettings::class);
        $settings->method('isPublished')->willReturn($isPublished);

        $integration = $this->createMock(N8nDispatchIntegration::class);
        $integration->method('getIntegrationSettings')->willReturn($settings);
        $integration->method('getKeys')->willReturn($keys);

        $this->integrationHelper->method('getIntegrationObject')
            ->with(N8nDispatchIntegration::NAME)
            ->willReturn($integration);
    }

    /**
     * @param array<string, mixed> $properties
     */
    private function buildPendingEvent(array $properties, ?string $phone = '+5511999999999'): PendingEvent
    {
        $campaign = new Campaign();

        $event = new Event();
        $event->setType('n8ndispatch.sms.send');
        $event->setCampaign($campaign);
        $event->setProperties($properties);

        $contact = new Lead();
        $contact->setEmail('contact@example.test');
        if (null !== $phone) {
            $contact->setPhone($phone);
        }

        $log = new LeadEventLog();
        $log->setLead($contact);

        return new PendingEvent(new ActionAccessor([]), $event, new ArrayCollection([$log]));
    }

    public function testPausedStatusRecordsPayloadOnTimelineWithoutDispatching(): void
    {
        $pendingEvent = $this->buildPendingEvent(['text' => 'Hi {{foo}}', 'status' => 'paused']);

        $this->httpClient->expects($this->never())->method('request');

        $this->subscriber->onSmsSend($pendingEvent);

        $this->assertCount(0, $pendingEvent->getFailures());
        $successful = $pendingEvent->getSuccessful();
        $this->assertCount(1, $successful);

        /** @var LeadEventLog $passedLog */
        $passedLog = $successful->first();
        $this->assertSame('paused', $passedLog->getMetadata()['n8ndispatch']['status']);
    }

    public function testTestStatusResolvesVariablesIntoTheMessageWithoutDispatching(): void
    {
        $pendingEvent = $this->buildPendingEvent(['text' => 'Hi {{foo}}, code {{missing}}', 'status' => 'test']);

        $this->httpClient->expects($this->never())->method('request');

        $this->subscriber->onSmsSend($pendingEvent);

        $successful = $pendingEvent->getSuccessful();
        $this->assertCount(1, $successful);
        /** @var LeadEventLog $passedLog */
        $passedLog = $successful->first();
        $payload   = $passedLog->getMetadata()['n8ndispatch'];

        $this->assertSame(
            [
                'contact_id'                     => 0,
                'contact_email'                  => 'contact@example.test',
                'contact_phone'                  => '+5511999999999',
                'contact_name'                   => '',
                'contact_inst_id_lyceum'         => '',
                'contact_inst_id_company'        => '',
                'contact_inst_alias'             => '',
                'status'                         => 'test',
                'language'                         => 'pt_BR',
                // {{foo}} resolved from the variable map; {{missing}} has no
                // entry in it (variablesJson only ever has keys the form
                // actually scanned out of the text), so it's left as-is
                // rather than blanked out.
                'message'                        => 'Hi bar, code {{missing}}',
                'variables'                      => ['foo' => 'bar'],
            ],
            $payload
        );
    }

    public function testMissingStatusDefaultsToTestAndRecordsTimelineWithoutDispatching(): void
    {
        $pendingEvent = $this->buildPendingEvent(['text' => 'Hi {{foo}}']);

        $this->httpClient->expects($this->never())->method('request');

        $this->subscriber->onSmsSend($pendingEvent);

        $successful = $pendingEvent->getSuccessful();
        $this->assertCount(1, $successful);
        /** @var LeadEventLog $passedLog */
        $passedLog = $successful->first();
        $this->assertSame('test', $passedLog->getMetadata()['n8ndispatch']['status']);
    }

    public function testProductionStatusFailAllWhenIntegrationNotConfigured(): void
    {
        $pendingEvent = $this->buildPendingEvent(['text' => 'Hi {{foo}}', 'status' => 'production']);

        $this->integrationHelper->method('getIntegrationObject')->willReturn(null);
        $this->httpClient->expects($this->never())->method('request');

        $this->subscriber->onSmsSend($pendingEvent);

        $this->assertCount(1, $pendingEvent->getFailures());
        $this->assertSame('N8nDispatch: the N8N Dispatch integration is not configured/enabled.', $pendingEvent->getFailures()->first()->getFailedLog()->getReason());
    }

    public function testProductionStatusFailAllWhenWebhookUrlIsMissing(): void
    {
        $pendingEvent = $this->buildPendingEvent(['text' => 'Hi {{foo}}', 'status' => 'production']);

        $this->mockIntegration(true, ['webhook_url' => '']);
        $this->httpClient->expects($this->never())->method('request');

        $this->subscriber->onSmsSend($pendingEvent);

        $this->assertCount(1, $pendingEvent->getFailures());
        $this->assertSame('N8nDispatch: webhook_url is not configured.', $pendingEvent->getFailures()->first()->getFailedLog()->getReason());
    }

    public function testProductionStatusPassesWithTheReasonWithoutDispatchingWhenContactIsOnTheSmsDncList(): void
    {
        $pendingEvent = $this->buildPendingEvent(['text' => 'Hi {{foo}}', 'status' => 'production']);

        $this->mockIntegration(true, ['webhook_url' => 'https://n8n.example.test/webhook/dispatch']);

        $this->dncModel = $this->createMock(DncModel::class);
        $this->dncModel->method('isContactable')->with($this->anything(), 'sms')->willReturn(DoNotContact::UNSUBSCRIBED);
        $this->subscriber = new SmsCampaignTriggerSubscriber(
            $this->integrationHelper,
            $this->httpClient,
            $this->logger,
            $this->variableResolver,
            $this->dncModel,
            $this->smsTemplateModel,
            new DispatchFailureReasons(new EnUsTranslator()),
        new NullSmsProviderGateway(),
        );

        $this->httpClient->expects($this->never())->method('request');

        $this->subscriber->onSmsSend($pendingEvent);

        // Passed with the reason, not failed: a failed step is retried until core unpublishes the campaign.
        $this->assertCount(0, $pendingEvent->getFailures());
        $this->assertCount(1, $pendingEvent->getSuccessful());
        $log = $pendingEvent->getSuccessful()->first();
        $this->assertSame(1, $log->getMetadata()['failed']);
        $this->assertSame('N8nDispatch: contact is on the Do Not Contact list for sms.', $log->getMetadata()['reason']);
    }

    public function testProductionStatusFailsAContactWithNoPhoneNumberWithoutCallingTheWebhook(): void
    {
        $pendingEvent = $this->buildPendingEvent(['text' => 'Hi {{foo}}', 'status' => 'production'], phone: null);

        $this->mockIntegration(true, ['webhook_url' => 'https://n8n.example.test/webhook/dispatch']);
        $this->httpClient->expects($this->never())->method('request');

        $this->subscriber->onSmsSend($pendingEvent);

        $failures = $pendingEvent->getFailures();
        $this->assertCount(1, $failures);
        /** @var LeadEventLog $failedLog */
        $failedLog = $failures->first();
        $this->assertSame('N8nDispatch: contact has no phone number.', $failedLog->getFailedLog()->getReason());
    }

    public function testProductionStatusDispatchesTheResolvedMessageAndPhoneNumber(): void
    {
        $pendingEvent = $this->buildPendingEvent(['text' => 'Hi {{foo}}', 'status' => 'production']);

        $this->mockIntegration(true, [
            'webhook_url'   => 'https://n8n.example.test/webhook/dispatch',
            'webhook_token' => 'secret-token',
        ]);

        $response = $this->createMock(ResponseInterface::class);
        $response->method('getStatusCode')->willReturn(200);

        $this->httpClient->expects($this->once())
            ->method('request')
            ->with(
                'POST',
                'https://n8n.example.test/webhook/dispatch',
                $this->callback(function (array $options): bool {
                    $this->assertSame('sms.send', $options['headers']['X-N8n-Dispatch-Action']);
                    $this->assertSame('secret-token', $options['headers']['X-N8n-Dispatch-Token']);
                    $this->assertSame('production', $options['json']['status']);
                    $this->assertSame('Hi bar', $options['json']['message']);
                    $this->assertSame('+5511999999999', $options['json']['contact_phone']);
                    $this->assertSame('contact@example.test', $options['json']['contact_email']);

                    return true;
                })
            )
            ->willReturn($response);

        $this->subscriber->onSmsSend($pendingEvent);

        $this->assertCount(1, $pendingEvent->getSuccessful());
        $this->assertCount(0, $pendingEvent->getFailures());
    }

    public function testProductionStatusFailureReasonUsesTheErrorMessageFromTheResponseBody(): void
    {
        $pendingEvent = $this->buildPendingEvent(['text' => 'Hi {{foo}}', 'status' => 'production']);

        $this->mockIntegration(true, ['webhook_url' => 'https://n8n.example.test/webhook/dispatch']);

        $response = $this->createMock(ResponseInterface::class);
        $response->method('getStatusCode')->willReturn(404);
        $response->method('getContent')->with(false)->willReturn(
            '{"statusCode":404,"statusMessage":"Not Found","error":"code 404, Entity not found - contact"}'
        );
        $this->httpClient->method('request')->willReturn($response);

        $this->subscriber->onSmsSend($pendingEvent);

        $failures = $pendingEvent->getFailures();
        $this->assertCount(1, $failures);
        /** @var LeadEventLog $failedLog */
        $failedLog = $failures->first();
        $this->assertSame(
            'N8nDispatch: code 404, Entity not found - contact',
            $failedLog->getFailedLog()->getReason()
        );
        $this->assertSame(404, $failedLog->getMetadata()['n8ndispatch']['httpStatusCode']);
    }

    public function testProductionStatusOnTransportException(): void
    {
        $pendingEvent = $this->buildPendingEvent(['text' => 'Hi {{foo}}', 'status' => 'production']);

        $this->mockIntegration(true, ['webhook_url' => 'https://n8n.example.test/webhook/dispatch']);
        $this->httpClient->method('request')->willThrowException(new \RuntimeException('Connection refused'));

        $this->subscriber->onSmsSend($pendingEvent);

        $failures = $pendingEvent->getFailures();
        $this->assertCount(1, $failures);
        /** @var LeadEventLog $failedLog */
        $failedLog = $failures->first();
        $this->assertSame('N8nDispatch: Connection refused', $failedLog->getFailedLog()->getReason());
    }

    public function testSuccessAttachesLogSendSmsIdToTheLogMetadataFromFlatBody(): void
    {
        $pendingEvent = $this->buildPendingEvent(['text' => 'Hi {{foo}}', 'status' => 'production']);

        $this->mockIntegration(true, ['webhook_url' => 'https://n8n.example.test/webhook/dispatch']);

        $response = $this->createMock(ResponseInterface::class);
        $response->method('getStatusCode')->willReturn(200);
        $response->method('getContent')->with(false)->willReturn('{"logSendSmsId":9001}');
        $this->httpClient->method('request')->willReturn($response);

        $this->subscriber->onSmsSend($pendingEvent);

        $successful = $pendingEvent->getSuccessful();
        $this->assertCount(1, $successful);
        /** @var LeadEventLog $passedLog */
        $passedLog = $successful->first();
        $metadata  = $passedLog->getMetadata();
        $this->assertSame(9001, $metadata['logSendSmsId']);
        $this->assertSame(['logSendSmsId' => 9001], $metadata['n8ndispatch']['response']);
    }

    public function testSuccessRegistersTheLogSendSmsIdForStatusTracking(): void
    {
        $pendingEvent = $this->buildPendingEvent(['text' => 'Hi {{foo}}', 'status' => 'production']);

        $this->mockIntegration(true, ['webhook_url' => 'https://n8n.example.test/webhook/dispatch']);

        $response = $this->createMock(ResponseInterface::class);
        $response->method('getStatusCode')->willReturn(200);
        $response->method('getContent')->with(false)->willReturn('{"logSendSmsId":9001}');
        $this->httpClient->method('request')->willReturn($response);

        $this->statusTracker->expects($this->once())
            ->method('register')
            ->with('sms', ['logSendSmsId' => 9001]);

        $this->subscriber->onSmsSend($pendingEvent);
    }

    public function testAFailedSmsDispatchIsNeverRegisteredForStatusTracking(): void
    {
        $pendingEvent = $this->buildPendingEvent(['text' => 'Hi {{foo}}', 'status' => 'production']);

        $this->mockIntegration(true, ['webhook_url' => 'https://n8n.example.test/webhook/dispatch']);

        $response = $this->createMock(ResponseInterface::class);
        $response->method('getStatusCode')->willReturn(500);
        $response->method('getContent')->with(false)->willReturn('{"logSendSmsId":9001}');
        $this->httpClient->method('request')->willReturn($response);

        $this->statusTracker->expects($this->never())->method('register');

        $this->subscriber->onSmsSend($pendingEvent);
    }

    public function testTemplateTextAndVariablesAreUsedInsteadOfTheEventsOwnProperties(): void
    {
        $template = new SmsTemplate();
        $template->setText('Hello {{foo}}');
        $template->setVariablesJson('{"foo":{"source":"static","value":"from-template"}}');

        $this->smsTemplateModel->method('getEntity')->with(7)->willReturn($template);

        $variableResolver = $this->createMock(VariableResolver::class);
        $variableResolver->expects($this->once())
            ->method('resolveAll')
            ->with(['foo' => ['source' => 'static', 'value' => 'from-template']])
            ->willReturn(['foo' => 'bar']);
        $subscriber = new SmsCampaignTriggerSubscriber(
            $this->integrationHelper,
            $this->httpClient,
            $this->logger,
            $variableResolver,
            $this->dncModel,
            $this->smsTemplateModel,
            new DispatchFailureReasons(new EnUsTranslator()),
        new NullSmsProviderGateway(),
        );

        // Leftover inline 'text' from before the template was picked must
        // be ignored once a template is set.
        $pendingEvent = $this->buildPendingEvent(['smsTemplate' => '7', 'text' => 'Old inline text', 'status' => 'test']);

        $subscriber->onSmsSend($pendingEvent);

        $successful = $pendingEvent->getSuccessful();
        $this->assertCount(1, $successful);
        /** @var LeadEventLog $passedLog */
        $passedLog = $successful->first();
        $this->assertSame('Hello bar', $passedLog->getMetadata()['n8ndispatch']['message']);
    }

    public function testNumericPlaceholdersAreResolvedAndSentAsAJsonObject(): void
    {
        // Templates now use positional placeholders. json_decode() turns the numeric keys of the saved mapping into
        // integers, so the resolver's map has integer keys: the message lookup by the matched "1" must still find them,
        // and the payload's variables must still be a JSON object ({"1": ...}), not a list.
        $template = new SmsTemplate();
        $template->setText('Hi {{1}}, class {{ 2 }}');
        $template->setVariablesJson('{"1":{"source":"static","value":"Maria"},"2":{"source":"static","value":"101"}}');

        $this->smsTemplateModel->method('getEntity')->with(7)->willReturn($template);

        $variableResolver = $this->createMock(VariableResolver::class);
        $variableResolver->expects($this->once())
            ->method('resolveAll')
            ->with([1 => ['source' => 'static', 'value' => 'Maria'], 2 => ['source' => 'static', 'value' => '101']])
            ->willReturn([1 => 'Maria', 2 => '101']);
        $subscriber = new SmsCampaignTriggerSubscriber(
            $this->integrationHelper,
            $this->httpClient,
            $this->logger,
            $variableResolver,
            $this->dncModel,
            $this->smsTemplateModel,
            new DispatchFailureReasons(new EnUsTranslator()),
        new NullSmsProviderGateway(),
        );

        $pendingEvent = $this->buildPendingEvent(['smsTemplate' => '7', 'status' => 'test']);

        $subscriber->onSmsSend($pendingEvent);

        /** @var LeadEventLog $passedLog */
        $passedLog = $pendingEvent->getSuccessful()->first();
        $payload   = $passedLog->getMetadata()['n8ndispatch'];

        $this->assertSame('Hi Maria, class 101', $payload['message']);
        $this->assertSame('{"1":"Maria","2":"101"}', json_encode($payload['variables']));
    }

    public function testMissingTemplateFailsAllWithoutDispatching(): void
    {
        $this->smsTemplateModel->method('getEntity')->with(7)->willReturn(null);
        $this->httpClient->expects($this->never())->method('request');

        $pendingEvent = $this->buildPendingEvent(['smsTemplate' => '7', 'status' => 'production']);

        $this->subscriber->onSmsSend($pendingEvent);

        $failures = $pendingEvent->getFailures();
        $this->assertCount(1, $failures);
        /** @var LeadEventLog $failedLog */
        $failedLog = $failures->first();
        $this->assertSame('N8nDispatch: SMS template #7 not found.', $failedLog->getFailedLog()->getReason());
    }

    public function testEventWithoutTemplateStillUsesItsOwnInlineText(): void
    {
        $this->smsTemplateModel->expects($this->never())->method('getEntity');

        $pendingEvent = $this->buildPendingEvent(['text' => 'Inline {{foo}}', 'status' => 'test']);

        $this->subscriber->onSmsSend($pendingEvent);

        /** @var LeadEventLog $passedLog */
        $passedLog = $pendingEvent->getSuccessful()->first();
        $this->assertSame('Inline bar', $passedLog->getMetadata()['n8ndispatch']['message']);
    }

    public function testSmsAsksForSeveralCustomObjectValuesToBeJoinedWithACommaOnTheSameLine(): void
    {
        // "<br>" only makes sense in Email HTML; in an SMS body it would
        // show up as literal text.
        $variableResolver = $this->createMock(VariableResolver::class);
        $variableResolver->expects($this->once())
            ->method('resolveAll')
            ->with($this->anything(), $this->anything(), $this->anything(), ', ')
            ->willReturn(['foo' => 'a, b']);
        $subscriber = new SmsCampaignTriggerSubscriber(
            $this->integrationHelper,
            $this->httpClient,
            $this->logger,
            $variableResolver,
            $this->dncModel,
            $this->smsTemplateModel,
            new DispatchFailureReasons(new EnUsTranslator()),
        new NullSmsProviderGateway(),
        );

        $pendingEvent = $this->buildPendingEvent(['text' => 'Hi {{foo}}', 'status' => 'test']);

        $subscriber->onSmsSend($pendingEvent);

        /** @var LeadEventLog $passedLog */
        $passedLog = $pendingEvent->getSuccessful()->first();
        $this->assertSame('Hi a, b', $passedLog->getMetadata()['n8ndispatch']['message']);
    }

    public function testTemplateLanguageIsPassedToTheResolverAndSentInThePayload(): void
    {
        $template = new SmsTemplate();
        $template->setText('Hello {{foo}}');
        $template->setVariablesJson('{}');
        $template->setLanguage('en');

        $this->smsTemplateModel->method('getEntity')->with(7)->willReturn($template);

        $variableResolver = $this->createMock(VariableResolver::class);
        $variableResolver->expects($this->once())
            ->method('resolveAll')
            ->with($this->anything(), $this->anything(), $this->anything(), $this->anything(), 'en')
            ->willReturn(['foo' => 'bar']);
        $subscriber = new SmsCampaignTriggerSubscriber(
            $this->integrationHelper,
            $this->httpClient,
            $this->logger,
            $variableResolver,
            $this->dncModel,
            $this->smsTemplateModel,
            new DispatchFailureReasons(new EnUsTranslator()),
        new NullSmsProviderGateway(),
        );

        $pendingEvent = $this->buildPendingEvent(['smsTemplate' => '7', 'status' => 'test']);
        $subscriber->onSmsSend($pendingEvent);

        /** @var LeadEventLog $passedLog */
        $passedLog = $pendingEvent->getSuccessful()->first();
        $this->assertSame('en', $passedLog->getMetadata()['n8ndispatch']['language']);
    }

    public function testTemplateWithoutAnExplicitLanguageDefaultsToPortuguese(): void
    {
        $this->assertSame('pt_BR', (new SmsTemplate())->getLanguage());
    }

    public function testInlineEventWithoutATemplateUsesPortuguese(): void
    {
        $pendingEvent = $this->buildPendingEvent(['text' => 'Hi {{foo}}', 'status' => 'test']);
        $this->subscriber->onSmsSend($pendingEvent);

        /** @var LeadEventLog $passedLog */
        $passedLog = $pendingEvent->getSuccessful()->first();
        $this->assertSame('pt_BR', $passedLog->getMetadata()['n8ndispatch']['language']);
    }

    public function testOnlyTheResponseIsKeptInTheHistoryWhetherItSucceedsOrFails(): void
    {
        foreach ([[200, true, '{"logSendSmsId":7,"extra":"kept"}', ['logSendSmsId' => 7, 'extra' => 'kept']], [500, false, '{"error":"boom"}', ['error' => 'boom']]] as [$status, $accepted, $raw, $expected]) {
            $this->setUp();
            $this->mockIntegration(true, ['webhook_url' => 'https://n8n.example.test/webhook/dispatch']);
            $response = $this->createMock(ResponseInterface::class);
            $response->method('getStatusCode')->willReturn($status);
            $response->method('getContent')->with(false)->willReturn($raw);
            $this->httpClient->method('request')->willReturn($response);

            $this->statusTracker->expects($this->once())->method('recordDispatch')->with(null, $accepted, $this->anything(), $expected);

            $this->subscriber->onSmsSend($this->buildPendingEvent(['text' => 'Hi {{foo}}', 'status' => 'production']));
        }
    }

    private function answering(int $status, string $body): void
    {
        $response = $this->createMock(ResponseInterface::class);
        $response->method('getStatusCode')->willReturn($status);
        $response->method('getContent')->willReturn($body);
        $this->httpClient->method('request')->willReturn($response);
        $this->mockIntegration(true, ['webhook_url' => 'https://n8n.example.test/webhook/dispatch']);
    }

    public function testHttp300IsAFailureNotAcceptedAndHttp299Passes(): void
    {
        $this->answering(300, '{"error":"moved"}');
        $refused = $this->buildPendingEvent(['text' => 't', 'status' => 'production']);
        $this->statusTracker->expects($this->once())->method('recordDispatch')->with($this->anything(), false);

        $this->subscriber->onSmsSend($refused);

        $this->assertCount(1, $refused->getFailures());
        $this->assertSame('N8nDispatch: moved', $refused->getFailures()->first()->getFailedLog()->getReason());
    }

    public function testHttp299IsAcceptedAndPasses(): void
    {
        $this->answering(299, '{"ok":true}');
        $event = $this->buildPendingEvent(['text' => 't', 'status' => 'production']);
        $this->statusTracker->expects($this->once())->method('recordDispatch')->with($this->anything(), true);

        $this->subscriber->onSmsSend($event);

        $this->assertCount(1, $event->getSuccessful());
    }

    public function testATransportFailureIsLoggedWithTheContactId(): void
    {
        $this->mockIntegration(true, ['webhook_url' => 'https://n8n.example.test/webhook/dispatch']);
        $this->httpClient->method('request')->willThrowException(new \RuntimeException('boom'));
        $event   = $this->buildPendingEvent(['text' => 't', 'status' => 'production']);
        $contact = $event->getPending()->first()->getLead();
        (new \ReflectionProperty($contact, 'id'))->setValue($contact, 42);
        $this->logger->expects($this->once())->method('error')->with('N8nDispatch: SMS dispatch failed for contact 42: boom');

        $this->subscriber->onSmsSend($event);

        $this->assertSame('N8nDispatch: boom', $event->getFailures()->first()->getFailedLog()->getReason());
    }

    /**
     * @dataProvider simulatedModes
     */
    #[\PHPUnit\Framework\Attributes\DataProvider('simulatedModes')]
    public function testATestOrPausedStepSaysSoInTheHistory(string $mode): void
    {
        $event = $this->buildPendingEvent(['text' => 't', 'status' => $mode]);
        $log   = $event->getPending()->first();
        (new \ReflectionProperty($log, 'id'))->setValue($log, 140);
        $this->statusTracker->expects($this->once())->method('recordSimulated')->with(140, $mode);

        $this->subscriber->onSmsSend($event);
    }

    /**
     * @return array<string, array{string}>
     */
    public static function simulatedModes(): array
    {
        return ['test' => ['test'], 'paused' => ['paused']];
    }

    public function testTheVariablesOfTheStepAreDecodedAndHandedToTheResolver(): void
    {
        $resolver = $this->createMock(VariableResolver::class);
        $resolver->expects($this->once())->method('resolveAll')
            ->with(['nome' => ['source' => 'contact', 'field' => 'firstname']], $this->anything(), $this->anything(), ', ', $this->anything())
            ->willReturn([]);
        $subscriber = new SmsCampaignTriggerSubscriber($this->integrationHelper, $this->httpClient, $this->logger, $resolver, $this->dncModel, $this->smsTemplateModel, new DispatchFailureReasons(new EnUsTranslator()), new NullSmsProviderGateway(), $this->statusTracker);

        $subscriber->onSmsSend($this->buildPendingEvent(['text' => 't', 'status' => 'test', 'variablesJson' => '{"nome":{"source":"contact","field":"firstname"}}']));
    }

    public function testNumbersStoredInTheStepAreSentAsText(): void
    {
        $event = $this->buildPendingEvent(['text' => 123, 'status' => 'test', 'variablesJson' => 5]);

        $this->subscriber->onSmsSend($event);

        $this->assertSame('123', $event->getSuccessful()->first()->getMetadata()['n8ndispatch']['message']);
    }
}
