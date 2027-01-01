<?php

declare(strict_types=1);

namespace App\Service\GuestCheckIn;

use Symfony\Component\DependencyInjection\Attribute\Autowire;
use Symfony\Contracts\Translation\TranslatorInterface;

/**
 * Column headings of the guest list file. Systems that import it find their columns by name and
 * each expects its own, so the check-in settings can replace every heading.
 *
 * The defaults are in the language of the installation, not of the user: the file must not
 * change with whoever downloads it.
 */
final readonly class GuestListHeadings
{
    /** The columns in the order of the file. */
    public const COLUMNS = [
        'group', 'firstname', 'lastname', 'company', 'street', 'house_number', 'zip', 'city',
        'country', 'nationality', 'email', 'birthday', 'arrival', 'departure', 'persons',
    ];

    public function __construct(
        private TranslatorInterface $translator,
        #[Autowire('%kernel.default_locale%')]
        private string $defaultLocale,
    ) {
    }

    /**
     * @param array<string, string|null> $custom headings of the settings keyed by column; blank
     *                                           ones and missing ones keep the default
     *
     * @return array<string, string> keyed by column, in the order of the file
     */
    public function resolve(array $custom = []): array
    {
        $headings = [];
        foreach (self::COLUMNS as $column) {
            $heading = trim((string) ($custom[$column] ?? ''));
            $headings[$column] = '' !== $heading
                ? $heading
                : $this->translator->trans('guest_checkin.export.column.'.$column, [], null, $this->defaultLocale);
        }

        return $headings;
    }
}
