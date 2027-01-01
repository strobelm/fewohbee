<?php

declare(strict_types=1);

namespace App\Service\GuestCheckIn;

use App\Entity\Reservation;

/** The stays of a period as the guest list export sees them. */
final readonly class GuestListSelection
{
    /**
     * @param list<Reservation> $stays          go into the file
     * @param bool              $again          whether stays exported before go in again
     * @param bool              $checkInEnabled whether the online check-in is on, which decides when a stay is ready
     * @param int               $incomplete     how many of the stays lack guests or required details
     * @param int               $waiting        stays not exported yet and not ready either
     * @param int               $exported       stays exported before, whether or not they go in again
     */
    public function __construct(
        public array $stays,
        public bool $again,
        public bool $checkInEnabled,
        public int $incomplete,
        public int $waiting,
        public int $exported,
    ) {
    }
}
