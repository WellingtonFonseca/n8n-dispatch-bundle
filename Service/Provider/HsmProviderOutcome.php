<?php

declare(strict_types=1);

namespace MauticPlugin\N8nDispatchBundle\Service\Provider;

use MauticPlugin\N8nDispatchBundle\Entity\HsmTemplate;
use MauticPlugin\N8nDispatchBundle\Entity\SmsTemplate;

/**
 * What the log of an HSM or SMS step says about a message handed to another plugin (its 'n8ndispatch' card, written by
 * HsmCampaignTriggerSubscriber or SmsCampaignTriggerSubscriber; modes dialoghsm and infobip): whether it is one, and how our part ended. Nothing here reads that plugin: what happens to the
 * message after it accepted it is its own to show.
 */
final class HsmProviderOutcome
{
    public const SENT   = 'sent';
    public const FAILED = 'failed';

    /**
     * @param array<string, mixed> $metadata the metadata of the campaign log
     */
    public static function isProviderDispatch(array $metadata): bool
    {
        $card = $metadata['n8ndispatch'] ?? null;

        return is_array($card) && in_array($card['mode'] ?? null, [HsmTemplate::PROVIDER_DIALOGHSM, SmsTemplate::PROVIDER_INFOBIP], true);
    }

    /**
     * 'sent' when the other plugin took the message, 'failed' when it refused it, null when nothing was sent (a test or a paused
     * step) or the log is not a dispatch through a provider.
     *
     * @param array<string, mixed> $metadata
     */
    public static function outcomeOf(array $metadata): ?string
    {
        if (!self::isProviderDispatch($metadata)) {
            return null;
        }

        $outcome = $metadata['n8ndispatch']['outcome'] ?? null;

        return in_array($outcome, [self::SENT, self::FAILED], true) ? $outcome : null;
    }

    /** A message is shown as the provider answered at send time; delivery reports are the provider plugin's business. */
    public static function shownOutcomeOf(array $metadata): ?string
    {
        return self::outcomeOf($metadata);
    }

    /**
     * Resend is open only for a message the provider refused at send time.
     *
     * @param array<string, mixed> $metadata
     */
    public static function canResend(array $metadata): bool
    {
        return self::FAILED === self::outcomeOf($metadata);
    }

    /**
     * What the log keeps of a message handed to the provider: the request as the body and, once it was sent, the answer.
     *
     * @return array<string, mixed>
     */
    public static function card(HsmSendRequest $request, string $status, ?HsmSendResult $result): array
    {
        $card = ['mode' => HsmTemplate::PROVIDER_DIALOGHSM, 'status' => $status, 'request' => $request->toArray()];

        if (null !== $result) {
            $card += ['outcome' => $result->accepted ? self::SENT : self::FAILED, 'wamid' => $result->wamid, 'result' => $result->toArray()];
        }

        return $card;
    }

    /**
     * What the log keeps of an SMS handed to the provider: the request as the body and, once it was sent, the answer.
     *
     * @return array<string, mixed>
     */
    public static function smsCard(SmsSendRequest $request, string $status, ?SmsSendResult $result): array
    {
        $card = ['mode' => SmsTemplate::PROVIDER_INFOBIP, 'status' => $status, 'request' => $request->toArray()];

        if (null !== $result) {
            $card += ['outcome' => $result->accepted ? self::SENT : self::FAILED, 'message_id' => $result->messageId, 'result' => $result->toArray()];
        }

        return $card;
    }

    /**
     * The metadata of the log after a resend: the new card in place of the old one, the failure marks of the first send gone,
     * the note (who resent it and when) kept so the card says it; a refused resend marks the log failed again.
     *
     * @param array<string, mixed> $old
     *
     * @return array<string, mixed>
     */
    public static function metadataAfterResend(array $old, HsmSendRequest $request, HsmSendResult $result, string $note): array
    {
        return self::afterResend($old, self::card($request, 'production', $result), $result->accepted, (string) $result->error, $note);
    }

    /**
     * Same as metadataAfterResend() for an SMS.
     *
     * @param array<string, mixed> $old
     *
     * @return array<string, mixed>
     */
    public static function smsMetadataAfterResend(array $old, SmsSendRequest $request, SmsSendResult $result, string $note): array
    {
        return self::afterResend($old, self::smsCard($request, 'production', $result), $result->accepted, (string) $result->error, $note);
    }

    /**
     * @param array<string, mixed> $old
     * @param array<string, mixed> $card
     *
     * @return array<string, mixed>
     */
    private static function afterResend(array $old, array $card, bool $accepted, string $error, string $note): array
    {
        $new = array_diff_key($old, array_flip(['errors', 'failed', 'reason', 'n8ndispatch_resend']));

        $new['n8ndispatch']        = $card;
        $new['n8ndispatch_resend'] = $note;

        if (!$accepted) {
            $new['failed'] = 1;
            $new['reason'] = $error;
        }

        return $new;
    }
}
