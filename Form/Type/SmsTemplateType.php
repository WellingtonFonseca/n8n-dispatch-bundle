<?php

declare(strict_types=1);

namespace MauticPlugin\N8nDispatchBundle\Form\Type;

use Mautic\CoreBundle\Form\EventListener\CleanFormSubscriber;
use Mautic\CoreBundle\Form\EventListener\FormExitSubscriber;
use Mautic\CoreBundle\Form\Type\FormButtonsType;
use Mautic\CoreBundle\Form\Type\YesNoButtonGroupType;
use MauticPlugin\N8nDispatchBundle\Entity\SmsTemplate;
use MauticPlugin\N8nDispatchBundle\Service\Provider\SmsProviderPolicy;
use Symfony\Component\Form\AbstractType;
use Symfony\Component\Form\Extension\Core\Type\ChoiceType;
use Symfony\Component\Form\Extension\Core\Type\HiddenType;
use Symfony\Component\Form\Extension\Core\Type\LocaleType;
use Symfony\Component\Form\Extension\Core\Type\TextareaType;
use Symfony\Component\Form\Extension\Core\Type\TextType;
use Symfony\Component\Form\FormBuilderInterface;
use Symfony\Component\Form\FormError;
use Symfony\Component\Form\FormEvent;
use Symfony\Component\Form\FormEvents;
use Symfony\Component\OptionsResolver\OptionsResolver;
use Symfony\Contracts\Translation\TranslatorInterface;

/**
 * Create/edit form for an SmsTemplate. 'text' and 'variablesJson' are
 * wired exactly like they used to be on the SMS Campaign Action's own
 * form (same JS callbacks, same hidden-field class), so
 * Assets/js/campaign-sms-dispatch.js renders the variable-source rows
 * here without any changes of its own.
 *
 * @extends AbstractType<SmsTemplate>
 */
class SmsTemplateType extends AbstractType
{
    public function __construct(
        private readonly SmsProviderPolicy $providerPolicy,
        private readonly TranslatorInterface $translator,
    ) {
    }

    public function buildForm(FormBuilderInterface $builder, array $options): void
    {
        // 'text' and 'variablesJson' are kept 'raw': any field not listed
        // here gets InputHelper's default tag-stripping filter, which could
        // alter a message that legitimately contains '<' or '&' (it's
        // only ever sent as an SMS body, never rendered as HTML) or the
        // JSON blob the variable rows write into the hidden field.
        $builder->addEventSubscriber(new CleanFormSubscriber([
            'description'   => 'html',
            'text'          => 'raw',
            'variablesJson' => 'raw',
        ]));
        $builder->addEventSubscriber(new FormExitSubscriber('n8ndispatch.smstemplate', $options));

        // Same field as the Email editor's language (EmailBundle's EmailType):
        // picks how dates and decimals are formatted in this template's
        // variables, see Resolver/LocaleConventions.php.
        $builder->add('language', LocaleType::class, [
            'label'      => 'mautic.core.language',
            'label_attr' => ['class' => 'control-label'],
            'attr'       => ['class' => 'form-control'],
            'required'   => true,
        ]);

        $builder->add('name', TextType::class, [
            'label'      => 'mautic.core.name',
            'label_attr' => ['class' => 'control-label'],
            'attr'       => ['class' => 'form-control'],
        ]);

        $builder->add('description', TextareaType::class, [
            'label'      => 'mautic.core.description',
            'label_attr' => ['class' => 'control-label'],
            'attr'       => ['class' => 'form-control'],
            'required'   => false,
        ]);

        $template = ($options['data'] ?? null) instanceof SmsTemplate ? $options['data'] : new SmsTemplate();

        // How the template is sent. Infobip is offered only when its plugin can send (or the template is already on it), see
        // Service/Provider/SmsProviderPolicy.php; the Router select is shown by this choice.
        $builder->add('provider', ChoiceType::class, [
            'label'      => 'mautic.n8ndispatch.smstemplate.provider.label',
            'label_attr' => ['class' => 'control-label'],
            'choices'    => $this->providerPolicy->providerChoices($template->getProvider()),
            // A post without the field (a script, an old form) is a template sent through n8n, as before.
            'empty_data' => SmsTemplate::PROVIDER_N8N,
            'attr'       => [
                'class'                => 'form-control',
                'onchange'             => 'Mautic.n8nDispatchOnSmsProviderChange(this)',
                'data-onload-callback' => 'n8nDispatchOnSmsProviderChange',
            ],
        ]);

        // The Router: a published number of the Infobip plugin, picked by name. The id is what is saved.
        $builder->add('infobipNumberId', ChoiceType::class, [
            'label'                     => 'mautic.n8ndispatch.smstemplate.infobip_number.label',
            'label_attr'                => ['class' => 'control-label'],
            'choices'                   => $this->providerPolicy->numberChoices(
                $template->getInfobipNumberId(),
                $this->translator->trans('mautic.n8ndispatch.smstemplate.infobip_number.missing')
            ),
            'choice_translation_domain' => false,
            'placeholder'               => 'mautic.n8ndispatch.smstemplate.infobip_number.placeholder',
            'required'                  => false,
            'attr'                      => ['class' => 'form-control'],
        ]);

        // What only the Infobip plugin knows (is it there, is the number still published): checked after the submit, where the gateway is available.
        $builder->addEventListener(FormEvents::POST_SUBMIT, function (FormEvent $event): void {
            $submitted = $event->getData();

            if (!$submitted instanceof SmsTemplate) {
                return;
            }

            // The Router means nothing to a template sent through n8n: whatever it held is dropped.
            if (!$submitted->usesInfobip()) {
                $submitted->setInfobipNumberId(null);
            }

            $problem = $this->providerPolicy->problem($submitted->getProvider(), $submitted->getInfobipNumberId());

            if (null !== $problem) {
                $event->getForm()->get($problem[0])->addError(new FormError($this->translator->trans($problem[1], [], 'validators')));
            }
        });

        $builder->add('text', TextareaType::class, [
            'label'      => 'mautic.n8ndispatch.campaign.event.sms.text',
            'label_attr' => ['class' => 'control-label'],
            'attr'       => [
                'class'                => 'form-control',
                'rows'                 => 5,
                'onkeyup'              => 'Mautic.n8nDispatchOnSmsTextChange(this)',
                'onchange'             => 'Mautic.n8nDispatchOnSmsTextChange(this)',
                'data-onload-callback' => 'n8nDispatchInitSmsVariables',
            ],
        ]);

        $builder->add('variablesJson', HiddenType::class, [
            'required' => false,
            'attr'     => ['class' => 'n8ndispatch-variables-json'],
        ]);

        $builder->add('isPublished', YesNoButtonGroupType::class, [
            'label' => 'mautic.core.form.available',
            'data'  => ($options['data'] ?? null) instanceof SmsTemplate ? $options['data']->isPublished(false) : true,
        ]);

        $builder->add('buttons', FormButtonsType::class);

        if (!empty($options['action'])) {
            $builder->setAction($options['action']);
        }
    }

    public function configureOptions(OptionsResolver $resolver): void
    {
        $resolver->setDefaults(['data_class' => SmsTemplate::class]);
    }

    public function getBlockPrefix(): string
    {
        return 'n8ndispatch_sms_template';
    }
}
