<?php

declare(strict_types=1);

namespace MauticPlugin\N8nDispatchBundle;

final class N8nDispatchEvents
{
    /**
     * Fired when a contact reaches the "Send Email (N8N)" campaign
     * action — see EventListener/CampaignTriggerSubscriber.php.
     */
    public const ON_CAMPAIGN_TRIGGER_EMAIL_SEND = 'mautic.n8ndispatch.on_campaign_trigger_email_send';

    /**
     * Fired when a contact reaches the "Send SMS (N8N)" campaign
     * action — see EventListener/SmsCampaignTriggerSubscriber.php.
     */
    public const ON_CAMPAIGN_TRIGGER_SMS_SEND = 'mautic.n8ndispatch.on_campaign_trigger_sms_send';

    /**
     * Fired when a contact reaches the "Send HSM (N8N)" campaign
     * action — see EventListener/HsmCampaignTriggerSubscriber.php.
     */
    public const ON_CAMPAIGN_TRIGGER_HSM_SEND = 'mautic.n8ndispatch.on_campaign_trigger_hsm_send';

    /**
     * Fired when the DialogHSM accepted a send made through the provider gateway: the first send of a campaign HSM and
     * a resend alike (see Service/Provider/Dialog/DialogHsmGateway.php). The subject is the HsmSendRequest. It fires
     * BEFORE the caller persists the campaign log: a listener must not flush or close the shared EntityManager.
     *
     * Arguments: contact_id (int), phone (string), wamid (?string, null when the provider gave none), template (string),
     * number_id (int), campaign_id (?int), campaign_event_id (?int), log_id (?int, the LeadEventLog of the send, null
     * if unknown), resend (bool, true: accepted resend of a log whose first send was refused; Mirror must register the
     * parent event on it as well).
     */
    public const ON_PROVIDER_HSM_SENT = 'mautic.n8ndispatch.on_provider_hsm_sent';
}
