<?php

declare(strict_types=1);

namespace MauticPlugin\N8nDispatchBundle\EventListener;

use Doctrine\ORM\EntityManagerInterface;
use Mautic\EmailBundle\EmailEvents;
use Mautic\EmailBundle\Entity\Email;
use Mautic\EmailBundle\Event\EmailSendEvent;
use Mautic\LeadBundle\Model\LeadModel;
use MauticPlugin\N8nDispatchBundle\Entity\EmailVariablesRepository;
use MauticPlugin\N8nDispatchBundle\Resolver\LocaleConventions;
use MauticPlugin\N8nDispatchBundle\Resolver\VariableResolver;
use MauticPlugin\N8nDispatchBundle\UnsubscribeVariable;
use Psr\Log\LoggerInterface;
use Symfony\Component\EventDispatcher\EventSubscriberInterface;

/**
 * A segment (list) Email sent by Mautic itself (the Send button, the broadcasts cron, the API) gets its {{variables}}
 * as tokens of the mailer: the plugin only resolves the values, Mautic builds and sends the Email (tracking, unsubscribe,
 * Do Not Contact, Stat). A variable with no value is an empty text.
 *
 * Priority 10, before core's BuilderSubscriber (0) adds {unsubscribe_url}: the mailer swaps the tokens in order, so our
 * {{n8ndispatch_unsubscribe_url}} lands on {unsubscribe_url}, which core then fills with the real link.
 */
class SegmentEmailVariablesSubscriber implements EventSubscriberInterface
{
    /**
     * The mapping of each Email read in this run, by Email id (a broadcast sends the same Email to thousands).
     *
     * @var array<int, array<string, array<string, mixed>>>
     */
    private array $mappings = [];

    public function __construct(
        private EmailVariablesRepository $emailVariablesRepository,
        private VariableResolver $variableResolver,
        private LeadModel $leadModel,
        private EntityManagerInterface $entityManager,
        private LoggerInterface $logger,
    ) {
    }

    /**
     * @return array<string, array{0: string, 1: int}>
     */
    public static function getSubscribedEvents(): array
    {
        return [EmailEvents::EMAIL_ON_SEND => ['onEmailSend', 10]];
    }

    public function onEmailSend(EmailSendEvent $event): void
    {
        $email  = $event->getEmail();
        $source = $event->getSource();
        $lead   = $event->getLead();
        $leadId = is_array($lead) ? (int) ($lead['id'] ?? 0) : 0;

        // Only the send of a list Email to a real contact: a campaign Email keeps its own path; a test or sample has no contact.
        if (!$email instanceof Email || 'list' !== $email->getEmailType() || !is_array($source) || !in_array($source[0] ?? null, ['email', 'api'], true) || $leadId <= 0) {
            return;
        }

        // A segment Email has no Custom Object variable: a contact can have several items and nothing says which one the Email is about.
        // One saved earlier goes out as an empty text.
        $mapping = $this->mappingOf($email);
        $values  = [];
        $mapped  = array_filter($mapping, static fn ($entry): bool => !is_array($entry) || 'custom_object' !== ($entry['source'] ?? null));

        try {
            // Nothing mapped: no contact load, only the unsubscribe token below (an Email saved with the n8n footer).
            // A Lead the caller already holds managed stays attached.
            $wasManaged = false !== $this->entityManager->getUnitOfWork()->tryGetById($leadId, \Mautic\LeadBundle\Entity\Lead::class);
            $contact    = [] === $mapped ? null : $this->leadModel->getEntity($leadId);

            if (null !== $contact) {
                $values = $this->variableResolver->resolveAll(
                    $mapped,
                    $contact,
                    $email->getLists(),
                    '<br>',
                    (string) ($email->getLanguage() ?: LocaleConventions::DEFAULT_LOCALE)
                );
                // A broadcast walks thousands of contacts: kept in memory, they would pile up.
                if (!$wasManaged) {
                    $this->entityManager->detach($contact);
                }
            }
        } catch (\Throwable $e) {
            // A failing variable never blocks the send: it goes out empty.
            $this->logger->error('N8nDispatch: segment Email '.$email->getId().' variables for contact '.$leadId.': '.$e->getMessage());
        }

        $tokens = [];

        foreach (array_keys($mapping) as $name) {
            $tokens['{{'.$name.'}}'] = (string) ($values[$name] ?? '');
        }

        $tokens[UnsubscribeVariable::TOKEN] = '{unsubscribe_url}';

        $event->addTokens($tokens);
    }

    /**
     * @return array<string, array<string, mixed>>
     */
    private function mappingOf(Email $email): array
    {
        $emailId = (int) $email->getId();

        if (!isset($this->mappings[$emailId])) {
            $decoded                  = json_decode((string) $this->emailVariablesRepository->getVariablesJsonForEmail($emailId), true);
            $this->mappings[$emailId] = is_array($decoded) ? $decoded : [];
        }

        return $this->mappings[$emailId];
    }
}
