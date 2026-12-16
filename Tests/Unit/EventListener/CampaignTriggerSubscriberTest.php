<?php

declare(strict_types=1);

namespace MauticPlugin\N8nDispatchBundle\Tests\Unit\EventListener;

use Doctrine\Common\Collections\ArrayCollection;
use Doctrine\ORM\EntityManagerInterface;
use Mautic\CampaignBundle\Entity\Campaign;
use Mautic\CoreBundle\Helper\CoreParametersHelper;
use Mautic\CampaignBundle\Entity\Event;
use Mautic\CampaignBundle\Entity\LeadEventLog;
use Mautic\CampaignBundle\Event\PendingEvent;
use Mautic\CampaignBundle\EventCollector\Accessor\Event\ActionAccessor;
use Mautic\EmailBundle\Entity\Copy;
use Mautic\EmailBundle\Entity\CopyRepository;
use Mautic\EmailBundle\Entity\Email;
use Mautic\EmailBundle\Entity\Stat;
use Mautic\EmailBundle\Helper\MailHashHelper;
use Mautic\EmailBundle\Model\EmailModel;
use Mautic\LeadBundle\Entity\DoNotContact;
use Mautic\LeadBundle\Entity\Lead;
use Mautic\LeadBundle\Model\DoNotContact as DncModel;
use Mautic\PluginBundle\Entity\Integration as IntegrationSettings;
use Mautic\PluginBundle\Helper\IntegrationHelper;
use MauticPlugin\N8nDispatchBundle\Entity\EmailVariables;
use MauticPlugin\N8nDispatchBundle\Entity\EmailVariablesRepository;
use MauticPlugin\N8nDispatchBundle\EventListener\CampaignTriggerSubscriber;
use MauticPlugin\N8nDispatchBundle\Integration\N8nDispatchIntegration;
use MauticPlugin\N8nDispatchBundle\Resolver\VariableResolver;
use MauticPlugin\N8nDispatchBundle\UnsubscribeVariable;
use MauticPlugin\N8nDispatchBundle\Service\DirectEmailDispatch;
use MauticPlugin\N8nDispatchBundle\Service\DirectEmailSender;
use MauticPlugin\N8nDispatchBundle\Service\DispatchFailureReasons;
use MauticPlugin\N8nDispatchBundle\Service\EmailDncGuard;
use MauticPlugin\N8nDispatchBundle\Service\StatusTracker;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\MockObject\MockObject;
use PHPUnit\Framework\TestCase;
use Psr\Log\LoggerInterface;
use Symfony\Contracts\HttpClient\HttpClientInterface;
use Symfony\Contracts\HttpClient\ResponseInterface;

#[Group('area:dispatch-email')]
#[Group('area:dispatch-sms')]
#[Group('area:dispatch-hsm')]
#[Group('risk:CRITICO')]
#[Group('risk:DADOS')]
class CampaignTriggerSubscriberTest extends TestCase
{
    private IntegrationHelper $integrationHelper;

    private HttpClientInterface $httpClient;

    private LoggerInterface $logger;

    private EmailModel $emailModel;

    private VariableResolver $variableResolver;

    private CopyRepository $copyRepository;

    private MailHashHelper $mailHashHelper;

    private EntityManagerInterface $entityManager;

    private DncModel $dncModel;

    private EmailVariablesRepository $emailVariablesRepository;

    private StatusTracker $statusTracker;

    private CampaignTriggerSubscriber $subscriber;

    protected function setUp(): void
    {
        $this->integrationHelper = $this->createMock(IntegrationHelper::class);
        $this->httpClient        = $this->createMock(HttpClientInterface::class);
        $this->logger            = $this->createMock(LoggerInterface::class);
        $this->emailModel        = $this->createMock(EmailModel::class);
        $this->variableResolver  = $this->createMock(VariableResolver::class);
        $this->copyRepository    = $this->createMock(CopyRepository::class);
        // MailHashHelper is final, so it can't be doubled — build a real
        // instance off a mocked CoreParametersHelper instead, giving a
        // deterministic, real hash_hmac() result tests can still assert on.
        $coreParametersHelper = $this->createMock(CoreParametersHelper::class);
        $coreParametersHelper->method('get')->with('secret_key')->willReturn('test-secret-key');
        $this->mailHashHelper = new MailHashHelper($coreParametersHelper);
        $this->entityManager  = $this->createMock(EntityManagerInterface::class);
        $this->dncModel       = $this->createMock(DncModel::class);
        // Default every test to "contactable" so the existing dispatch/
        // pass-path tests don't each have to configure this themselves —
        // tests specifically about the DNC gate override it.
        $this->dncModel->method('isContactable')->willReturn(DoNotContact::IS_CONTACTABLE);
        // Left unstubbed here deliberately: an unconfigured mock method
        // returns null by default, which is exactly "no Entity/
        // EmailVariables.php row yet" — the fallback path every existing
        // test below already relies on. A method() stub added here (even
        // with a matching ->with()) would win over a more specific one
        // added later inside an individual test, so the two tests
        // specifically about the new "Variables" tab source configure
        // their own ->method()->with()->willReturn() from scratch instead
        // of overriding a default.
        $this->emailVariablesRepository = $this->createMock(EmailVariablesRepository::class);

        $this->statusTracker = $this->createMock(StatusTracker::class);

        $this->subscriber = new CampaignTriggerSubscriber(
            $this->integrationHelper,
            $this->httpClient,
            $this->logger,
            $this->emailModel,
            $this->variableResolver,
            $this->mailHashHelper,
            $this->entityManager,
            new EmailDncGuard($this->dncModel, new DispatchFailureReasons(new EnUsTranslator())),
            $this->emailVariablesRepository,
            new DispatchFailureReasons(new EnUsTranslator()),
            $this->statusTracker,
        );

        $this->variableResolver->method('resolveAll')->willReturn(['foo' => 'bar']);
        // Every 'production' test fetches an Email and, through
        // saveTemplateCopy(), calls the CopyRepository — left unconfigured
        // by default (PHPUnit stubs return null for both methods), which
        // saveTemplateCopy() already treats as "couldn't snapshot, that's
        // fine". Tests specifically about the snapshot configure their own
        // expectations on $this->copyRepository.
        $this->emailModel->method('getCopyRepository')->willReturn($this->copyRepository);
        // Whenever saveTemplateCopy() did resolve a hash, buildUnsubscribeUrl()
        // calls getReference() to link the Stat to it. Left unconfigured here
        // deliberately — a stub added in setUp() would be matched ahead of a
        // more specific with()-constrained one added later in an individual
        // test (PHPUnit checks configured behaviors in registration order),
        // which would make that test's own assertion moot. Tests that reach
        // this call configure their own expectation instead.
        // Every 'production' test also goes through buildUnsubscribeUrl(),
        // which calls EmailModel::buildUrl() and casts the result to
        // string — so an unconfigured call (PHPUnit stubs return null)
        // degrades to '' rather than a TypeError, and tests that need a
        // specific URL can configure their own expectation without
        // fighting a blanket default registered here first.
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
    private function buildPendingEvent(array $properties): PendingEvent
    {
        $campaign = new Campaign();

        $event = new Event();
        $event->setType('n8ndispatch.email.send');
        $event->setCampaign($campaign);
        $event->setProperties($properties);

        $contact = new Lead();
        $contact->setEmail('contact@example.test');

        $log = new LeadEventLog();
        $log->setLead($contact);

        return new PendingEvent(new ActionAccessor([]), $event, new ArrayCollection([$log]));
    }

    public function testPausedStatusRecordsPayloadOnTimelineWithoutDispatching(): void
    {
        $pendingEvent = $this->buildPendingEvent(['email' => 1, 'status' => 'paused']);

        $this->httpClient->expects($this->never())->method('request');
        // Loaded in test/paused too, only to read its language.
        $this->emailModel->method('getEntity')->willReturn(null);

        $this->subscriber->onEmailSend($pendingEvent);

        $this->assertCount(0, $pendingEvent->getFailures());
        $successful = $pendingEvent->getSuccessful();
        $this->assertCount(1, $successful);

        /** @var LeadEventLog $passedLog */
        $passedLog = $successful->first();
        $this->assertSame('paused', $passedLog->getMetadata()['n8ndispatch']['status']);
    }

    public function testProductionStatusDispatchesAndIncludesStatusInPayload(): void
    {
        $pendingEvent = $this->buildPendingEvent(['email' => 1, 'status' => 'production']);

        $this->emailModel->method('getEntity')->with(1)->willReturn(new Email());
        $this->mockIntegration(true, ['webhook_url' => 'https://n8n.example.test/webhook/dispatch']);

        $response = $this->createMock(ResponseInterface::class);
        $response->method('getStatusCode')->willReturn(200);

        $this->httpClient->expects($this->once())
            ->method('request')
            ->with(
                'POST',
                'https://n8n.example.test/webhook/dispatch',
                $this->callback(function (array $options): bool {
                    $this->assertSame('production', $options['json']['status']);
                    $this->assertSame(1, $options['json']['mautic_template_id']);
                    $this->assertSame('contact@example.test', $options['json']['contact_email']);

                    return true;
                })
            )
            ->willReturn($response);

        $this->subscriber->onEmailSend($pendingEvent);

        $this->assertCount(1, $pendingEvent->getSuccessful());
        $this->assertCount(0, $pendingEvent->getFailures());
    }

    public function testProductionStatusFailsSayingTheStepHasNoEmailWhenNoneWasPicked(): void
    {
        $pendingEvent = $this->buildPendingEvent(['status' => 'production']);

        $this->emailModel->expects($this->never())->method('getEntity');
        $this->httpClient->expects($this->never())->method('request');

        $this->subscriber->onEmailSend($pendingEvent);

        $failures = $pendingEvent->getFailures();
        $this->assertCount(1, $failures);
        $this->assertSame('N8nDispatch: this step has no Email picked.', $failures->first()->getFailedLog()->getReason());
    }

    public function testProductionStatusFailsSayingWhichEmailWasDeleted(): void
    {
        $pendingEvent = $this->buildPendingEvent(['email' => 7, 'status' => 'production']);

        $this->emailModel->method('getEntity')->with(7)->willReturn(null);
        $this->httpClient->expects($this->never())->method('request');

        $this->subscriber->onEmailSend($pendingEvent);

        $failures = $pendingEvent->getFailures();
        $this->assertCount(1, $failures);
        $this->assertSame('N8nDispatch: Email #7 of this step was deleted.', $failures->first()->getFailedLog()->getReason());
    }

    public function testProductionStatusFailAllWhenIntegrationNotConfigured(): void
    {
        $pendingEvent = $this->buildPendingEvent(['email' => 1, 'status' => 'production']);

        $this->emailModel->method('getEntity')->with(1)->willReturn(new Email());
        $this->integrationHelper->method('getIntegrationObject')->willReturn(null);
        $this->httpClient->expects($this->never())->method('request');

        $this->subscriber->onEmailSend($pendingEvent);

        $failures = $pendingEvent->getFailures();
        $this->assertCount(1, $failures);
        $this->assertSame('N8nDispatch: the N8N Dispatch integration is not configured/enabled.', $failures->first()->getFailedLog()->getReason());
    }

    public function testProductionStatusFailAllWhenWebhookUrlIsMissing(): void
    {
        $pendingEvent = $this->buildPendingEvent(['email' => 1, 'status' => 'production']);

        $this->emailModel->method('getEntity')->with(1)->willReturn(new Email());
        $this->mockIntegration(true, ['webhook_url' => '']);
        $this->httpClient->expects($this->never())->method('request');

        $this->subscriber->onEmailSend($pendingEvent);

        $failures = $pendingEvent->getFailures();
        $this->assertCount(1, $failures);
        $this->assertSame('N8nDispatch: webhook_url is not configured.', $failures->first()->getFailedLog()->getReason());
    }

    public function testTheWebhookIsCalledWithTheActionAndTheTokenHeaders(): void
    {
        $pendingEvent = $this->buildPendingEvent(['email' => 1, 'status' => 'production']);

        $this->emailModel->method('getEntity')->with(1)->willReturn(new Email());
        $this->mockIntegration(true, ['webhook_url' => 'https://n8n.example.test/webhook/dispatch', 'webhook_token' => 'secret-token']);

        $response = $this->createMock(ResponseInterface::class);
        $response->method('getStatusCode')->willReturn(200);

        $this->httpClient->expects($this->once())
            ->method('request')
            ->with('POST', 'https://n8n.example.test/webhook/dispatch', $this->callback(function (array $options): bool {
                $this->assertSame('email.send', $options['headers']['X-N8n-Dispatch-Action']);
                $this->assertSame('secret-token', $options['headers']['X-N8n-Dispatch-Token']);
                $this->assertSame('application/json', $options['headers']['Content-Type']);

                return true;
            }))
            ->willReturn($response);

        $this->subscriber->onEmailSend($pendingEvent);
    }

    /**
     * The Email has a row in Entity/EmailVariables.php ("Variables" tab
     * saved at least once) — that source wins, even though this event's
     * own properties still carry a (now-stale) inline variablesJson.
     */
    public function testUsesTheEmailsOwnSavedVariablesOverTheEventsInlineOnes(): void
    {
        $pendingEvent = $this->buildPendingEvent([
            'email'         => 1,
            'status'        => 'production',
            'variablesJson' => '{"stale":{"source":"static","value":"from the old event field"}}',
        ]);

        $this->emailModel->method('getEntity')->with(1)->willReturn(new Email());
        $this->mockIntegration(true, ['webhook_url' => 'https://n8n.example.test/webhook/dispatch']);
        $this->emailVariablesRepository->method('getVariablesJsonForEmail')
            ->with(1)
            ->willReturn('{"fresh":{"source":"static","value":"from the Variables tab"}}');

        $this->variableResolver->expects($this->once())
            ->method('resolveAll')
            ->with(
                ['fresh' => ['source' => 'static', 'value' => 'from the Variables tab']],
                $this->anything(),
                $this->anything()
            )
            ->willReturn(['fresh' => 'from the Variables tab']);

        $response = $this->createMock(ResponseInterface::class);
        $response->method('getStatusCode')->willReturn(200);
        $this->httpClient->method('request')->willReturn($response);

        $this->subscriber->onEmailSend($pendingEvent);

        $this->assertCount(1, $pendingEvent->getSuccessful());
    }

    /**
     * No row yet for this Email (its "Variables" tab was never opened) —
     * falls back to the event's own inline properties.variablesJson, same
     * as before this source existed.
     */
    public function testFallsBackToTheEventsInlineVariablesWhenTheEmailHasNoSavedVariablesYet(): void
    {
        $pendingEvent = $this->buildPendingEvent([
            'email'         => 1,
            'status'        => 'production',
            'variablesJson' => '{"legacy":{"source":"static","value":"from the old event field"}}',
        ]);

        $this->emailModel->method('getEntity')->with(1)->willReturn(new Email());
        $this->mockIntegration(true, ['webhook_url' => 'https://n8n.example.test/webhook/dispatch']);
        $this->emailVariablesRepository->method('getVariablesJsonForEmail')->with(1)->willReturn(null);

        $this->variableResolver->expects($this->once())
            ->method('resolveAll')
            ->with(
                ['legacy' => ['source' => 'static', 'value' => 'from the old event field']],
                $this->anything(),
                $this->anything()
            )
            ->willReturn(['legacy' => 'from the old event field']);

        $response = $this->createMock(ResponseInterface::class);
        $response->method('getStatusCode')->willReturn(200);
        $this->httpClient->method('request')->willReturn($response);

        $this->subscriber->onEmailSend($pendingEvent);

        $this->assertCount(1, $pendingEvent->getSuccessful());
    }

    public function testProductionStatusPassesWithTheReasonWithoutDispatchingWhenContactIsOnTheEmailDncList(): void
    {
        $pendingEvent = $this->buildPendingEvent(['email' => 1, 'status' => 'production']);

        $this->emailModel->method('getEntity')->with(1)->willReturn(new Email());
        $this->mockIntegration(true, ['webhook_url' => 'https://n8n.example.test/webhook/dispatch']);

        $this->dncModel = $this->createMock(DncModel::class);
        $this->dncModel->method('isContactable')->with($this->anything(), 'email')->willReturn(DoNotContact::UNSUBSCRIBED);
        $this->subscriber = new CampaignTriggerSubscriber(
            $this->integrationHelper,
            $this->httpClient,
            $this->logger,
            $this->emailModel,
            $this->variableResolver,
            $this->mailHashHelper,
            $this->entityManager,
            new EmailDncGuard($this->dncModel, new DispatchFailureReasons(new EnUsTranslator())),
            $this->emailVariablesRepository,
            new DispatchFailureReasons(new EnUsTranslator()),
        );

        $this->httpClient->expects($this->never())->method('request');

        $this->subscriber->onEmailSend($pendingEvent);

        // Passed with the reason, not failed: a failed step is tried again by core every hour with no end.
        $this->assertCount(0, $pendingEvent->getFailures());
        $this->assertCount(1, $pendingEvent->getSuccessful());
        $log = $pendingEvent->getSuccessful()->first();
        $this->assertSame(1, $log->getMetadata()['failed']);
        $this->assertSame('N8nDispatch: contact is on the Do Not Contact list for email.', $log->getMetadata()['reason']);
    }

    public function testProductionStatusSavesAndAttachesATemplateCopySnapshot(): void
    {
        $pendingEvent = $this->buildPendingEvent(['email' => 1, 'status' => 'production']);

        $email = new Email();
        $email->setSubject('Welcome');
        $email->setCustomHtml('<html><body>Hi {{aluno_nome}}</body></html>');
        $this->emailModel->method('getEntity')->with(1)->willReturn($email);
        $this->mockIntegration(true, ['webhook_url' => 'https://n8n.example.test/webhook/dispatch']);

        $expectedHash = md5('Welcome<html><body>Hi {{aluno_nome}}</body></html>');

        $this->copyRepository->expects($this->once())->method('findByHash')->with($expectedHash)->willReturn(null);
        $this->copyRepository->expects($this->once())->method('saveCopy')
            ->with($expectedHash, 'Welcome', '<html><body>Hi {{aluno_nome}}</body></html>', '')
            ->willReturn(true);
        $this->entityManager->method('getReference')->willReturn(new Copy());

        $response = $this->createMock(ResponseInterface::class);
        $response->method('getStatusCode')->willReturn(200);
        $this->httpClient->method('request')->willReturn($response);

        $this->subscriber->onEmailSend($pendingEvent);

        /** @var LeadEventLog $passedLog */
        $passedLog = $pendingEvent->getSuccessful()->first();
        $this->assertSame($expectedHash, $passedLog->getMetadata()['n8ndispatch']['templateCopyHash']);
    }

    public function testProductionStatusReusesAnExistingTemplateCopyInsteadOfSavingAgain(): void
    {
        $pendingEvent = $this->buildPendingEvent(['email' => 1, 'status' => 'production']);

        $this->emailModel->method('getEntity')->with(1)->willReturn(new Email());
        $this->mockIntegration(true, ['webhook_url' => 'https://n8n.example.test/webhook/dispatch']);

        $this->copyRepository->method('findByHash')->willReturn(new Copy());
        $this->copyRepository->expects($this->never())->method('saveCopy');
        $this->entityManager->method('getReference')->willReturn(new Copy());

        $response = $this->createMock(ResponseInterface::class);
        $response->method('getStatusCode')->willReturn(200);
        $this->httpClient->method('request')->willReturn($response);

        $this->subscriber->onEmailSend($pendingEvent);

        /** @var LeadEventLog $passedLog */
        $passedLog = $pendingEvent->getSuccessful()->first();
        $this->assertArrayHasKey('templateCopyHash', $passedLog->getMetadata()['n8ndispatch']);
    }

    public function testProductionStatusCreatesAStatAndIncludesTheUnsubscribeUrlInVariables(): void
    {
        $pendingEvent = $this->buildPendingEvent(['email' => 1, 'status' => 'production']);

        $email = new Email();
        $this->emailModel->method('getEntity')->with(1)->willReturn($email);
        $this->mockIntegration(true, ['webhook_url' => 'https://n8n.example.test/webhook/dispatch']);

        $this->emailModel->expects($this->once())->method('saveEmailStat')
            ->with($this->callback(function (Stat $stat) use ($email): bool {
                $this->assertSame($email, $stat->getEmail());
                $this->assertSame('contact@example.test', $stat->getEmailAddress());
                $this->assertNotEmpty($stat->getTrackingHash());
                // The Mirror ignores Stats of this source: an n8n send is not its to register.
                $this->assertSame('n8n-dispatch', $stat->getSource());

                return true;
            }));

        $this->emailModel->expects($this->once())->method('buildUrl')
            ->with('mautic_email_unsubscribe', $this->callback(function (array $params) {
                $this->assertSame('contact@example.test', $params['urlEmail']);
                $this->assertSame($this->mailHashHelper->getEmailHash('contact@example.test'), $params['secretHash']);
                $this->assertNotEmpty($params['idHash']);

                return true;
            }))
            ->willReturn('https://mautic.example.test/email/unsubscribe/xyz');

        $response = $this->createMock(ResponseInterface::class);
        $response->method('getStatusCode')->willReturn(200);

        $this->httpClient->expects($this->once())
            ->method('request')
            ->with(
                $this->anything(),
                $this->anything(),
                $this->callback(function (array $options): bool {
                    $this->assertSame(
                        'https://mautic.example.test/email/unsubscribe/xyz',
                        $options['json']['variables'][UnsubscribeVariable::KEY]
                    );

                    return true;
                })
            )
            ->willReturn($response);

        $this->subscriber->onEmailSend($pendingEvent);

        $this->assertCount(1, $pendingEvent->getSuccessful());
    }

    public function testProductionStatusLinksTheCreatedStatToTheTemplateCopySoTheNativeViewLinkWorks(): void
    {
        $pendingEvent = $this->buildPendingEvent(['email' => 1, 'status' => 'production']);

        $email = new Email();
        $email->setSubject('Welcome');
        $email->setCustomHtml('<html><body>Hi</body></html>');
        $this->emailModel->method('getEntity')->with(1)->willReturn($email);
        $this->mockIntegration(true, ['webhook_url' => 'https://n8n.example.test/webhook/dispatch']);

        $expectedHash = md5('Welcome<html><body>Hi</body></html>');
        $this->copyRepository->method('findByHash')->with($expectedHash)->willReturn(null);
        $this->copyRepository->method('saveCopy')->willReturn(true);

        $copyReference = new Copy();
        $this->entityManager->expects($this->once())->method('getReference')
            ->with(Copy::class, $expectedHash)
            ->willReturn($copyReference);

        $this->emailModel->expects($this->once())->method('saveEmailStat')
            ->with($this->callback(function (Stat $stat) use ($copyReference): bool {
                $this->assertSame($copyReference, $stat->getStoredCopy());

                return true;
            }));

        $response = $this->createMock(ResponseInterface::class);
        $response->method('getStatusCode')->willReturn(200);
        $this->httpClient->method('request')->willReturn($response);

        $this->subscriber->onEmailSend($pendingEvent);

        $this->assertCount(1, $pendingEvent->getSuccessful());
    }

    public function testTestStatusRecordsPayloadOnTimelineWithoutDispatching(): void
    {
        $pendingEvent = $this->buildPendingEvent(['email' => 1, 'status' => 'test']);

        $this->httpClient->expects($this->never())->method('request');
        // Loaded in test/paused too, only to read its language.
        $this->emailModel->method('getEntity')->willReturn(null);

        $this->subscriber->onEmailSend($pendingEvent);

        $successful = $pendingEvent->getSuccessful();
        $this->assertCount(1, $successful);
        $this->assertCount(0, $pendingEvent->getFailures());

        /** @var LeadEventLog $passedLog */
        $passedLog = $successful->first();
        $this->assertSame(
            [
                'mautic_template_id'             => 1,
                'contact_id'                     => 0,
                'contact_email'                  => 'contact@example.test',
                'contact_phone'                  => null,
                'contact_name'                   => '',
                'contact_inst_id_lyceum'         => '',
                'contact_inst_id_company'        => '',
                'contact_inst_alias'             => '',
                'status'                         => 'test',
                'language'                         => 'pt_BR',
                'variables'                      => [
                    'foo'                     => 'bar',
                    UnsubscribeVariable::KEY => '(not generated — no real dispatch)',
                ],
            ],
            $passedLog->getMetadata()['n8ndispatch']
        );
    }

    public function testMissingStatusDefaultsToTestAndRecordsTimelineWithoutDispatching(): void
    {
        $pendingEvent = $this->buildPendingEvent(['email' => 1]);

        $this->httpClient->expects($this->never())->method('request');
        // Loaded in test/paused too, only to read its language.
        $this->emailModel->method('getEntity')->willReturn(null);

        $this->subscriber->onEmailSend($pendingEvent);

        $successful = $pendingEvent->getSuccessful();
        $this->assertCount(1, $successful);
        /** @var LeadEventLog $passedLog */
        $passedLog = $successful->first();
        $this->assertSame('test', $passedLog->getMetadata()['n8ndispatch']['status']);
    }

    public function testSuccessAttachesLogSendEmailIdToTheLogMetadataFromFlatBody(): void
    {
        $pendingEvent = $this->buildPendingEvent(['email' => 1, 'status' => 'production']);

        $this->emailModel->method('getEntity')->with(1)->willReturn(new Email());
        $this->mockIntegration(true, ['webhook_url' => 'https://n8n.example.test/webhook/dispatch']);

        $response = $this->createMock(ResponseInterface::class);
        $response->method('getStatusCode')->willReturn(200);
        $response->method('getContent')->with(false)->willReturn('{"logSendEmailId":6334025}');
        $this->httpClient->method('request')->willReturn($response);

        $this->subscriber->onEmailSend($pendingEvent);

        $successful = $pendingEvent->getSuccessful();
        $this->assertCount(1, $successful);
        /** @var LeadEventLog $passedLog */
        $passedLog = $successful->first();
        $metadata  = $passedLog->getMetadata();
        $this->assertSame(6334025, $metadata['logSendEmailId']);
        $this->assertSame('production', $metadata['n8ndispatch']['status']);
        $this->assertSame(['logSendEmailId' => 6334025], $metadata['n8ndispatch']['response']);
    }

    public function testSuccessRegistersTheLogSendEmailIdForStatusTracking(): void
    {
        $pendingEvent = $this->buildPendingEvent(['email' => 1, 'status' => 'production']);

        $this->emailModel->method('getEntity')->with(1)->willReturn(new Email());
        $this->mockIntegration(true, ['webhook_url' => 'https://n8n.example.test/webhook/dispatch']);

        $response = $this->createMock(ResponseInterface::class);
        $response->method('getStatusCode')->willReturn(200);
        $response->method('getContent')->with(false)->willReturn('{"body":{"logSendEmailId":6334029},"statusCode":200}');
        $this->httpClient->method('request')->willReturn($response);

        $this->statusTracker->expects($this->once())
            ->method('register')
            ->with('email', ['logSendEmailId' => 6334029]);

        $this->subscriber->onEmailSend($pendingEvent);
    }

    public function testNothingIsRegisteredForStatusTrackingWithoutAnId(): void
    {
        $pendingEvent = $this->buildPendingEvent(['email' => 1, 'status' => 'production']);

        $this->emailModel->method('getEntity')->with(1)->willReturn(new Email());
        $this->mockIntegration(true, ['webhook_url' => 'https://n8n.example.test/webhook/dispatch']);

        $response = $this->createMock(ResponseInterface::class);
        $response->method('getStatusCode')->willReturn(200);
        $response->method('getContent')->with(false)->willReturn('not valid json');
        $this->httpClient->method('request')->willReturn($response);

        $this->statusTracker->expects($this->never())->method('register');

        $this->subscriber->onEmailSend($pendingEvent);
    }

    public function testAFailedDispatchIsNeverRegisteredForStatusTracking(): void
    {
        $pendingEvent = $this->buildPendingEvent(['email' => 1, 'status' => 'production']);

        $this->emailModel->method('getEntity')->with(1)->willReturn(new Email());
        $this->mockIntegration(true, ['webhook_url' => 'https://n8n.example.test/webhook/dispatch']);

        $response = $this->createMock(ResponseInterface::class);
        $response->method('getStatusCode')->willReturn(500);
        $response->method('getContent')->with(false)->willReturn('{"logSendEmailId":1}');
        $this->httpClient->method('request')->willReturn($response);

        $this->statusTracker->expects($this->never())->method('register');

        $this->subscriber->onEmailSend($pendingEvent);
    }

    public function testSuccessAttachesLogSendEmailIdToTheLogMetadataFromNestedBody(): void
    {
        // The real shape n8n's "Respond to Webhook" sends today — it
        // forwards the Mirror HTTP node's raw output as-is, which nests
        // the actual payload one level under 'body'.
        $pendingEvent = $this->buildPendingEvent(['email' => 1, 'status' => 'production']);

        $this->emailModel->method('getEntity')->with(1)->willReturn(new Email());
        $this->mockIntegration(true, ['webhook_url' => 'https://n8n.example.test/webhook/dispatch']);

        $response = $this->createMock(ResponseInterface::class);
        $response->method('getStatusCode')->willReturn(200);
        $response->method('getContent')->with(false)->willReturn(
            '{"body":{"logSendEmailId":6334029},"statusCode":200,"statusMessage":"OK"}'
        );
        $this->httpClient->method('request')->willReturn($response);

        $this->subscriber->onEmailSend($pendingEvent);

        $successful = $pendingEvent->getSuccessful();
        $this->assertCount(1, $successful);
        /** @var LeadEventLog $passedLog */
        $passedLog = $successful->first();
        $metadata  = $passedLog->getMetadata();
        $this->assertSame(6334029, $metadata['logSendEmailId']);
        $this->assertSame('production', $metadata['n8ndispatch']['status']);
        // The full raw response is kept as-is, nested 'body' included — the
        // Timeline card dumps it verbatim, it doesn't re-shape it.
        $this->assertSame(
            ['body' => ['logSendEmailId' => 6334029], 'statusCode' => 200, 'statusMessage' => 'OK'],
            $metadata['n8ndispatch']['response']
        );
    }

    public function testSuccessWithoutLogSendEmailIdInBodyStillPasses(): void
    {
        $pendingEvent = $this->buildPendingEvent(['email' => 1, 'status' => 'production']);

        $this->emailModel->method('getEntity')->with(1)->willReturn(new Email());
        $this->mockIntegration(true, ['webhook_url' => 'https://n8n.example.test/webhook/dispatch']);

        $response = $this->createMock(ResponseInterface::class);
        $response->method('getStatusCode')->willReturn(200);
        $response->method('getContent')->with(false)->willReturn('not valid json');
        $this->httpClient->method('request')->willReturn($response);

        $this->subscriber->onEmailSend($pendingEvent);

        $successful = $pendingEvent->getSuccessful();
        $this->assertCount(1, $successful);
        /** @var LeadEventLog $passedLog */
        $passedLog = $successful->first();
        $this->assertArrayNotHasKey('logSendEmailId', $passedLog->getMetadata());
        // Falls back to the raw string when the response isn't valid JSON,
        // so the Timeline card still has something to show.
        $this->assertSame('not valid json', $passedLog->getMetadata()['n8ndispatch']['response']);
    }

    public function testFailureReasonUsesTheErrorMessageFromTheResponseBody(): void
    {
        $pendingEvent = $this->buildPendingEvent(['email' => 1, 'status' => 'production']);

        $this->emailModel->method('getEntity')->with(1)->willReturn(new Email());
        $this->mockIntegration(true, ['webhook_url' => 'https://n8n.example.test/webhook/dispatch']);

        $response = $this->createMock(ResponseInterface::class);
        $response->method('getStatusCode')->willReturn(404);
        $response->method('getContent')->with(false)->willReturn(
            '{"statusCode":404,"statusMessage":"Not Found","error":"code 404, Entity not found - contact"}'
        );
        $this->httpClient->method('request')->willReturn($response);

        $this->subscriber->onEmailSend($pendingEvent);

        $failures = $pendingEvent->getFailures();
        $this->assertCount(1, $failures);
        /** @var LeadEventLog $failedLog */
        $failedLog = $failures->first();
        $this->assertSame(
            'N8nDispatch: code 404, Entity not found - contact',
            $failedLog->getFailedLog()->getReason()
        );
    }

    public function testFailureReasonFallsBackToHttpCodeWhenResponseBodyHasNoErrorField(): void
    {
        $pendingEvent = $this->buildPendingEvent(['email' => 1, 'status' => 'production']);

        $this->emailModel->method('getEntity')->with(1)->willReturn(new Email());
        $this->mockIntegration(true, ['webhook_url' => 'https://n8n.example.test/webhook/dispatch']);

        $response = $this->createMock(ResponseInterface::class);
        $response->method('getStatusCode')->willReturn(500);
        $response->method('getContent')->with(false)->willReturn('not valid json');
        $this->httpClient->method('request')->willReturn($response);

        $this->subscriber->onEmailSend($pendingEvent);

        $failures = $pendingEvent->getFailures();
        $this->assertCount(1, $failures);
        /** @var LeadEventLog $failedLog */
        $failedLog = $failures->first();
        $this->assertSame(
            'N8nDispatch: webhook returned HTTP 500.',
            $failedLog->getFailedLog()->getReason()
        );
    }

    public function testFailedDispatchStillRecordsTheFullResponseOnTheTimeline(): void
    {
        $pendingEvent = $this->buildPendingEvent(['email' => 1, 'status' => 'production']);

        $this->emailModel->method('getEntity')->with(1)->willReturn(new Email());
        $this->mockIntegration(true, ['webhook_url' => 'https://n8n.example.test/webhook/dispatch']);

        $response = $this->createMock(ResponseInterface::class);
        $response->method('getStatusCode')->willReturn(404);
        $response->method('getContent')->with(false)->willReturn(
            '{"statusCode":404,"statusMessage":"Not Found","error":"code 404, Entity not found - contact"}'
        );
        $this->httpClient->method('request')->willReturn($response);

        // A failed dispatch still creates a Stat — core's Timeline has its
        // own native "Email failed" state (Stat::isFailed()), distinct
        // from "Email sent", so the contact's history shows the truth
        // instead of staying blank for an attempt that did happen.
        $this->emailModel->expects($this->once())->method('saveEmailStat')
            ->with($this->callback(function (Stat $stat): bool {
                $this->assertTrue($stat->isFailed());

                return true;
            }));

        $this->subscriber->onEmailSend($pendingEvent);

        $failures = $pendingEvent->getFailures();
        $this->assertCount(1, $failures);
        /** @var LeadEventLog $failedLog */
        $failedLog = $failures->first();
        $metadata  = $failedLog->getMetadata();

        // Not just present — the Body/Response JSON block dumps this as-is.
        $this->assertSame(404, $metadata['n8ndispatch']['response']['statusCode']);
        $this->assertSame('Not Found', $metadata['n8ndispatch']['response']['statusMessage']);
        // The Timeline card's outcome badge keys off this instead — the
        // real HTTP transport status, not the response body's own nested
        // field (see testHttpStatusCodeDrivesTheOutcomeBadgeEvenWhenTheResponseBodyDisagrees).
        $this->assertSame(404, $metadata['n8ndispatch']['httpStatusCode']);
        // PendingEvent::fail()'s own array_merge() must not have clobbered it.
        $this->assertSame(1, $metadata['failed']);
    }

    public function testHttpStatusCodeDrivesTheOutcomeBadgeEvenWhenTheResponseBodyDisagrees(): void
    {
        $pendingEvent = $this->buildPendingEvent(['email' => 1, 'status' => 'production']);

        $this->emailModel->method('getEntity')->with(1)->willReturn(new Email());
        $this->mockIntegration(true, ['webhook_url' => 'https://n8n.example.test/webhook/dispatch']);

        // Real transport status is 2xx (this listener's own pass/fail
        // decision treats this as a success), but the mocked response
        // body's own nested 'statusCode' field is stale/out of sync — a
        // real scenario hit live: an n8n test workflow had its outer HTTP
        // status updated to 2xx without updating the mocked body to match.
        $response = $this->createMock(ResponseInterface::class);
        $response->method('getStatusCode')->willReturn(200);
        $response->method('getContent')->with(false)->willReturn(
            '{"statusCode":404,"statusMessage":"Not Found"}'
        );
        $this->httpClient->method('request')->willReturn($response);

        $this->subscriber->onEmailSend($pendingEvent);

        $this->assertCount(1, $pendingEvent->getSuccessful());
        /** @var LeadEventLog $passedLog */
        $passedLog = $pendingEvent->getSuccessful()->first();
        $metadata  = $passedLog->getMetadata();

        // The outcome badge's field reflects reality (a pass) ...
        $this->assertSame(200, $metadata['n8ndispatch']['httpStatusCode']);
        // ... even though the raw response dump still shows the
        // disagreeing body field, unmodified, for debugging.
        $this->assertSame(404, $metadata['n8ndispatch']['response']['statusCode']);
    }

    public function testFailedDispatchStillSendsAnUnsubscribeUrlAndPersistsAMatchingFailedStat(): void
    {
        $pendingEvent = $this->buildPendingEvent(['email' => 1, 'status' => 'production']);

        $this->emailModel->method('getEntity')->with(1)->willReturn(new Email());
        $this->mockIntegration(true, ['webhook_url' => 'https://n8n.example.test/webhook/dispatch']);

        // buildUrl() only generates a route string — it never touches the
        // database — so the unsubscribe URL still goes out in the payload
        // even for a dispatch that turns out to fail, same as a successful
        // one. The idHash it's built from is the same one the resulting
        // (failed) Stat gets persisted with below.
        $capturedIdHash = null;
        $this->emailModel->expects($this->once())->method('buildUrl')
            ->with('mautic_email_unsubscribe', $this->callback(function (array $params) use (&$capturedIdHash) {
                $capturedIdHash = $params['idHash'];

                return true;
            }))
            ->willReturn('https://mautic.example.test/email/unsubscribe/xyz');

        $this->emailModel->expects($this->once())->method('saveEmailStat')
            ->with($this->callback(function (Stat $stat) use (&$capturedIdHash): bool {
                $this->assertTrue($stat->isFailed());
                $this->assertSame($capturedIdHash, $stat->getTrackingHash());

                return true;
            }));

        $response = $this->createMock(ResponseInterface::class);
        $response->method('getStatusCode')->willReturn(500);
        $response->method('getContent')->with(false)->willReturn('not valid json');

        $this->httpClient->expects($this->once())
            ->method('request')
            ->with(
                $this->anything(),
                $this->anything(),
                $this->callback(function (array $options): bool {
                    $this->assertSame(
                        'https://mautic.example.test/email/unsubscribe/xyz',
                        $options['json']['variables'][UnsubscribeVariable::KEY]
                    );

                    return true;
                })
            )
            ->willReturn($response);

        $this->subscriber->onEmailSend($pendingEvent);

        $this->assertCount(1, $pendingEvent->getFailures());
    }

    public function testEmailLanguageIsSentInThePayloadEvenInTestStatus(): void
    {
        $email = new Email();
        $email->setLanguage('en');
        $this->emailModel->method('getEntity')->with(1)->willReturn($email);

        $pendingEvent = $this->buildPendingEvent(['email' => 1, 'status' => 'test']);
        $this->subscriber->onEmailSend($pendingEvent);

        /** @var LeadEventLog $passedLog */
        $passedLog = $pendingEvent->getSuccessful()->first();
        $this->assertSame('en', $passedLog->getMetadata()['n8ndispatch']['language']);
    }

    public function testOnlyTheResponseIsKeptInTheHistoryWhenTheDispatchSucceeds(): void
    {
        $this->mockIntegration(true, ['webhook_url' => 'https://n8n.example.test/webhook/dispatch']);
        $this->emailModel->method('getEntity')->with(1)->willReturn(new Email());
        $response = $this->createMock(ResponseInterface::class);
        $response->method('getStatusCode')->willReturn(200);
        $response->method('getContent')->with(false)->willReturn('{"body":{"logSendEmailId":6334029},"statusCode":200}');
        $this->httpClient->method('request')->willReturn($response);

        $this->statusTracker->expects($this->once())->method('recordDispatch')
            ->with(null, true, ['logSendEmailId' => 6334029], ['body' => ['logSendEmailId' => 6334029], 'statusCode' => 200]);

        $this->subscriber->onEmailSend($this->buildPendingEvent(['email' => 1, 'status' => 'production']));
    }

    public function testOnlyTheResponseIsKeptInTheHistoryWhenTheDispatchFails(): void
    {
        $this->mockIntegration(true, ['webhook_url' => 'https://n8n.example.test/webhook/dispatch']);
        $this->emailModel->method('getEntity')->with(1)->willReturn(new Email());
        $response = $this->createMock(ResponseInterface::class);
        $response->method('getStatusCode')->willReturn(500);
        $response->method('getContent')->with(false)->willReturn('{"error":"boom","headers":{"x":"y"}}');
        $this->httpClient->method('request')->willReturn($response);

        $this->statusTracker->expects($this->once())->method('recordDispatch')
            ->with(null, false, $this->anything(), ['error' => 'boom', 'headers' => ['x' => 'y']]);

        $this->subscriber->onEmailSend($this->buildPendingEvent(['email' => 1, 'status' => 'production']));
    }

    public function testAResponseThatIsNotJsonIsKeptAsTextAndAnEmptyOneAsNothing(): void
    {
        foreach ([['upstream timeout', 'upstream timeout'], ['  ', null]] as [$raw, $expected]) {
            $this->setUp();
            $this->mockIntegration(true, ['webhook_url' => 'https://n8n.example.test/webhook/dispatch']);
            $this->emailModel->method('getEntity')->with(1)->willReturn(new Email());
            $response = $this->createMock(ResponseInterface::class);
            $response->method('getStatusCode')->willReturn(502);
            $response->method('getContent')->with(false)->willReturn($raw);
            $this->httpClient->method('request')->willReturn($response);

            $this->statusTracker->expects($this->once())->method('recordDispatch')->with(null, false, $this->anything(), $expected);

            $this->subscriber->onEmailSend($this->buildPendingEvent(['email' => 1, 'status' => 'production']));
        }
    }

    private function answering(int $status): void
    {
        $response = $this->createMock(ResponseInterface::class);
        $response->method('getStatusCode')->willReturn($status);
        $response->method('getContent')->willReturn('{"error":"x"}');
        $this->httpClient->method('request')->willReturn($response);
        $this->mockIntegration(true, ['webhook_url' => 'https://n8n.example.test/webhook/dispatch']);
        $this->emailModel->method('getEntity')->willReturn(new Email());
    }

    public function testTheStatIsMadeForTheContactWithAHashWithoutDotsAndTheMomentOfTheSend(): void
    {
        $this->answering(200);
        $event   = $this->buildPendingEvent(['email' => 1, 'status' => 'production']);
        $contact = $event->getPending()->first()->getLead();
        $before  = new \DateTime('-2 seconds');
        $stat    = null;
        $this->emailModel->expects($this->once())->method('saveEmailStat')->willReturnCallback(function (Stat $saved) use (&$stat): void {
            $stat = $saved;
        });

        $this->subscriber->onEmailSend($event);

        $this->assertSame($contact, $stat->getLead());
        $this->assertSame('contact@example.test', $stat->getEmailAddress());
        $this->assertFalse($stat->isFailed());
        $this->assertStringNotContainsString('.', $stat->getTrackingHash());
        $this->assertGreaterThanOrEqual($before->getTimestamp(), $stat->getDateSent()->getTimestamp());
        $this->assertLessThanOrEqual(time() + 1, $stat->getDateSent()->getTimestamp());
    }

    public function testHttp300IsAFailedStatAndNotAccepted(): void
    {
        $this->answering(300);
        $refused = $this->buildPendingEvent(['email' => 1, 'status' => 'production']);
        $stats   = [];
        $this->emailModel->method('saveEmailStat')->willReturnCallback(function (Stat $stat) use (&$stats): void {
            $stats[] = $stat;
        });
        $this->statusTracker->expects($this->once())->method('recordDispatch')->with($this->anything(), false);

        $this->subscriber->onEmailSend($refused);

        $this->assertCount(1, $refused->getFailures());
        $this->assertTrue($stats[0]->isFailed());
    }

    public function testHttp299PassesAndIsAccepted(): void
    {
        $this->answering(299);
        $event = $this->buildPendingEvent(['email' => 1, 'status' => 'production']);
        $this->statusTracker->expects($this->once())->method('recordDispatch')->with($this->anything(), true);

        $this->subscriber->onEmailSend($event);

        $this->assertCount(1, $event->getSuccessful());
    }

    /**
     * @dataProvider simulatedModes
     */
    #[\PHPUnit\Framework\Attributes\DataProvider('simulatedModes')]
    public function testATestOrPausedStepSaysSoInTheHistory(string $mode): void
    {
        $event = $this->buildPendingEvent(['email' => 1, 'status' => $mode]);
        $log   = $event->getPending()->first();
        (new \ReflectionProperty($log, 'id'))->setValue($log, 140);
        $this->emailModel->method('getEntity')->willReturn(new Email());
        $this->statusTracker->expects($this->once())->method('recordSimulated')->with(140, $mode);

        $this->subscriber->onEmailSend($event);
    }

    /**
     * @return array<string, array{string}>
     */
    public static function simulatedModes(): array
    {
        return ['test' => ['test'], 'paused' => ['paused']];
    }

    /**
     * @dataProvider simulatedModes
     */
    #[\PHPUnit\Framework\Attributes\DataProvider('simulatedModes')]
    public function testATestOrPausedStepPassesWithoutAStatusTracker(string $mode): void
    {
        $subscriber = new CampaignTriggerSubscriber(
            $this->integrationHelper,
            $this->httpClient,
            $this->logger,
            $this->emailModel,
            $this->variableResolver,
            $this->mailHashHelper,
            $this->entityManager,
            new EmailDncGuard($this->dncModel, new DispatchFailureReasons(new EnUsTranslator())),
            $this->emailVariablesRepository,
            new DispatchFailureReasons(new EnUsTranslator()),
        );
        $event = $this->buildPendingEvent(['email' => 1, 'status' => $mode]);
        $this->emailModel->method('getEntity')->willReturn(new Email());

        $subscriber->onEmailSend($event);

        $this->assertCount(1, $event->getSuccessful());
        $this->assertCount(0, $event->getFailures());
    }

    public function testAContactWithoutAnEmailAddressIsStillDispatched(): void
    {
        $event = $this->buildPendingEvent(['email' => 1, 'status' => 'production']);
        $event->getPending()->first()->setLead(new Lead());
        $this->emailModel->method('getEntity')->willReturn(new Email());
        $this->mockIntegration(true, ['webhook_url' => 'https://n8n.example.test/webhook/dispatch']);
        $response = $this->createMock(ResponseInterface::class);
        $response->method('getStatusCode')->willReturn(200);
        $this->httpClient->expects($this->once())->method('request')->willReturn($response);

        $this->subscriber->onEmailSend($event);

        $this->assertCount(1, $event->getSuccessful());
    }

    public function testAnEmailWithoutSubjectOrHtmlIsSnapshottedAsEmptyTexts(): void
    {
        $event = $this->buildPendingEvent(['email' => 1, 'status' => 'production']);
        $this->emailModel->method('getEntity')->willReturn(new Email());
        $this->mockIntegration(true, ['webhook_url' => 'https://n8n.example.test/webhook/dispatch']);
        $response = $this->createMock(ResponseInterface::class);
        $response->method('getStatusCode')->willReturn(200);
        $this->httpClient->method('request')->willReturn($response);
        $this->copyRepository->method('findByHash')->willReturn(null);
        $this->copyRepository->expects($this->once())->method('saveCopy')->with(md5(''), $this->identicalTo(''), $this->identicalTo(''), $this->identicalTo(''))->willReturn(true);
        $this->entityManager->method('getReference')->willReturn(new Copy());

        $this->subscriber->onEmailSend($event);
    }

    /**
     * The subscriber with Mautic's mailer as a way out: the real guard and the real direct dispatcher around the given mocks.
     */
    private function subscriberWith(DncModel $dnc, DirectEmailSender $sender): CampaignTriggerSubscriber
    {
        $reasons = new DispatchFailureReasons(new EnUsTranslator());
        $guard   = new EmailDncGuard($dnc, $reasons);

        return new CampaignTriggerSubscriber(
            $this->integrationHelper,
            $this->httpClient,
            $this->logger,
            $this->emailModel,
            $this->variableResolver,
            $this->mailHashHelper,
            $this->entityManager,
            $guard,
            $this->emailVariablesRepository,
            $reasons,
            $this->statusTracker,
            new DirectEmailDispatch($sender, $this->variableResolver, $reasons, $guard),
        );
    }

    /**
     * @param array{outcome?: string, reason?: ?string, statId?: ?int} $answer
     */
    private function directSubscriber(array $answer = ['outcome' => 'sent', 'reason' => null, 'statId' => 4321], bool $on = true): array
    {
        $sender = $this->createMock(DirectEmailSender::class);
        $this->emailVariablesRepository->method('getProviderForEmail')->willReturn($on ? EmailVariables::PROVIDER_MAUTIC : EmailVariables::PROVIDER_N8N);
        $sender->method('send')->willReturn($answer + ['outcome' => 'sent', 'reason' => null, 'statId' => null]);

        $subscriber = $this->subscriberWith($this->dncModel, $sender);

        return [$subscriber, $sender];
    }

    public function testInDirectModeTheEmailGoesToTheMailerAndNeverToTheWebhook(): void
    {
        [$subscriber, $sender] = $this->directSubscriber();
        $event = $this->buildPendingEvent(['email' => 1, 'status' => 'production']);
        $email = new Email();
        $this->emailModel->method('getEntity')->with(1)->willReturn($email);
        $this->httpClient->expects($this->never())->method('request');
        $this->emailModel->expects($this->never())->method('saveEmailStat');
        $this->copyRepository->expects($this->never())->method('saveCopy');
        $sender->expects($this->once())->method('send')
            ->with($this->isInstanceOf(Lead::class), $email, 0, ['foo' => 'bar']);

        $subscriber->onEmailSend($event);

        $this->assertCount(1, $event->getSuccessful());
        $this->assertCount(0, $event->getFailures());
        $log = $event->getSuccessful()->first();
        $this->assertSame(['mode' => 'mautic', 'status' => 'production', 'mautic_template_id' => 1, 'contact_id' => 0, 'contact_email' => 'contact@example.test', 'language' => $email->getLanguage(), 'variables' => ['foo' => 'bar'], 'outcome' => 'sent', 'statId' => 4321], $log->getMetadata()['n8ndispatch']);
    }

    public function testInDirectModeTheMailerGetsTheIdOfTheStep(): void
    {
        [$subscriber, $sender] = $this->directSubscriber();
        $event = $this->buildPendingEvent(['email' => 1, 'status' => 'production']);
        // every other test has a step with no id: a step that has one is what reaches the Stat of the mailer
        (new \ReflectionProperty(Event::class, 'id'))->setValue($event->getEvent(), 77);
        $this->emailModel->method('getEntity')->willReturn(new Email());
        $sender->expects($this->once())->method('send')->with($this->anything(), $this->anything(), 77, $this->anything());

        $subscriber->onEmailSend($event);
    }

    public function testInDirectModeNoWebhookIsNeeded(): void
    {
        [$subscriber] = $this->directSubscriber();
        $event = $this->buildPendingEvent(['email' => 1, 'status' => 'production']);
        $this->emailModel->method('getEntity')->willReturn(new Email());
        $this->integrationHelper->expects($this->never())->method('getIntegrationObject');

        $subscriber->onEmailSend($event);

        $this->assertCount(1, $event->getSuccessful());
    }

    public function testInDirectModeTheChannelOfTheStepIsTheEmail(): void
    {
        [$subscriber] = $this->directSubscriber();
        $event = $this->buildPendingEvent(['email' => 1, 'status' => 'production']);
        $this->emailModel->method('getEntity')->willReturn(new Email());

        $subscriber->onEmailSend($event);

        $log = $event->getSuccessful()->first();
        $this->assertSame('email', $log->getChannel());
        $this->assertSame(1, $log->getChannelId());
    }

    public function testInDirectModeAnEmailTheMailerHeldBackStillPassesTheStep(): void
    {
        [$subscriber] = $this->directSubscriber(['outcome' => 'queued']);
        $event = $this->buildPendingEvent(['email' => 1, 'status' => 'production']);
        $this->emailModel->method('getEntity')->willReturn(new Email());

        $subscriber->onEmailSend($event);

        $this->assertCount(1, $event->getSuccessful());
        $this->assertSame('queued', $event->getSuccessful()->first()->getMetadata()['n8ndispatch']['outcome']);
        $this->assertNull($event->getSuccessful()->first()->getMetadata()['n8ndispatch']['statId']);
    }

    public function testInDirectModeASkippedContactPassesWithTheReasonAndIsNotRetried(): void
    {
        [$subscriber] = $this->directSubscriber(['outcome' => 'skipped', 'reason' => 'N8nDispatch: the contact has no email address.']);
        $event = $this->buildPendingEvent(['email' => 1, 'status' => 'production']);
        $this->emailModel->method('getEntity')->willReturn(new Email());

        $subscriber->onEmailSend($event);

        $this->assertCount(0, $event->getFailures());
        $this->assertCount(1, $event->getSuccessful());
        $metadata = $event->getSuccessful()->first()->getMetadata();
        $this->assertSame('N8nDispatch: the contact has no email address.', $metadata['reason']);
        $this->assertSame('skipped', $metadata['n8ndispatch']['outcome']);
    }

    public function testInDirectModeAFailureOfTheMailerFailsTheContactWithItsReason(): void
    {
        [$subscriber] = $this->directSubscriber(['outcome' => 'failed', 'reason' => 'N8nDispatch: 550 mailbox unavailable']);
        $event = $this->buildPendingEvent(['email' => 1, 'status' => 'production']);
        $this->emailModel->method('getEntity')->willReturn(new Email());

        $subscriber->onEmailSend($event);

        $this->assertCount(0, $event->getSuccessful());
        $this->assertCount(1, $event->getFailures());
        $log = $event->getFailures()->first();
        $this->assertSame('N8nDispatch: 550 mailbox unavailable', $log->getMetadata()['reason']);
        $this->assertSame('failed', $log->getMetadata()['n8ndispatch']['outcome']);
    }

    public function testInDirectModeAContactOnTheDncListIsPassedWithTheReasonBeforeTheMailerIsAsked(): void
    {
        [$subscriber, $sender] = $this->directSubscriber();
        $dnc = $this->createMock(DncModel::class);
        $dnc->method('isContactable')->willReturn(DoNotContact::UNSUBSCRIBED);
        $subscriber = $this->subscriberWith($dnc, $sender);
        $event = $this->buildPendingEvent(['email' => 1, 'status' => 'production']);
        $this->emailModel->method('getEntity')->willReturn(new Email());
        $sender->expects($this->never())->method('send');

        $subscriber->onEmailSend($event);

        $this->assertCount(0, $event->getFailures());
        $this->assertCount(1, $event->getSuccessful());
        $this->assertStringContainsString('Do Not Contact', $event->getSuccessful()->first()->getMetadata()['reason']);
    }

    public function testInDirectModeAContactOnTheDncListDoesNotStopTheOthersOfTheBatch(): void
    {
        [, $sender] = $this->directSubscriber();
        $dnc = $this->createMock(DncModel::class);
        $dnc->method('isContactable')->willReturnOnConsecutiveCalls(DoNotContact::UNSUBSCRIBED, DoNotContact::IS_CONTACTABLE);
        $subscriber = $this->subscriberWith($dnc, $sender);
        $this->emailModel->method('getEntity')->willReturn(new Email());

        $event = new Event();
        $event->setType('n8ndispatch.email.send');
        $event->setCampaign(new Campaign());
        $event->setProperties(['email' => 1, 'status' => 'production']);
        $logs = new ArrayCollection();
        foreach ([1, 2] as $id) {
            $contact = new Lead();
            $contact->setEmail('c'.$id.'@example.test');
            $log = new LeadEventLog();
            (new \ReflectionProperty($log, 'id'))->setValue($log, $id);
            $log->setLead($contact);
            $logs->set($id, $log);
        }
        $pending = new PendingEvent(new ActionAccessor([]), $event, $logs);
        $sender->expects($this->once())->method('send');

        $subscriber->onEmailSend($pending);

        $this->assertCount(0, $pending->getFailures());
        $this->assertCount(2, $pending->getSuccessful());
    }

    public function testInDirectModeAnEmailThatIsNotPublishedFailsTheWholeStep(): void
    {
        [$subscriber, $sender] = $this->directSubscriber();
        $event = $this->buildPendingEvent(['email' => 1, 'status' => 'production']);
        $email = new Email();
        $email->setIsPublished(false);
        $this->emailModel->method('getEntity')->willReturn($email);
        $sender->expects($this->never())->method('send');

        $subscriber->onEmailSend($event);

        $this->assertCount(1, $event->getFailures());
        $this->assertSame('N8nDispatch: Email #1 is not published.', $event->getFailures()->first()->getMetadata()['reason']);
    }

    public function testInDirectModeAStepWithoutAnEmailStillFailsSayingSo(): void
    {
        [$subscriber, $sender] = $this->directSubscriber();
        $event = $this->buildPendingEvent(['status' => 'production']);
        $sender->expects($this->never())->method('send');

        $subscriber->onEmailSend($event);

        $this->assertCount(1, $event->getFailures());
        $this->assertStringContainsString('no Email picked', $event->getFailures()->first()->getMetadata()['reason']);
    }

    /**
     * @dataProvider simulatedModes
     */
    #[\PHPUnit\Framework\Attributes\DataProvider('simulatedModes')]
    public function testInDirectModeATestOrPausedStepStillOnlyRecordsThePayload(string $mode): void
    {
        [$subscriber, $sender] = $this->directSubscriber();
        $event = $this->buildPendingEvent(['email' => 1, 'status' => $mode]);
        $this->emailModel->method('getEntity')->willReturn(new Email());
        $sender->expects($this->never())->method('send');

        $subscriber->onEmailSend($event);

        $this->assertSame($mode, $event->getSuccessful()->first()->getMetadata()['n8ndispatch']['status']);
        $this->assertArrayHasKey('mautic_template_id', $event->getSuccessful()->first()->getMetadata()['n8ndispatch']);
    }

    public function testTheProviderIsAskedForTheEmailOfTheStep(): void
    {
        [$subscriber] = $this->directSubscriber();
        $event        = $this->buildPendingEvent(['email' => 1, 'status' => 'production']);
        $this->emailModel->method('getEntity')->willReturn(new Email());
        $this->emailVariablesRepository->expects($this->atLeastOnce())->method('getProviderForEmail')->with(1);

        $subscriber->onEmailSend($event);
    }

    public function testWithTheDirectSendOffTheEmailStillGoesToTheWebhook(): void
    {
        [$subscriber, $sender] = $this->directSubscriber(on: false);
        $event = $this->buildPendingEvent(['email' => 1, 'status' => 'production']);
        $this->emailModel->method('getEntity')->willReturn(new Email());
        $this->mockIntegration(true, ['webhook_url' => 'https://n8n.example.test/webhook/dispatch']);
        $response = $this->createMock(ResponseInterface::class);
        $response->method('getStatusCode')->willReturn(200);
        $this->httpClient->expects($this->once())->method('request')->willReturn($response);
        $sender->expects($this->never())->method('send');

        $subscriber->onEmailSend($event);

        $this->assertCount(1, $event->getSuccessful());
    }

    /**
     * A batch of $count contacts and the subscriber in direct mode with a sender that answers each call in turn.
     *
     * @param list<array{outcome: string, reason: ?string, statId: ?int}> $answers
     *
     * @return array{CampaignTriggerSubscriber, PendingEvent, MockObject}
     */
    private function directBatch(int $count, array $answers): array
    {
        $sender = $this->createMock(DirectEmailSender::class);
        $this->emailVariablesRepository->method('getProviderForEmail')->willReturn(EmailVariables::PROVIDER_MAUTIC);
        $sender->method('send')->willReturnOnConsecutiveCalls(...$answers);

        $subscriber = $this->subscriberWith($this->dncModel, $sender);
        $this->emailModel->method('getEntity')->willReturn(new Email());

        $event = new Event();
        $event->setType('n8ndispatch.email.send');
        $event->setCampaign(new Campaign());
        $event->setProperties(['email' => 1, 'status' => 'production']);
        $logs = new ArrayCollection();
        foreach (range(1, $count) as $id) {
            $contact = new Lead();
            $contact->setEmail('c'.$id.'@example.test');
            $log = new LeadEventLog();
            (new \ReflectionProperty($log, 'id'))->setValue($log, $id);
            $log->setLead($contact);
            $logs->set($id, $log);
        }

        return [$subscriber, new PendingEvent(new ActionAccessor([]), $event, $logs), $sender];
    }

    private static function failure(string $reason = 'N8nDispatch: Connection timed out'): array
    {
        return ['outcome' => 'failed', 'reason' => $reason, 'statId' => null];
    }

    private static function sentOk(int $statId): array
    {
        return ['outcome' => 'sent', 'reason' => null, 'statId' => $statId];
    }

    public function testInDirectModeTheBatchStopsAfterThreeSendsInARowFailWithTheSameError(): void
    {
        [$subscriber, $event, $sender] = $this->directBatch(6, [self::failure(), self::failure(), self::failure(), self::failure(), self::failure(), self::failure()]);
        $sender->expects($this->exactly(3))->method('send');

        $subscriber->onEmailSend($event);

        $this->assertCount(6, $event->getFailures());
        $this->assertCount(0, $event->getSuccessful());
        $reasons = array_map(static fn (LeadEventLog $log): string => $log->getMetadata()['reason'], $event->getFailures()->toArray());
        $this->assertSame(['N8nDispatch: Connection timed out', 'N8nDispatch: Connection timed out', 'N8nDispatch: Connection timed out'], array_slice(array_values($reasons), 0, 3));
        $this->assertSame(
            'N8nDispatch: not tried: the last 3 sends through Mautic failed with the same error (N8nDispatch: Connection timed out). Mautic tries it again later.',
            array_values($reasons)[3]
        );
        $this->assertSame(array_values($reasons)[3], array_values($reasons)[5]);
    }

    public function testInDirectModeDifferentErrorsNeverStopTheBatch(): void
    {
        [$subscriber, $event, $sender] = $this->directBatch(5, [self::failure('N8nDispatch: 550 a'), self::failure('N8nDispatch: 550 b'), self::failure('N8nDispatch: 550 c'), self::failure('N8nDispatch: 550 d'), self::sentOk(9)]);
        $sender->expects($this->exactly(5))->method('send');

        $subscriber->onEmailSend($event);

        $this->assertCount(4, $event->getFailures());
        $this->assertCount(1, $event->getSuccessful());
    }

    public function testInDirectModeASendThatWorksStartsTheCountAgain(): void
    {
        [$subscriber, $event, $sender] = $this->directBatch(5, [self::failure(), self::failure(), self::sentOk(9), self::failure(), self::failure()]);
        $sender->expects($this->exactly(5))->method('send');

        $subscriber->onEmailSend($event);

        $this->assertCount(4, $event->getFailures());
        $this->assertCount(1, $event->getSuccessful());
    }

    public function testInDirectModeFailuresWithNoReasonAreTheSameErrorAndStopTheBatchToo(): void
    {
        $noReason = ['outcome' => 'failed', 'reason' => null, 'statId' => null];
        [$subscriber, $event, $sender] = $this->directBatch(4, [$noReason, $noReason, $noReason, $noReason]);
        $sender->expects($this->exactly(3))->method('send');

        $subscriber->onEmailSend($event);

        $this->assertCount(4, $event->getFailures());
    }

    public function testInDirectModeTheCountOfFailuresWithNoReasonStartsAgainAfterASendThatWorks(): void
    {
        $noReason = ['outcome' => 'failed', 'reason' => null, 'statId' => null];
        [$subscriber, $event, $sender] = $this->directBatch(5, [self::sentOk(9), $noReason, $noReason, $noReason, $noReason]);
        $sender->expects($this->exactly(4))->method('send');

        $subscriber->onEmailSend($event);

        $this->assertCount(1, $event->getSuccessful());
        $this->assertCount(4, $event->getFailures());
    }

    public function testInDirectModeAContactLeftOutNeitherCountsNorStartsTheCountAgain(): void
    {
        $skipped = ['outcome' => 'skipped', 'reason' => 'N8nDispatch: the contact has no email address.', 'statId' => null];
        [$subscriber, $event, $sender] = $this->directBatch(5, [self::failure(), self::failure(), $skipped, self::failure(), self::sentOk(9)]);
        $sender->expects($this->exactly(4))->method('send');

        $subscriber->onEmailSend($event);

        // two failures, the one left out, the third failure (it stops the batch) and the fifth contact, never tried
        $this->assertCount(4, $event->getFailures());
        $this->assertCount(1, $event->getSuccessful());
    }

    public function testInDirectModeAContactLeftOutByTheStopOrTheDncListStillGetsTheBlockOfAMauticDispatch(): void
    {
        $dnc = $this->createMock(DncModel::class);
        $dnc->method('isContactable')->willReturnOnConsecutiveCalls(DoNotContact::IS_CONTACTABLE, DoNotContact::IS_CONTACTABLE, DoNotContact::IS_CONTACTABLE, DoNotContact::UNSUBSCRIBED, DoNotContact::IS_CONTACTABLE);
        [, $event, $sender] = $this->directBatch(5, [self::failure(), self::failure(), self::failure()]);
        $subscriber = $this->subscriberWith($dnc, $sender);
        $event->getPending()->get(5)->setMetadata(['n8ndispatch' => ['statId' => 10]]);

        $subscriber->onEmailSend($event);

        foreach ([4, 5] as $id) { // 4: on the Do Not Contact list, 5: left out by the stop
            $n8n = $event->getPending()->get($id)->getMetadata()['n8ndispatch'];
            $this->assertSame('mautic', $n8n['mode']);
            $this->assertSame('failed', $n8n['outcome']);
            $this->assertSame('production', $n8n['status']);
            $this->assertSame(['foo' => 'bar'], $n8n['variables'], 'the values a resend sends');
        }

        $this->assertSame(10, $event->getPending()->get(5)->getMetadata()['n8ndispatch']['statId'], 'the Stats of earlier attempts stay');
    }

    public function testInDirectModeTheStatsOfEarlierAttemptsStayOnTheLogWhenCoreTriesAgain(): void
    {
        [$subscriber, $event] = $this->directBatch(1, [self::sentOk(11)]);
        $log = $event->getPending()->first();
        $log->setMetadata(['failed' => 1, 'reason' => 'x', 'n8ndispatch' => ['mode' => 'mautic', 'statId' => 10, 'outcome' => 'failed']]);

        $subscriber->onEmailSend($event);

        $n8n = $log->getMetadata()['n8ndispatch'];
        $this->assertSame(10, $n8n['statId']);
        $this->assertSame([10, 11], $n8n['statIds']);
        $this->assertSame('sent', $n8n['outcome']);
    }

    public function testInDirectModeAnAttemptThatMadeNoStatKeepsTheEarlierOnes(): void
    {
        [$subscriber, $event] = $this->directBatch(1, [self::failure()]);
        $log = $event->getPending()->first();
        $log->setMetadata(['n8ndispatch' => ['mode' => 'mautic', 'statId' => 10, 'outcome' => 'sent']]);

        $subscriber->onEmailSend($event);

        $this->assertSame(10, $log->getMetadata()['n8ndispatch']['statId']);
        $this->assertArrayNotHasKey('statIds', $log->getMetadata()['n8ndispatch']);
    }

    public function testInDirectModeAnAnsweredBatchReturnsToTheDncGuardAfterTheStop(): void
    {
        $dnc = $this->createMock(DncModel::class);
        $dnc->method('isContactable')->willReturnOnConsecutiveCalls(DoNotContact::IS_CONTACTABLE, DoNotContact::IS_CONTACTABLE, DoNotContact::IS_CONTACTABLE, DoNotContact::UNSUBSCRIBED);
        [, $event, $sender] = $this->directBatch(4, [self::failure(), self::failure(), self::failure()]);
        $subscriber = $this->subscriberWith($dnc, $sender);

        $subscriber->onEmailSend($event);

        $this->assertCount(3, $event->getFailures());
        $this->assertCount(1, $event->getSuccessful());
        $this->assertStringContainsString('Do Not Contact', $event->getSuccessful()->first()->getMetadata()['reason'], 'the fourth contact is left out for its own reason, not for the stop');
    }

    public function testAStepWithoutAnEmailLooksUpNeitherTheEmailNorItsVariables(): void
    {
        $this->emailModel->expects($this->never())->method('getEntity');
        $this->emailVariablesRepository->expects($this->never())->method('getVariablesJsonForEmail');

        $this->subscriber->onEmailSend($this->buildPendingEvent(['status' => 'test']));
    }
}
