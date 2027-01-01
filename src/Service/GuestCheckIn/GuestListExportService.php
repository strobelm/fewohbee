<?php

declare(strict_types=1);

namespace App\Service\GuestCheckIn;

use App\Entity\Enum\GuestCheckInStatus;
use App\Entity\Reservation;
use App\Entity\Subsidiary;
use App\Repository\GuestCheckInRepository;
use App\Repository\ReservationRepository;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Component\Clock\ClockInterface;

/**
 * Exports the guests of arriving stays and remembers which stays went out, so that the next
 * list holds only what is new.
 *
 * With the online check-in on, a stay is ready once its check-in is confirmed (online or at the
 * desk): exported earlier it would count as done while its details are still to come. Without
 * it, a stay is ready once all its guests are recorded, at the latest on the day of arrival.
 */
final readonly class GuestListExportService
{
    public function __construct(
        private ReservationRepository $reservations,
        private GuestCheckInRepository $checkIns,
        private GuestCheckInConfigService $configService,
        private GuestCheckInMissingDataService $missingData,
        private GuestCheckInTokenSigner $signer,
        private GuestListCsvExporter $exporter,
        private GuestListHeadings $headings,
        private EntityManagerInterface $em,
        private ClockInterface $clock,
    ) {
    }

    /** @param bool $again whether stays exported before go in again, e.g. after a lost file */
    public function select(\DateTimeImmutable $from, \DateTimeImmutable $to, ?Subsidiary $subsidiary, bool $again): GuestListSelection
    {
        $arrivals = $this->reservations->findArrivalsWithGuests($from, $to, $subsidiary);
        $ids = self::ids($arrivals);
        $states = $this->checkIns->findStatesForReservations($ids);
        $exportedAt = $this->checkIns->findExportedAtForReservations($ids);
        $missing = $this->missingData->find($arrivals);
        $enabled = $this->configService->isEnabled();
        $today = $this->clock->now()->format('Y-m-d');

        $stays = [];
        $incomplete = 0;
        $waiting = 0;
        $exported = 0;
        foreach ($arrivals as $reservation) {
            $id = (int) $reservation->getId();
            $named = [] !== GuestListCsvExporter::guests($reservation);
            if (isset($exportedAt[$id])) {
                // A guest deleted since leaves nothing to export again.
                $exported += $named ? 1 : 0;
                $ready = $named && $again;
            } else {
                $ready = $named && ($enabled
                    ? GuestCheckInStatus::APPLIED === ($states[$id]['status'] ?? null)
                    : $reservation->getStartDate()->format('Y-m-d') <= $today || true !== ($missing[$id] ?? null)?->lacksGuests());
                $waiting += $ready ? 0 : 1;
            }
            if ($ready) {
                $stays[] = $reservation;
                $incomplete += isset($missing[$id]) ? 1 : 0;
            }
        }

        return new GuestListSelection($stays, $again, $enabled, $incomplete, $waiting, $exported);
    }

    /**
     * The CSV of the selected stays, which count as exported from now on. Leaves out stays that
     * someone else exported in the meantime.
     *
     * @return string|null null when no stay is left
     */
    public function export(GuestListSelection $selection): ?string
    {
        $now = $this->clock->now();
        foreach (self::ids($selection->stays) as $id) {
            // Without the online check-in most stays have no check-in row yet.
            $this->checkIns->ensureSelector($id, $this->signer->newSelector(), $now);
        }

        $headings = $this->headings->resolve($this->configService->findConfig()?->getGuestListHeadings() ?? []);

        return $this->em->wrapInTransaction(function () use ($selection, $now, $headings): ?string {
            $claimed = $this->checkIns->claimForExport(self::ids($selection->stays), $selection->again, $now);
            $stays = array_filter($selection->stays, static fn (Reservation $reservation): bool => \in_array((int) $reservation->getId(), $claimed, true));

            return [] === $stays ? null : $this->exporter->export($stays, $headings);
        });
    }

    /**
     * @param list<Reservation> $reservations
     *
     * @return list<int>
     */
    private static function ids(array $reservations): array
    {
        return array_map(static fn (Reservation $reservation): int => (int) $reservation->getId(), $reservations);
    }
}
