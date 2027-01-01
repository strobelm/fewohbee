<?php

declare(strict_types=1);

namespace App\Service\GuestCheckIn;

use App\Entity\Customer;
use App\Entity\CustomerAddresses;
use App\Entity\Reservation;

/**
 * Writes the guests of stays as CSV, one row per guest, for other systems and spreadsheets. Rows
 * of one stay share the group number and start with the main guest. The ID document is left out
 * on purpose. Which stays go in is up to GuestListExportService.
 */
final readonly class GuestListCsvExporter
{
    /** The shared "anonymous" customer that the stays of deleted guests are moved to. */
    private const ANONYMOUS_CUSTOMER_ID = 1;

    /**
     * @param iterable<Reservation>  $reservations
     * @param array<string, string> $headings     see GuestListHeadings::resolve()
     *
     * @return string UTF-8 with byte order mark, so that Excel reads umlauts
     */
    public function export(iterable $reservations, array $headings): string
    {
        $handle = fopen('php://temp', 'w+');
        if (false === $handle) {
            throw new \RuntimeException('Could not open a temporary stream for the guest list.');
        }

        fwrite($handle, "\u{FEFF}");
        $this->writeRow($handle, array_values($headings));

        $usedEmails = [];
        foreach ($reservations as $reservation) {
            foreach (self::guests($reservation) as $position => $guest) {
                $address = GuestCheckInApplyService::preferredAddress($guest);
                $company = GuestCheckInApplyService::companyAddress($guest, null) ?? $address;
                [$street, $houseNumber] = self::splitStreet(trim((string) $address?->getAddress()));

                // Importing systems write to this address, so it appears once per file: with the
                // main guest of their first stay.
                $email = 0 === $position ? self::email($guest, $address) : '';
                $emailKey = mb_strtolower($email);
                if (isset($usedEmails[$emailKey])) {
                    $email = '';
                }
                $usedEmails[$emailKey] = true;

                $this->writeRow($handle, [
                    (string) $reservation->getId(),
                    (string) $guest->getFirstname(),
                    (string) $guest->getLastname(),
                    (string) $company?->getCompany(),
                    $street,
                    $houseNumber,
                    (string) $address?->getZip(),
                    (string) $address?->getCity(),
                    (string) $address?->getCountry(),
                    (string) $guest->getNationality(),
                    $email,
                    $guest->getBirthday()?->format('d.m.Y') ?? '',
                    $reservation->getStartDate()->format('d.m.Y'),
                    $reservation->getEndDate()->format('d.m.Y'),
                    (string) $reservation->getTotalGuests(),
                ]);
            }
        }

        rewind($handle);
        $csv = (string) stream_get_contents($handle);
        fclose($handle);

        return $csv;
    }

    /**
     * The guests the list names for a stay, the main guest first: without the placeholder of
     * deleted guests and without records that have no name.
     *
     * @return list<Customer>
     */
    public static function guests(Reservation $reservation): array
    {
        $main = GuestCheckInMissingDataService::mainGuest($reservation);
        $guests = GuestCheckInMissingDataService::guests($reservation);
        usort($guests, static fn (Customer $a, Customer $b): int => ($b === $main) <=> ($a === $main));

        return array_values(array_filter($guests, static fn (Customer $guest): bool => self::ANONYMOUS_CUSTOMER_ID !== (int) $guest->getId()
            && '' !== trim($guest->getFirstname().$guest->getLastname())));
    }

    private static function email(Customer $guest, ?CustomerAddresses $preferred): string
    {
        foreach ([$preferred, ...$guest->getCustomerAddresses()->toArray()] as $address) {
            $email = trim((string) $address?->getEmail());
            if ('' !== $email) {
                return $email;
            }
        }

        return '';
    }

    /**
     * Splits off a house number at the end ("Am Bach 12 a", "Ring 3-5", "Weg 7/2"). Anything
     * else, such as "12 Main Street" or "Mannheim Q5", stays whole.
     *
     * @return array{string, string} street and house number
     */
    private static function splitStreet(string $address): array
    {
        if (1 === preg_match('/^(.*\p{L}.*?)[\s,]+(\d+\s?\p{L}?(?:\s?[-–\/]\s?\d+\s?\p{L}?)*)$/u', $address, $match)) {
            return [$match[1], $match[2]];
        }

        return [$address, ''];
    }

    /**
     * Guests type these values themselves, and a spreadsheet would run a cell starting with one
     * of these characters as a formula.
     *
     * @param resource     $handle
     * @param list<string> $values
     */
    private function writeRow($handle, array $values): void
    {
        $values = array_map(static fn (string $value): string => 1 === preg_match('/^[=+\-@\t\r]/', $value) ? "'".$value : $value, array_map(trim(...), $values));

        fputcsv($handle, $values, ';', '"', '', "\r\n");
    }
}
