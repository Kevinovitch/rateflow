<?php

declare(strict_types=1);

namespace App\UI\Web\Form;

use App\Application\Currency\CurrencyView;
use Symfony\Component\Form\AbstractType;
use Symfony\Component\Form\Extension\Core\Type\ChoiceType;
use Symfony\Component\Form\Extension\Core\Type\TextType;
use Symfony\Component\Form\FormBuilderInterface;
use Symfony\Component\OptionsResolver\OptionsResolver;

/**
 * Formulaire de conversion du front (RFL-27), protégé par un jeton CSRF (config/packages/csrf.yaml).
 *
 * Montant en champ texte, jamais en champ nombre (NumberType le lirait en float). Source et cible
 * proposent les devises de l'option « currencies », celles de la query ListCurrencies.
 *
 * @extends AbstractType<ConversionData>
 */
final class ConversionType extends AbstractType
{
    public const string UNAVAILABLE_CURRENCY = 'Cette devise n\'est pas disponible pour la conversion.';

    public function buildForm(FormBuilderInterface $builder, array $options): void
    {
        /** @var list<CurrencyView> $currencies */
        $currencies = $options['currencies'];
        $choices = [];
        foreach ($currencies as $currency) {
            $choices[$currency->code . ' — ' . $currency->name] = $currency->code;
        }

        $builder
            ->add('amount', TextType::class, [
                'label' => 'Montant',
                // Champ vide : chaîne vide plutôt que null, refusée par NotBlank
                'empty_data' => '',
                'help' => 'Par exemple 100 ou 12,50.',
                'attr' => ['inputmode' => 'decimal', 'autocomplete' => 'off'],
            ])
            ->add('source', ChoiceType::class, [
                'label' => 'Devise source',
                'choices' => $choices,
                'invalid_message' => self::UNAVAILABLE_CURRENCY,
                'attr' => ['data-swap-target' => 'source'],
            ])
            ->add('target', ChoiceType::class, [
                'label' => 'Devise cible',
                'choices' => $choices,
                'invalid_message' => self::UNAVAILABLE_CURRENCY,
                'attr' => ['data-swap-target' => 'target'],
            ]);
    }

    public function configureOptions(OptionsResolver $resolver): void
    {
        $resolver->setDefaults([
            'data_class' => ConversionData::class,
            // Libellés écrits en français : rien à traduire (les messages d'erreur le sont par le validateur)
            'translation_domain' => false,
            'attr' => ['data-controller' => 'swap'],
        ]);
        $resolver->setRequired('currencies');
        $resolver->setAllowedTypes('currencies', CurrencyView::class . '[]');
    }
}
