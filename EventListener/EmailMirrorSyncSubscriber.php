<?php

declare(strict_types=1);

namespace MauticPlugin\N8nDispatchBundle\EventListener;

use Doctrine\ORM\EntityManagerInterface;
use Mautic\CoreBundle\Helper\UserHelper;
use Mautic\EmailBundle\EmailEvents;
use Mautic\EmailBundle\Entity\Email;
use Mautic\EmailBundle\Event\EmailEvent;
use MauticPlugin\N8nDispatchBundle\Entity\EmailVariables;
use MauticPlugin\N8nDispatchBundle\Entity\EmailVariablesRepository;
use MauticPlugin\N8nDispatchBundle\Entity\MirrorSyncState;
use MauticPlugin\N8nDispatchBundle\Service\MirrorSendSwitch;
use MauticPlugin\N8nDispatchBundle\Service\MirrorSync;
use MauticPlugin\N8nDispatchBundle\Service\MirrorSyncPayload;
use Symfony\Component\EventDispatcher\EventSubscriberInterface;

/**
 * Every Email save (UI or API) is sent to Mirror through the webhook (MirrorSync). It runs after the save, so a
 * failure never blocks it: the result is recorded and the resync job sends the Email again later. The switch
 * (MirrorSendSwitch) off turns it off.
 */
class EmailMirrorSyncSubscriber implements EventSubscriberInterface
{
    public function __construct(
        private MirrorSync $mirrorSync,
        private MirrorSyncPayload $payload,
        private UserHelper $userHelper,
        private EntityManagerInterface $entityManager,
        private MirrorSendSwitch $sendSwitch,
        private EmailVariablesRepository $emailVariablesRepository,
    ) {
    }

    /**
     * @return array<string, array{0: string, 1: int}>
     */
    public static function getSubscribedEvents(): array
    {
        return [
            // Priority -10: after EmailProviderSaveSubscriber (10) wrote the "Enviar por" of this save, so a switch is respected.
            EmailEvents::EMAIL_POST_SAVE => ['onEmailPostSave', -10],
        ];
    }

    public function onEmailPostSave(EmailEvent $event): void
    {
        // Before isConfigured(): an instance with the switch off logs nothing on save.
        if (!$this->sendSwitch->isOn() || !$this->mirrorSync->isConfigured()) {
            return;
        }

        $email = $event->getEmail();

        // Sent through Mautic: the dispatch leaves from Mautic itself, so nothing goes to the webhook. The footer is not
        // persisted either: only the n8n payload needs it (it is added in memory there).
        if (EmailVariables::PROVIDER_MAUTIC === $this->emailVariablesRepository->getProviderForEmail((int) $email->getId())) {
            return;
        }

        $fields = $this->payload->fieldsOf($email);

        // The payload adds the same footer in memory, so $fields read before the persist give the same HTML and hash.
        if ($this->payload->hasContent($fields)) {
            $this->persistUnsubscribeFooter($email);
        }

        $this->mirrorSync->sync(
            (int) $email->getId(),
            $fields,
            $this->userHelper->getUser(true)?->getEmail(),
            MirrorSyncState::SOURCE_SAVE,
            new \DateTimeImmutable()
        );
    }

    /**
     * Saves the footer into customHtml, so Mautic's editor, preview and the dispatch snapshot have it too. Only when
     * the HTML changes. flush() on the EntityManager, not EmailModel::saveEntity(), so this event does not run again.
     */
    private function persistUnsubscribeFooter(Email $email): void
    {
        $html        = (string) $email->getCustomHtml();
        $updatedHtml = $this->payload->withFooter($html);

        if ($updatedHtml === $html) {
            return;
        }

        $email->setCustomHtml($updatedHtml);

        // Mautic entities use DEFERRED_EXPLICIT change tracking: without this, flush() writes nothing and says nothing.
        $this->entityManager->getUnitOfWork()->scheduleForDirtyCheck($email);
        $this->entityManager->flush();
    }
}
