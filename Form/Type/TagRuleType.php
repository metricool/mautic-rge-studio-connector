<?php

declare(strict_types=1);

namespace MauticPlugin\RgeStudioConnectorBundle\Form\Type;

use Mautic\CoreBundle\Form\Type\FormButtonsType;
use Mautic\LeadBundle\Helper\FormFieldHelper;
use MauticPlugin\RgeStudioConnectorBundle\Entity\TagRule;
use Symfony\Component\Form\AbstractType;
use Symfony\Component\Form\Extension\Core\Type\ChoiceType;
use Symfony\Component\Form\Extension\Core\Type\EmailType;
use Symfony\Component\Form\Extension\Core\Type\TextType;
use Symfony\Component\Form\FormBuilderInterface;
use Symfony\Component\OptionsResolver\OptionsResolver;
use Symfony\Component\Validator\Constraints\Callback;
use Symfony\Component\Validator\Constraints\Email;
use Symfony\Component\Validator\Constraints\Length;
use Symfony\Component\Validator\Constraints\NotBlank;
use Symfony\Component\Validator\Constraints\Regex;
use Symfony\Component\Validator\Context\ExecutionContextInterface;

/**
 * @extends AbstractType<TagRule>
 */
final class TagRuleType extends AbstractType
{
    /**
     * Add the rule fields and the form buttons.
     *
     * @param FormBuilderInterface<TagRule|null> $builder Form builder
     * @param array<string, mixed>               $options Form options, with category_choices
     *
     * @return void
     */
    public function buildForm(FormBuilderInterface $builder, array $options): void
    {
        $builder->add('tag', TextType::class, [
            'label'       => 'mautic.rgestudio.tagrules.tag',
            'label_attr'  => ['class' => 'control-label'],
            'attr'        => ['class' => 'form-control', 'tooltip' => 'mautic.rgestudio.tagrules.tag.help'],
            'constraints' => [
                new NotBlank(message: 'Enter the design tag.'),
                new Length(max: 191),
                new Regex(pattern: '/,/', match: false, message: 'A tag cannot hold a comma, because RGE Studio separates tags with commas.'),
            ],
        ]);

        $builder->add('language', ChoiceType::class, [
            'label'       => 'mautic.rgestudio.tagrules.language',
            'label_attr'  => ['class' => 'control-label'],
            'attr'        => ['class' => 'form-control', 'tooltip' => 'mautic.rgestudio.tagrules.language.help'],
            'choices'     => FormFieldHelper::getLocaleChoices(),
            'placeholder' => 'mautic.rgestudio.tagrules.language.any',
            'required'    => false,
        ]);

        $this->addText($builder, 'fromName', 'mautic.rgestudio.tagrules.from_name', false);
        $this->addText($builder, 'fromAddress', 'mautic.rgestudio.tagrules.from_address', true);
        $this->addText($builder, 'replyToAddress', 'mautic.rgestudio.tagrules.reply_to_address', true);

        $builder->add('categoryId', ChoiceType::class, [
            'label'       => 'mautic.rgestudio.tagrules.category',
            'label_attr'  => ['class' => 'control-label'],
            'attr'        => ['class' => 'form-control'],
            'choices'     => $options['category_choices'],
            'placeholder' => 'mautic.rgestudio.tagrules.category.none',
            'required'    => false,
        ]);

        $builder->add('buttons', FormButtonsType::class, ['apply_text' => false]);
    }

    /**
     * Rule data class, the categories to offer, and the check that a rule gives at least one setting.
     *
     * @param OptionsResolver $resolver Options resolver
     *
     * @return void
     */
    public function configureOptions(OptionsResolver $resolver): void
    {
        $resolver->setDefaults([
            'data_class'       => TagRule::class,
            'category_choices' => [],
            'constraints'      => [new Callback(callback: [self::class, 'checkHasSetting'])],
        ]);
        $resolver->setAllowedTypes('category_choices', 'array');
    }

    /**
     * Report a rule that gives no setting at all.
     *
     * @param mixed                     $rule    Rule from the form
     * @param ExecutionContextInterface $context Validation context
     *
     * @return void
     */
    public static function checkHasSetting(mixed $rule, ExecutionContextInterface $context): void
    {
        if ($rule instanceof TagRule && !$rule->hasSetting()) {
            $context->buildViolation('Give at least one setting: a From name, a From address, a Reply-To address or a category.')->addViolation();
        }
    }

    /**
     * Add one optional text or address field of at most 255 characters.
     *
     * @param FormBuilderInterface<TagRule|null> $builder   Form builder
     * @param string                             $name      Field name
     * @param string                             $label     Label translation key
     * @param bool                               $isAddress Whether the field holds an email address
     *
     * @return void
     */
    private function addText(FormBuilderInterface $builder, string $name, string $label, bool $isAddress): void
    {
        $constraints = [new Length(max: 255)];
        if ($isAddress) {
            $constraints[] = new Email(mode: Email::VALIDATION_MODE_HTML5);
        }

        $builder->add($name, $isAddress ? EmailType::class : TextType::class, [
            'label'       => $label,
            'label_attr'  => ['class' => 'control-label'],
            'attr'        => ['class' => 'form-control'],
            'required'    => false,
            'constraints' => $constraints,
        ]);
    }
}
