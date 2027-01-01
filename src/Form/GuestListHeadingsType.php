<?php

declare(strict_types=1);

namespace App\Form;

use App\Service\GuestCheckIn\GuestListHeadings;
use Symfony\Component\Form\AbstractType;
use Symfony\Component\Form\Extension\Core\Type\TextType;
use Symfony\Component\Form\FormBuilderInterface;
use Symfony\Component\OptionsResolver\OptionsResolver;
use Symfony\Component\Validator\Constraints as Assert;
use Symfony\Component\Validator\Context\ExecutionContextInterface;

/** One text field per column of the guest list; an empty one keeps the default shown in it. */
final class GuestListHeadingsType extends AbstractType
{
    private const MAX_LENGTH = 100;

    public function __construct(private readonly GuestListHeadings $headings)
    {
    }

    public function buildForm(FormBuilderInterface $builder, array $options): void
    {
        foreach ($this->headings->resolve() as $column => $default) {
            $builder->add($column, TextType::class, [
                'required' => false,
                'label' => 'guest_checkin.export.column.'.$column,
                'attr' => ['maxlength' => self::MAX_LENGTH, 'placeholder' => $default],
                'constraints' => [new Assert\Length(max: self::MAX_LENGTH)],
            ]);
        }
    }

    public function configureOptions(OptionsResolver $resolver): void
    {
        $resolver->setDefaults([
            'constraints' => [new Assert\Callback($this->validateUnique(...))],
        ]);
    }

    /**
     * Two columns of the same name could not be told apart. Defaults count as well, and case
     * does not make a difference.
     *
     * @param array<string, string|null>|null $custom
     */
    private function validateUnique(?array $custom, ExecutionContextInterface $context): void
    {
        $custom ??= [];
        $headings = array_map(mb_strtolower(...), $this->headings->resolve($custom));
        $uses = array_count_values($headings);
        foreach ($headings as $column => $heading) {
            if ($uses[$heading] > 1 && '' !== trim((string) ($custom[$column] ?? ''))) {
                $context->buildViolation('guest_checkin.export.heading_duplicate')->atPath('['.$column.']')->addViolation();
            }
        }
    }
}
