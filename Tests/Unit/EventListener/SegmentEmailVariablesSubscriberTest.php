<?php

declare(strict_types=1);

namespace MauticPlugin\N8nDispatchBundle\Tests\Unit\EventListener;

use Doctrine\ORM\EntityManagerInterface;
use Doctrine\ORM\UnitOfWork;
use Mautic\EmailBundle\EmailEvents;
use Mautic\EmailBundle\Entity\Email;
use Mautic\EmailBundle\Event\EmailSendEvent;
use Mautic\LeadBundle\Entity\Lead;
use Mautic\LeadBundle\Model\LeadModel;
use MauticPlugin\N8nDispatchBundle\Entity\EmailVariablesRepository;
use MauticPlugin\N8nDispatchBundle\EventListener\SegmentEmailVariablesSubscriber;
use MauticPlugin\N8nDispatchBundle\Resolver\VariableResolver;
use MauticPlugin\N8nDispatchBundle\UnsubscribeVariable;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\MockObject\MockObject;
use PHPUnit\Framework\TestCase;
use Psr\Log\LoggerInterface;

#[Group('area:variables')]
#[Group('risk:FLUXO')]
#[Group('risk:CRITICO')]
class SegmentEmailVariablesSubscriberTest extends TestCase
{
    private EmailVariablesRepository&MockObject $repository;
    private VariableResolver&MockObject $resolver;
    private LeadModel&MockObject $leadModel;
    private EntityManagerInterface&MockObject $entityManager;
    private LoggerInterface&MockObject $logger;
    private SegmentEmailVariablesSubscriber $subscriber;

    protected function setUp(): void
    {
        $this->repository    = $this->createMock(EmailVariablesRepository::class);
        $this->resolver      = $this->createMock(VariableResolver::class);
        $this->leadModel     = $this->createMock(LeadModel::class);
        $this->entityManager = $this->createMock(EntityManagerInterface::class);
        $this->logger        = $this->createMock(LoggerInterface::class);
        $uow                 = $this->createMock(UnitOfWork::class);
        $uow->method('tryGetById')->willReturn(false);
        $this->entityManager->method('getUnitOfWork')->willReturn($uow);
        $this->subscriber = new SegmentEmailVariablesSubscriber($this->repository, $this->resolver, $this->leadModel, $this->entityManager, $this->logger);
    }

    private function email(string $type = 'list'): Email
    {
        $email = $this->createMock(Email::class);
        $email->method('getEmailType')->willReturn($type);
        $email->method('getId')->willReturn(5);
        $email->method('getLists')->willReturn([]);
        $email->method('getLanguage')->willReturn('pt_BR');

        return $email;
    }

    /**
     * @param array<string, mixed>|null $lead
     * @param array<int, mixed>|null    $source
     */
    private function event(?Email $email, ?array $lead, ?array $source = ['email', 5]): EmailSendEvent&MockObject
    {
        $event = $this->createMock(EmailSendEvent::class);
        $event->method('getEmail')->willReturn($email);
        $event->method('getLead')->willReturn($lead);
        $event->method('getSource')->willReturn($source);

        return $event;
    }

    public function testListensToTheSendEventBeforeCoreBuilder(): void
    {
        $events = SegmentEmailVariablesSubscriber::getSubscribedEvents();

        $this->assertSame(['onEmailSend', 10], $events[EmailEvents::EMAIL_ON_SEND]);
    }

    public function testListEmailGetsResolvedValuesAsTokensAndUnsubscribeLink(): void
    {
        // Arrange
        $this->repository->method('getVariablesJsonForEmail')->willReturn('{"nome":{"source":"field","field":"firstname"},"vazio":{"source":"field","field":"x"}}');
        $this->leadModel->method('getEntity')->willReturn(new Lead());
        $this->resolver->method('resolveAll')->willReturn(['nome' => 'Ana']);
        $event = $this->event($this->email(), ['id' => 9]);

        // Act
        $event->expects($this->once())->method('addTokens')->with([
            '{{nome}}'                 => 'Ana',
            '{{vazio}}'                => '',
            UnsubscribeVariable::TOKEN => '{unsubscribe_url}',
        ]);
        $this->subscriber->onEmailSend($event);

        // Assert: the expectation above
    }

    public function testCampaignEmailIsLeftAlone(): void
    {
        $event = $this->event($this->email('template'), ['id' => 9]);
        $event->expects($this->never())->method('addTokens');

        $this->subscriber->onEmailSend($event);
    }

    public function testSampleSendWithoutContactIsLeftAlone(): void
    {
        $event = $this->event($this->email(), ['id' => 0]);
        $event->expects($this->never())->method('addTokens');

        $this->subscriber->onEmailSend($event);
    }

    public function testCustomObjectVariableGoesOutEmptyAndIsNeverResolved(): void
    {
        // Arrange
        $this->repository->method('getVariablesJsonForEmail')->willReturn('{"co":{"source":"custom_object","customObject":"a","customObjectField":"b"}}');
        $this->leadModel->expects($this->never())->method('getEntity');
        $this->resolver->expects($this->never())->method('resolveAll');
        $event = $this->event($this->email(), ['id' => 9]);

        // Act + Assert
        $event->expects($this->once())->method('addTokens')->with(['{{co}}' => '', UnsubscribeVariable::TOKEN => '{unsubscribe_url}']);
        $this->subscriber->onEmailSend($event);
    }

    public function testFailingResolverStillSendsWithEmptyValuesAndLogsError(): void
    {
        // Arrange
        $this->repository->method('getVariablesJsonForEmail')->willReturn('{"nome":{"source":"field","field":"firstname"}}');
        $this->leadModel->method('getEntity')->willReturn(new Lead());
        $this->resolver->method('resolveAll')->willThrowException(new \RuntimeException('boom'));
        $this->logger->expects($this->once())->method('error');
        $event = $this->event($this->email(), ['id' => 9]);

        // Act + Assert
        $event->expects($this->once())->method('addTokens')->with(['{{nome}}' => '', UnsubscribeVariable::TOKEN => '{unsubscribe_url}']);
        $this->subscriber->onEmailSend($event);
    }
}
