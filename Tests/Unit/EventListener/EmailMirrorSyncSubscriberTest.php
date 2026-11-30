<?php

declare(strict_types=1);

namespace MauticPlugin\N8nDispatchBundle\Tests\Unit\EventListener;

use Doctrine\ORM\EntityManagerInterface;
use Doctrine\ORM\UnitOfWork;
use Mautic\CoreBundle\Helper\UserHelper;
use Mautic\EmailBundle\Entity\Email;
use Mautic\EmailBundle\Event\EmailEvent;
use Mautic\EmailBundle\EventListener\EmailSubscriber as CoreEmailSubscriber;
use Mautic\PluginBundle\Entity\Integration as IntegrationSettings;
use Mautic\PluginBundle\Helper\IntegrationHelper;
use Mautic\UserBundle\Entity\User;
use MauticPlugin\N8nDispatchBundle\Entity\EmailVariables;
use MauticPlugin\N8nDispatchBundle\Entity\EmailVariablesRepository;
use MauticPlugin\N8nDispatchBundle\Entity\MirrorSyncState;
use MauticPlugin\N8nDispatchBundle\Entity\MirrorSyncStateRepository;
use MauticPlugin\N8nDispatchBundle\EventListener\EmailMirrorSyncSubscriber;
use MauticPlugin\N8nDispatchBundle\Integration\N8nDispatchIntegration;
use MauticPlugin\N8nDispatchBundle\Service\MirrorSendSwitch;
use MauticPlugin\N8nDispatchBundle\Service\MirrorSync;
use MauticPlugin\N8nDispatchBundle\Service\MirrorSyncPayload;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\TestCase;
use Psr\Log\LoggerInterface;
use Symfony\Contracts\HttpClient\HttpClientInterface;
use Symfony\Contracts\HttpClient\ResponseInterface;

#[Group('area:mirror')]
#[Group('risk:DADOS')]
#[Group('risk:INFRA')]
class EmailMirrorSyncSubscriberTest extends TestCase
{
    private IntegrationHelper $integrationHelper;

    private HttpClientInterface $httpClient;

    private LoggerInterface $logger;

    private UserHelper $userHelper;

    private EntityManagerInterface $entityManager;

    private UnitOfWork $unitOfWork;

    private EmailMirrorSyncSubscriber $subscriber;

    private MirrorSyncStateRepository $states;

    private MirrorSync $mirrorSync;

    protected function setUp(): void
    {
        $this->integrationHelper = $this->createMock(IntegrationHelper::class);
        $this->httpClient        = $this->createMock(HttpClientInterface::class);
        $this->logger            = $this->createMock(LoggerInterface::class);
        $this->userHelper        = $this->createMock(UserHelper::class);
        $this->entityManager     = $this->createMock(EntityManagerInterface::class);
        // Mautic's entities use Doctrine's DEFERRED_EXPLICIT change tracking
        // policy — flush() alone never persists an in-place mutation on an
        // already-managed entity, it also needs scheduleForDirtyCheck()
        // first (see ensureUnsubscribeFooter()). Confirmed live: without
        // this call, flush() silently issues no SQL at all for the change.
        $this->unitOfWork = $this->createMock(UnitOfWork::class);
        $this->entityManager->method('getUnitOfWork')->willReturn($this->unitOfWork);

        $this->states     = $this->createMock(MirrorSyncStateRepository::class);
        $this->mirrorSync = new MirrorSync($this->integrationHelper, $this->httpClient, $this->logger, new MirrorSyncPayload(), $this->states);
        $this->subscriber = new EmailMirrorSyncSubscriber($this->mirrorSync, new MirrorSyncPayload(), $this->userHelper, $this->entityManager, $this->switchOn(true), $this->providerRepo());
    }

    private function providerRepo(string $provider = EmailVariables::PROVIDER_N8N): EmailVariablesRepository
    {
        $repo = $this->createStub(EmailVariablesRepository::class);
        $repo->method('getProviderForEmail')->willReturn($provider);

        return $repo;
    }

    private function switchOn(bool $on): MirrorSendSwitch
    {
        $switch = $this->createStub(MirrorSendSwitch::class);
        $switch->method('isOn')->willReturn($on);

        return $switch;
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

    private function buildEmail(): Email
    {
        $email = new Email();
        $email->setId(6);
        $email->setSubject('Não identificamos o seu pagamento.');
        $email->setCustomHtml('<html><body><h1>Olá {{aluno_nome}}</h1></body></html>');
        $email->setFromName('Patrícia da Pós');
        $email->setFromAddress('cm.posdigital@pucpr.br');

        return $email;
    }

    private function dispatch(Email $email): void
    {
        $event = new EmailEvent($email, false);
        $this->subscriber->onEmailPostSave($event);
    }

    /**
     * @return array<string, array{string}>
     */
    public static function webhooks(): array
    {
        return ['no URL' => [''], 'a URL' => ['https://n8n.example.test/hook']];
    }

    #[\PHPUnit\Framework\Attributes\DataProvider('webhooks')]
    public function testWithTheSwitchOffNothingIsSentRecordedFlushedOrLogged(string $url): void
    {
        $this->mockIntegration(true, ['webhook_url' => $url]);
        $this->httpClient->expects($this->never())->method('request');
        $this->states->expects($this->never())->method('record');
        $this->entityManager->expects($this->never())->method('flush');
        $this->logger->expects($this->never())->method('warning');
        $off = new EmailMirrorSyncSubscriber($this->mirrorSync, new MirrorSyncPayload(), $this->userHelper, $this->entityManager, $this->switchOn(false), $this->providerRepo());

        $email = $this->buildEmail();
        $off->onEmailPostSave(new EmailEvent($email, false));
    }

    public function testAnEmailSentThroughMauticNeverReachesTheWebhook(): void
    {
        $this->mockIntegration(true, ['webhook_url' => 'https://n8n.example.test/hook']);
        $this->httpClient->expects($this->never())->method('request');
        $this->states->expects($this->never())->method('record');
        $this->entityManager->expects($this->never())->method('flush');
        $mautic = new EmailMirrorSyncSubscriber($this->mirrorSync, new MirrorSyncPayload(), $this->userHelper, $this->entityManager, $this->switchOn(true), $this->providerRepo(EmailVariables::PROVIDER_MAUTIC));

        $email = $this->buildEmail();
        $html  = $email->getCustomHtml();
        $mautic->onEmailPostSave(new EmailEvent($email, false));

        $this->assertSame($html, $email->getCustomHtml(), 'the footer is not persisted for a Mautic email');
    }

    public function testTheProviderIsReadForTheSavedEmailId(): void
    {
        $this->mockIntegration(true, ['webhook_url' => 'https://n8n.example.test/hook']);
        $repo = $this->createMock(EmailVariablesRepository::class);
        $repo->expects($this->once())->method('getProviderForEmail')->with(6)->willReturn(EmailVariables::PROVIDER_MAUTIC);
        $sub = new EmailMirrorSyncSubscriber($this->mirrorSync, new MirrorSyncPayload(), $this->userHelper, $this->entityManager, $this->switchOn(true), $repo);

        $sub->onEmailPostSave(new EmailEvent($this->buildEmail(), false));
    }

    public function testRunsAfterTheProviderSubscriberSoASwitchIsRespected(): void
    {
        $mirror   = EmailMirrorSyncSubscriber::getSubscribedEvents()[\Mautic\EmailBundle\EmailEvents::EMAIL_POST_SAVE];
        $provider = \MauticPlugin\N8nDispatchBundle\EventListener\EmailProviderSaveSubscriber::getSubscribedEvents()[\Mautic\EmailBundle\EmailEvents::EMAIL_POST_SAVE];

        $this->assertGreaterThan($mirror[1], $provider[1]);
    }

    public function testNoIntegrationConfiguredSkipsSyncSilently(): void
    {
        $this->integrationHelper->method('getIntegrationObject')->willReturn(null);
        $this->httpClient->expects($this->never())->method('request');

        $this->dispatch($this->buildEmail());
    }

    public function testUnpublishedIntegrationSkipsSyncSilently(): void
    {
        $this->mockIntegration(false, ['webhook_url' => 'https://example.test/hook']);
        $this->httpClient->expects($this->never())->method('request');

        $this->dispatch($this->buildEmail());
    }

    public function testMissingWebhookUrlSkipsSyncAndLogsWarning(): void
    {
        $this->mockIntegration(true, ['webhook_url' => '']);
        $this->httpClient->expects($this->never())->method('request');
        $this->logger->expects($this->once())->method('warning')->with('N8nDispatch: Mirror sync skipped, webhook_url is not configured.');

        $this->dispatch($this->buildEmail());
    }

    public function testSuccessfulSyncSendsTheExpectedPayloadAndHeaders(): void
    {
        $this->mockIntegration(true, [
            'webhook_url'   => 'https://n8n.example.test/webhook/mirror',
            'webhook_token' => 'super-secret-token',
        ]);

        $response = $this->createMock(ResponseInterface::class);
        $response->method('getStatusCode')->willReturn(200);

        $this->httpClient->expects($this->once())
            ->method('request')
            ->with(
                'POST',
                'https://n8n.example.test/webhook/mirror',
                $this->callback(function (array $options): bool {
                    $this->assertSame('email.save', $options['headers']['X-N8n-Dispatch-Action']);
                    $this->assertSame('super-secret-token', $options['headers']['X-N8n-Dispatch-Token']);

                    $payload = $options['json'];
                    $this->assertSame(6, $payload['mautic_template_id']);
                    $this->assertSame('Não identificamos o seu pagamento.', $payload['subject']);
                    $this->assertSame('Patrícia da Pós', $payload['from_name']);
                    $this->assertSame('cm.posdigital@pucpr.br', $payload['from_address']);
                    $this->assertSame(hash('sha256', $payload['html']), $payload['hash']);
                    $this->assertStringContainsString('Olá {{aluno_nome}}', $payload['html']);

                    return true;
                })
            )
            ->willReturn($response);

        $this->logger->expects($this->never())->method('error');

        $this->dispatch($this->buildEmail());
    }

    public function testNoWebhookTokenOmitsAuthHeader(): void
    {
        $this->mockIntegration(true, ['webhook_url' => 'https://n8n.example.test/webhook/mirror']);

        $response = $this->createMock(ResponseInterface::class);
        $response->method('getStatusCode')->willReturn(200);

        $this->httpClient->expects($this->once())
            ->method('request')
            ->with(
                'POST',
                'https://n8n.example.test/webhook/mirror',
                $this->callback(function (array $options): bool {
                    $this->assertArrayNotHasKey('X-N8n-Dispatch-Token', $options['headers']);

                    return true;
                })
            )
            ->willReturn($response);

        $this->dispatch($this->buildEmail());
    }

    public function testNonSuccessStatusCodeIsLoggedAsError(): void
    {
        $this->mockIntegration(true, ['webhook_url' => 'https://n8n.example.test/webhook/mirror']);

        $response = $this->createMock(ResponseInterface::class);
        $response->method('getStatusCode')->willReturn(500);
        $this->httpClient->method('request')->willReturn($response);

        $this->logger->expects($this->once())
            ->method('error')
            ->with($this->stringContains('HTTP 500'));

        $this->dispatch($this->buildEmail());
    }

    public function testTransportExceptionIsCaughtAndLoggedNotThrown(): void
    {
        $this->mockIntegration(true, ['webhook_url' => 'https://n8n.example.test/webhook/mirror']);

        $this->httpClient->method('request')->willThrowException(new \RuntimeException('Connection refused'));

        $this->logger->expects($this->once())
            ->method('error')
            ->with($this->stringContains('Connection refused'));

        // Must not throw — a sync failure must never surface as a save error.
        $this->dispatch($this->buildEmail());
    }

    public function testPreheaderIsInjectedIntoHtmlWhenSet(): void
    {
        $this->mockIntegration(true, ['webhook_url' => 'https://n8n.example.test/webhook/mirror']);

        $email = $this->buildEmail();
        $email->setCustomHtml('<html><body><p>content</p></body></html>');
        $email->setPreheaderText('Veja como regularizar.');

        $response = $this->createMock(ResponseInterface::class);
        $response->method('getStatusCode')->willReturn(200);

        $this->httpClient->expects($this->once())
            ->method('request')
            ->with(
                $this->anything(),
                $this->anything(),
                $this->callback(function (array $options): bool {
                    $this->assertStringContainsString('Veja como regularizar.', $options['json']['html']);

                    return true;
                })
            )
            ->willReturn($response);

        $this->dispatch($email);
    }

    public function testPayloadIncludesModifiedByEmailWhenUserIsPresent(): void
    {
        $this->mockIntegration(true, ['webhook_url' => 'https://n8n.example.test/webhook/mirror']);

        $user = $this->createMock(User::class);
        $user->method('getEmail')->willReturn('editor@example.test');
        $this->userHelper->method('getUser')->with(true)->willReturn($user);

        $response = $this->createMock(ResponseInterface::class);
        $response->method('getStatusCode')->willReturn(200);

        $this->httpClient->expects($this->once())
            ->method('request')
            ->with(
                $this->anything(),
                $this->anything(),
                $this->callback(function (array $options): bool {
                    $this->assertSame('editor@example.test', $options['json']['modified_by_email']);

                    return true;
                })
            )
            ->willReturn($response);

        $this->dispatch($this->buildEmail());
    }

    public function testPayloadIncludesNullModifiedByEmailWhenNoUserIsPresent(): void
    {
        $this->mockIntegration(true, ['webhook_url' => 'https://n8n.example.test/webhook/mirror']);

        $this->userHelper->method('getUser')->with(true)->willReturn(null);

        $response = $this->createMock(ResponseInterface::class);
        $response->method('getStatusCode')->willReturn(200);

        $this->httpClient->expects($this->once())
            ->method('request')
            ->with(
                $this->anything(),
                $this->anything(),
                $this->callback(function (array $options): bool {
                    $this->assertArrayHasKey('modified_by_email', $options['json']);
                    $this->assertNull($options['json']['modified_by_email']);

                    return true;
                })
            )
            ->willReturn($response);

        $this->dispatch($this->buildEmail());
    }

    public function testUnsubscribeFooterIsInsertedOnFirstSaveAndNotDuplicatedOnASecondSave(): void
    {
        $this->mockIntegration(true, ['webhook_url' => 'https://n8n.example.test/webhook/mirror']);
        $response = $this->createMock(ResponseInterface::class);
        $response->method('getStatusCode')->willReturn(200);
        $this->httpClient->method('request')->willReturn($response);

        $email = $this->buildEmail();
        $email->setCustomHtml('<html><body><p>content</p></body></html>');

        $this->unitOfWork->expects($this->once())->method('scheduleForDirtyCheck')->with($email);
        $this->entityManager->expects($this->once())->method('flush');
        $this->dispatch($email);

        $htmlAfterFirstSave = (string) $email->getCustomHtml();
        $this->assertSame(1, substr_count($htmlAfterFirstSave, 'n8ndispatch:unsubscribe-footer:start'));
        $this->assertStringContainsString('{{n8ndispatch_unsubscribe_url}}', $htmlAfterFirstSave);

        // Re-save the same (now footer-containing) email through a second
        // subscriber instance with its own EntityManager mock, so the two
        // flush() expectations don't collide on one shared mock.
        $secondEntityManager = $this->createMock(EntityManagerInterface::class);
        $secondEntityManager->expects($this->never())->method('flush');
        $secondSubscriber = new EmailMirrorSyncSubscriber($this->mirrorSync, new MirrorSyncPayload(), $this->userHelper, $secondEntityManager, $this->switchOn(true), $this->providerRepo());
        $secondSubscriber->onEmailPostSave(new EmailEvent($email, false));

        $this->assertSame($htmlAfterFirstSave, $email->getCustomHtml());
    }

    public function testUnsubscribeFooterIsResyncedIfContentBecomesStale(): void
    {
        $this->mockIntegration(true, ['webhook_url' => 'https://n8n.example.test/webhook/mirror']);
        $response = $this->createMock(ResponseInterface::class);
        $response->method('getStatusCode')->willReturn(200);
        $this->httpClient->method('request')->willReturn($response);

        $email = $this->buildEmail();
        $email->setCustomHtml(
            '<html><body><p>content</p>'
            .'<!-- n8ndispatch:unsubscribe-footer:start -->stale<!-- n8ndispatch:unsubscribe-footer:end -->'
            .'</body></html>'
        );

        $this->unitOfWork->expects($this->once())->method('scheduleForDirtyCheck')->with($email);
        $this->entityManager->expects($this->once())->method('flush');
        $this->dispatch($email);

        $html = (string) $email->getCustomHtml();
        $this->assertSame(1, substr_count($html, 'n8ndispatch:unsubscribe-footer:start'));
        $this->assertStringNotContainsString('stale', $html);
        $this->assertStringContainsString('{{n8ndispatch_unsubscribe_url}}', $html);
    }

    private const FOOTER = "<!-- n8ndispatch:unsubscribe-footer:start -->\n"
        .'<p style="font-size:11px;color:#888888;text-align:center;margin:16px 0 0;"><a href="{{n8ndispatch_unsubscribe_url}}" style="color:#888888;">Unsubscribe</a></p>'."\n"
        .'<!-- n8ndispatch:unsubscribe-footer:end -->';

    /**
     * Saves the Email and returns what was sent to the webhook: ['url' => ..., 'options' => ...].
     *
     * @param array<string, string> $keys
     *
     * @return array{url: string, options: array<string, mixed>}
     */
    private function sent(Email $email, array $keys = ['webhook_url' => 'https://n8n.example.test/hook']): array
    {
        $this->mockIntegration(true, $keys);
        $response = $this->createMock(ResponseInterface::class);
        $response->method('getStatusCode')->willReturn(200);
        $sent = [];
        $this->httpClient->method('request')->willReturnCallback(function (string $method, string $url, array $options) use (&$sent, $response) {
            $sent = ['url' => $url, 'options' => $options];

            return $response;
        });

        $this->dispatch($email);

        return $sent;
    }

    public function testTheUrlAndTheTokenAreTrimmedAndTheHeadersAreExactlyThese(): void
    {
        $sent = $this->sent($this->buildEmail(), ['webhook_url' => "  https://n8n.example.test/hook \n", 'webhook_token' => '  tok  ']);

        $this->assertSame('https://n8n.example.test/hook', $sent['url']);
        $this->assertSame(['Content-Type' => 'application/json', 'X-N8n-Dispatch-Action' => 'email.save', 'X-N8n-Dispatch-Token' => 'tok'], $sent['options']['headers']);
        $this->assertSame([30, 60], [$sent['options']['timeout'], $sent['options']['max_duration']], 'a save never waits for n8n longer than this');
    }

    public function testATokenOfOnlySpacesSendsNoTokenHeader(): void
    {
        $sent = $this->sent($this->buildEmail(), ['webhook_url' => 'https://n8n.example.test/hook', 'webhook_token' => '   ']);

        $this->assertSame(['Content-Type' => 'application/json', 'X-N8n-Dispatch-Action' => 'email.save'], $sent['options']['headers']);
    }

    public function testHttp300IsLoggedWithTheEmailIdAndHttp299IsNot(): void
    {
        $this->mockIntegration(true, ['webhook_url' => 'https://n8n.example.test/hook']);
        $codes = [299, 300];
        $this->httpClient->method('request')->willReturnCallback(function () use (&$codes) {
            $response = $this->createMock(ResponseInterface::class);
            $response->method('getStatusCode')->willReturn(array_shift($codes));

            return $response;
        });
        $this->logger->expects($this->once())->method('error')->with('N8nDispatch: webhook returned HTTP 300 for email 6.');

        $this->dispatch($this->buildEmail());
        $this->dispatch($this->buildEmail());
    }

    public function testATransportFailureIsLoggedWithTheEmailIdAndTheReason(): void
    {
        $this->mockIntegration(true, ['webhook_url' => 'https://n8n.example.test/hook']);
        $this->httpClient->method('request')->willThrowException(new \RuntimeException('boom'));
        $this->logger->expects($this->once())->method('error')->with('N8nDispatch: failed to sync email 6 to the configured webhook: boom');

        $this->dispatch($this->buildEmail());
    }

    public function testTheFooterGoesJustBeforeTheClosingBodyTagWhateverItsCase(): void
    {
        $email = $this->buildEmail();
        $email->setCustomHtml('<HTML><BODY><p>x</p></BODY></HTML>');

        $this->sent($email);

        $this->assertSame('<HTML><BODY><p>x</p>'.self::FOOTER."\n".'</BODY></HTML>', $email->getCustomHtml());
    }

    public function testWithoutABodyTagTheFooterIsAppendedAfterTheTrimmedHtml(): void
    {
        $email = $this->buildEmail();
        $email->setCustomHtml("<p>x</p>  \n");

        $this->sent($email);

        $this->assertSame("<p>x</p>\n".self::FOOTER, $email->getCustomHtml());
    }

    public function testAnEmailWithoutHtmlIsNotSentGetsNoFooterAndIsRecordedAsSkipped(): void
    {
        $this->mockIntegration(true, ['webhook_url' => 'https://n8n.example.test/hook']);
        $email = $this->buildEmail();
        $email->setCustomHtml("  \n");

        $this->httpClient->expects($this->never())->method('request');
        $this->entityManager->expects($this->never())->method('flush');
        $this->states->expects($this->once())->method('record')
            ->with(6, MirrorSyncState::STATUS_SKIPPED, $this->isType('string'), null, null, MirrorSyncState::SOURCE_SAVE, $this->isInstanceOf(\DateTimeImmutable::class));

        $this->dispatch($email);

        $this->assertSame("  \n", $email->getCustomHtml());
    }

    public function testASuccessIsRecordedAsOkWithTheHttpStatus(): void
    {
        $this->states->expects($this->once())->method('record')
            ->with(6, MirrorSyncState::STATUS_OK, $this->isType('string'), 200, null, MirrorSyncState::SOURCE_SAVE, $this->isInstanceOf(\DateTimeImmutable::class));

        $this->sent($this->buildEmail());
    }

    public function testAnHttpErrorIsRecordedAsFailedWithTheStatus(): void
    {
        $this->mockIntegration(true, ['webhook_url' => 'https://n8n.example.test/hook']);
        $response = $this->createMock(ResponseInterface::class);
        $response->method('getStatusCode')->willReturn(500);
        $this->httpClient->method('request')->willReturn($response);
        $this->states->expects($this->once())->method('record')
            ->with(6, MirrorSyncState::STATUS_FAILED, $this->isType('string'), 500, 'HTTP 500', MirrorSyncState::SOURCE_SAVE, $this->anything());

        $this->dispatch($this->buildEmail());
    }

    public function testATransportFailureIsRecordedAsFailedWithoutStatus(): void
    {
        $this->mockIntegration(true, ['webhook_url' => 'https://n8n.example.test/hook']);
        $this->httpClient->method('request')->willThrowException(new \RuntimeException('Connection refused'));
        $this->states->expects($this->once())->method('record')
            ->with(6, MirrorSyncState::STATUS_FAILED, $this->isType('string'), null, 'Connection refused', MirrorSyncState::SOURCE_SAVE, $this->anything());

        $this->dispatch($this->buildEmail());
    }

    public function testA2xxWithAnErrorInTheBodyIsAFailureAndIsLogged(): void
    {
        $this->mockIntegration(true, ['webhook_url' => 'https://n8n.example.test/hook']);
        $response = $this->createMock(ResponseInterface::class);
        $response->method('getStatusCode')->willReturn(200);
        $response->method('getContent')->with(false)->willReturn('{"error":"Mirror is down"}');
        $this->httpClient->method('request')->willReturn($response);
        $this->logger->expects($this->once())->method('error')->with('N8nDispatch: webhook answered an error for email 6: Mirror is down');
        $this->states->expects($this->once())->method('record')
            ->with(6, MirrorSyncState::STATUS_FAILED, $this->isType('string'), 200, 'Mirror is down', MirrorSyncState::SOURCE_SAVE, $this->anything());

        $this->dispatch($this->buildEmail());
    }

    public function testA2xxWithAJsonBodyWithoutErrorIsASuccess(): void
    {
        $this->mockIntegration(true, ['webhook_url' => 'https://n8n.example.test/hook']);
        $response = $this->createMock(ResponseInterface::class);
        $response->method('getStatusCode')->willReturn(201);
        $response->method('getContent')->willReturn('{"ok":true,"error":""}');
        $this->httpClient->method('request')->willReturn($response);
        $this->logger->expects($this->never())->method('error');
        $this->states->expects($this->once())->method('record')
            ->with(6, MirrorSyncState::STATUS_OK, $this->anything(), 201, null, $this->anything(), $this->anything());

        $this->dispatch($this->buildEmail());
    }

    public function testARecordFailureIsLoggedAndNeverReachesTheSave(): void
    {
        $this->states->method('record')->willThrowException(new \RuntimeException('Table n8n_dispatch_mirror_sync does not exist'));
        $this->logger->expects($this->once())->method('error')->with('N8nDispatch: could not record the Mirror sync of email 6: Table n8n_dispatch_mirror_sync does not exist');

        $this->sent($this->buildEmail());
    }

    public function testASyncWithTheIntegrationOffSendsNothingAndReturnsNull(): void
    {
        $this->mockIntegration(false, ['webhook_url' => 'https://n8n.example.test/hook']);
        $this->httpClient->expects($this->never())->method('request');
        $this->states->expects($this->never())->method('record');

        $this->assertNull($this->mirrorSync->sync(6, (new MirrorSyncPayload())->fieldsOf($this->buildEmail()), null, MirrorSyncState::SOURCE_JOB, new \DateTimeImmutable()));
    }

    public function testAnUnconfiguredIntegrationRecordsNothing(): void
    {
        $this->mockIntegration(false, ['webhook_url' => 'https://n8n.example.test/hook']);
        $this->states->expects($this->never())->method('record');
        $this->entityManager->expects($this->never())->method('flush');

        $this->dispatch($this->buildEmail());
    }

    public function testTheSameContentGivesTheSameHashAndAnyFieldMirrorReceivesChangesIt(): void
    {
        $payload = new MirrorSyncPayload();
        $fields  = $payload->fieldsOf($this->buildEmail());
        $hash    = $payload->contentHash($fields);

        $this->assertSame($hash, $payload->contentHash($fields));
        $this->assertSame($hash, $payload->contentHash(['customHtml' => $payload->withFooter((string) $fields['customHtml'])] + $fields), 'the footer is part of the HTML sent, so adding it again changes nothing');

        foreach (['subject', 'customHtml', 'preheaderText', 'fromName', 'fromAddress'] as $key) {
            $this->assertNotSame($hash, $payload->contentHash([$key => 'changed'] + $fields), $key);
        }
    }

    public function testThePreheaderGoesRightAfterTheOpeningBodyTagWhateverItsCase(): void
    {
        $email = $this->buildEmail();
        $email->setCustomHtml('<HTML><BODY class="a"><p>x</p></HTML>');
        $email->setPreheaderText('Resumo');

        $sent = $this->sent($email);

        $this->assertStringContainsString('<BODY class="a">'."\n".CoreEmailSubscriber::PREHEADER_HTML_ELEMENT_BEFORE.'Resumo'.CoreEmailSubscriber::PREHEADER_HTML_ELEMENT_AFTER.'<p>x</p>', $sent['options']['json']['html']);
    }

    public function testAnExistingPreheaderIsReplacedNotDuplicated(): void
    {
        $email = $this->buildEmail();
        $email->setCustomHtml('<body>'.CoreEmailSubscriber::PREHEADER_HTML_ELEMENT_BEFORE.'old'.CoreEmailSubscriber::PREHEADER_HTML_ELEMENT_AFTER.'<p>x</p></body>');
        $email->setPreheaderText('new');

        $html = $this->sent($email)['options']['json']['html'];

        $this->assertSame(1, substr_count($html, 'class="preheader"'));
        $this->assertStringContainsString('>new</div>', $html);
        $this->assertStringNotContainsString('old', $html);
    }

    public function testWithoutPreheaderTextTheHtmlIsSentAsItIs(): void
    {
        $email = $this->buildEmail();
        $email->setPreheaderText(null);

        $html = $this->sent($email)['options']['json']['html'];

        $this->assertSame($email->getCustomHtml(), $html);
        $this->assertStringNotContainsString('class="preheader"', $html);
    }

    public function testPreheaderTextWithoutABodyTagLeavesTheHtmlAlone(): void
    {
        $email = $this->buildEmail();
        $email->setCustomHtml('<p>no body</p>');
        $email->setPreheaderText('Resumo');

        $html = $this->sent($email)['options']['json']['html'];

        $this->assertSame("<p>no body</p>\n".self::FOOTER, $html);
    }
}
