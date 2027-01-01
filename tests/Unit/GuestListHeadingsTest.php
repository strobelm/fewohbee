<?php

declare(strict_types=1);

namespace App\Tests\Unit;

use App\Entity\GuestCheckInConfig;
use App\Service\GuestCheckIn\GuestListHeadings;
use PHPUnit\Framework\TestCase;
use Symfony\Contracts\Translation\TranslatorInterface;

final class GuestListHeadingsTest extends TestCase
{
    public function testCustomHeadingsReplaceTheDefaultsAndKeepTheOrderOfTheFile(): void
    {
        $headings = $this->headings()->resolve(['birthday' => ' Geburt ', 'group' => 'ID', 'zip' => ' ', 'unknown' => 'X']);

        self::assertSame(GuestListHeadings::COLUMNS, array_keys($headings));
        self::assertSame('ID', $headings['group']);
        self::assertSame('Geburt', $headings['birthday']);
        self::assertSame('de:guest_checkin.export.column.zip', $headings['zip'], 'The default is in the language of the installation.');
    }

    public function testTheSettingsKeepOnlyHeadingsThatReplaceADefault(): void
    {
        $config = (new GuestCheckInConfig())->setGuestListHeadings(['group' => ' 0 ', 'zip' => ' ', 'city' => null]);

        self::assertSame(['group' => '0'], $config->getGuestListHeadings());
        self::assertSame([], $config->setGuestListHeadings(['group' => ''])->getGuestListHeadings());
    }

    private function headings(): GuestListHeadings
    {
        $translator = $this->createStub(TranslatorInterface::class);
        $translator->method('trans')->willReturnCallback(static fn (string $id, array $parameters, ?string $domain, ?string $locale): string => $locale.':'.$id);

        return new GuestListHeadings($translator, 'de');
    }
}
