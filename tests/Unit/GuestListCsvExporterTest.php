<?php

declare(strict_types=1);

namespace App\Tests\Unit;

use App\Entity\Customer;
use App\Entity\CustomerAddresses;
use App\Entity\Reservation;
use App\Service\GuestCheckIn\GuestListCsvExporter;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class GuestListCsvExporterTest extends TestCase
{
    public function testWritesOneRowPerGuestWithTheMainGuestFirst(): void
    {
        $booker = $this->guest('Ludwig', 'Weber', $this->address('Musterstraße 8', 'ludwig@example.com'));
        $booker->setBirthday(new \DateTime('1970-01-31'));
        $booker->setNationality('DE');
        $child = $this->guest('Mia', 'Weber');

        $rows = $this->export([$this->stay(7, $booker, [$child, $booker], 3)]);

        self::assertCount(3, $rows);
        self::assertSame(['Gruppe'], $rows[0]);
        self::assertSame(['7', 'Ludwig', 'Weber', '', 'Musterstraße', '8', '87480', 'Weitnau', 'DE', 'DE', 'ludwig@example.com', '31.01.1970', '05.02.2027', '08.02.2027', '3'], $rows[1]);
        self::assertSame(['7', 'Mia', 'Weber', '', '', '', '', '', '', '', '', '', '05.02.2027', '08.02.2027', '3'], $rows[2]);
    }

    public function testStartsWithAByteOrderMarkAndEndsLinesForImports(): void
    {
        $csv = (new GuestListCsvExporter())->export([], ['group' => 'Gruppe', 'firstname' => 'Vorname']);

        self::assertStringStartsWith("\u{FEFF}Gruppe;Vorname\r\n", $csv);
        self::assertStringEndsWith("\r\n", $csv);
    }

    public function testAnEmailAddressAppearsOncePerFile(): void
    {
        $booker = $this->guest('Ludwig', 'Weber', $this->address('Weg 1', 'ludwig@example.com'));
        $partner = $this->guest('Eva', 'Weber', $this->address('Weg 1', 'eva@example.com'));
        $other = $this->guest('Max', 'Weber', $this->address('Weg 1', 'Ludwig@Example.com'));

        $rows = $this->export([$this->stay(1, $booker, [$booker, $partner]), $this->stay(2, $booker, [$other])]);

        self::assertSame(['ludwig@example.com', '', ''], array_column(array_slice($rows, 1), 10));
    }

    public function testListsTheBookerWhileNoGuestIsRecordedAndSkipsStaysWithoutNames(): void
    {
        $rows = $this->export([
            $this->stay(1, $this->guest('Ludwig', 'Weber'), []),
            $this->stay(2, null, []),
            $this->stay(3, $this->guest('', ''), []),
        ]);

        self::assertSame(['1'], array_column(array_slice($rows, 1), 0));
    }

    public function testTakesThePrivateAddressAndTheCompanyOfTheBusinessOne(): void
    {
        $business = $this->address('Werkstraße 1')->setType('CUSTOMER_ADDRESS_TYPE_BUSINESS')->setCompany('Muster GmbH');
        $guest = $this->guest('Ludwig', 'Weber', $business);
        $guest->addCustomerAddress($this->address('Heimweg 2'));

        $rows = $this->export([$this->stay(1, $guest, [$guest])]);

        self::assertSame(['Muster GmbH', 'Heimweg', '2'], array_slice($rows[1], 3, 3));
    }

    public function testLeavesOutThePlaceholderOfDeletedGuests(): void
    {
        $anonymous = $this->guest('Anonym', 'Anonym');
        $anonymous->setId(1);

        $rows = $this->export([
            $this->stay(1, $anonymous, [$anonymous]),
            $this->stay(2, $anonymous, [$anonymous, $this->guest('Eva', 'Weber', $this->address('Weg 1', 'eva@example.com'))]),
        ]);

        self::assertSame(['Eva'], array_column(array_slice($rows, 1), 1));
        self::assertSame('eva@example.com', $rows[1][10]);
    }

    public function testValuesCannotRunAsSpreadsheetFormulas(): void
    {
        $guest = $this->guest('=HYPERLINK("http://example.com")', '@SUM(1)');

        $rows = $this->export([$this->stay(1, $guest, [$guest])]);

        self::assertSame(['\'=HYPERLINK("http://example.com")', "'@SUM(1)"], array_slice($rows[1], 1, 2));
    }

    #[DataProvider('streets')]
    public function testSplitsTheHouseNumber(string $address, string $street, string $number): void
    {
        $guest = $this->guest('Ludwig', 'Weber', $this->address($address));

        $rows = $this->export([$this->stay(1, $guest, [$guest])]);

        self::assertSame([$street, $number], array_slice($rows[1], 4, 2));
    }

    /** @return iterable<string, array{string, string, string}> */
    public static function streets(): iterable
    {
        yield 'plain' => ['Musterstraße 8', 'Musterstraße', '8'];
        yield 'letter' => ['Am Bach 12 a', 'Am Bach', '12 a'];
        yield 'letter attached' => ['Am Bach 12b', 'Am Bach', '12b'];
        yield 'range' => ['Ring 3-5', 'Ring', '3-5'];
        yield 'part' => ['Weg 7/2', 'Weg', '7/2'];
        yield 'number in the name' => ['Straße des 17. Juni 135', 'Straße des 17. Juni', '135'];
        yield 'no number' => ['Dorfplatz', 'Dorfplatz', ''];
        yield 'number first' => ['12 Main Street', '12 Main Street', ''];
        yield 'block' => ['Q5', 'Q5', ''];
        yield 'only a number' => ['12', '12', ''];
        yield 'empty' => ['', '', ''];
    }

    /**
     * @param list<Reservation> $stays
     *
     * @return list<list<string|null>>
     */
    private function export(array $stays): array
    {
        $lines = explode("\r\n", rtrim(substr((new GuestListCsvExporter())->export($stays, ['group' => 'Gruppe']), 3), "\r\n"));

        return array_map(static fn (string $line): array => str_getcsv($line, ';', '"', ''), $lines);
    }

    /** @param list<Customer> $guests */
    private function stay(int $id, ?Customer $booker, array $guests, int $persons = 1): Reservation
    {
        $stay = new Reservation();
        $stay->setId($id);
        $stay->setPersons($persons);
        $stay->setStartDate(new \DateTime('2027-02-05'));
        $stay->setEndDate(new \DateTime('2027-02-08'));
        $stay->setBooker($booker);
        foreach ($guests as $guest) {
            $stay->addCustomer($guest);
        }

        return $stay;
    }

    private function guest(string $firstname, string $lastname, ?CustomerAddresses $address = null): Customer
    {
        $guest = new Customer();
        $guest->setFirstname($firstname);
        $guest->setLastname($lastname);
        if (null !== $address) {
            $guest->addCustomerAddress($address);
        }

        return $guest;
    }

    private function address(string $street, ?string $email = null): CustomerAddresses
    {
        return (new CustomerAddresses())->setType('CUSTOMER_ADDRESS_TYPE_PRIVATE')
            ->setAddress($street)->setZip('87480')->setCity('Weitnau')->setCountry('DE')->setEmail($email);
    }
}
