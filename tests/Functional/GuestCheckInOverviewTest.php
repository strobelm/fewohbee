<?php

declare(strict_types=1);

namespace App\Tests\Functional;

use App\Entity\AppSettings;
use App\Entity\Appartment;
use App\Entity\Customer;
use App\Entity\CustomerAddresses;
use App\Entity\Enum\GuestCheckInFieldMode;
use App\Entity\Enum\IDCardType;
use App\Entity\GuestCheckIn;
use App\Entity\GuestCheckInConfig;
use App\Entity\MailCorrespondence;
use App\Entity\Reservation;
use App\Entity\ReservationOrigin;
use App\Entity\ReservationStatus;
use App\Entity\Role;
use App\Entity\Subsidiary;
use App\Entity\Template;
use App\Entity\User;
use App\Service\GuestCheckIn\GuestListExportService;
use App\Service\GuestCheckIn\GuestListSelection;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;
use Symfony\Component\DomCrawler\Crawler;
use Symfony\Component\PasswordHasher\Hasher\UserPasswordHasherInterface;
use Symfony\Component\Uid\Uuid;

/**
 * The check-in overview under Operations: the work-list chips, the month, the search, the cell
 * shared with the frontdesk and the check-in column of a guest's reservation history.
 * The sample data holds stays of its own, so the tests book a property and room of their own and
 * filter the list by it.
 */
final class GuestCheckInOverviewTest extends WebTestCase
{
    private KernelBrowser $client;
    private Subsidiary $subsidiary;
    private Appartment $room;
    /** @var list<int> */
    private array $reservationIds = [];
    /** @var list<int> */
    private array $customerIds = [];
    /** @var array<string, string>|null field modes of the check-in settings before a test changed them */
    private ?array $originalModes = null;

    protected function setUp(): void
    {
        parent::setUp();
        $this->client = self::createClient();
        $this->config()->setEnabled(true);
        $this->em()->getRepository(AppSettings::class)->findOneBy([])?->setPublicBaseUrl('https://fewohbee.example.com');
        $this->subsidiary = new Subsidiary();
        $this->subsidiary->setName('Check-in overview test');
        $this->subsidiary->setDescription('Check-in overview test');
        $this->em()->persist($this->subsidiary);
        $this->room = new Appartment();
        $this->room->setNumber('CI-1');
        $this->room->setDescription('Check-in overview test');
        $this->room->setBedsMax(2);
        $this->room->setObject($this->subsidiary);
        $this->em()->persist($this->room);
        $this->em()->flush();
    }

    protected function tearDown(): void
    {
        $connection = $this->em()->getConnection();
        foreach ($this->reservationIds as $id) {
            $connection->executeStatement('DELETE FROM guest_check_in WHERE reservation_id = ?', [$id]);
            $connection->executeStatement('DELETE FROM correspondence WHERE reservation_id = ?', [$id]);
            $connection->executeStatement('DELETE FROM reservations_has_customers WHERE reservation_id = ?', [$id]);
            $connection->executeStatement('DELETE FROM reservations WHERE id = ?', [$id]);
        }
        foreach ($this->customerIds as $id) {
            $addressIds = $connection->fetchFirstColumn('SELECT customer_addresses_id FROM customer_has_address WHERE customer_id = ?', [$id]);
            $connection->executeStatement('DELETE FROM customer_has_address WHERE customer_id = ?', [$id]);
            foreach ($addressIds as $addressId) {
                $connection->executeStatement('DELETE FROM customer_addresses WHERE id = ?', [$addressId]);
            }
            $connection->executeStatement('DELETE FROM customers WHERE id = ?', [$id]);
        }
        // A new room gets its calendar export row on its own.
        $connection->executeStatement('DELETE FROM calendar_sync WHERE apartment_id = ?', [$this->room->getId()]);
        $connection->executeStatement('DELETE FROM appartments WHERE id = ?', [$this->room->getId()]);
        $connection->executeStatement('DELETE FROM objects WHERE id = ?', [$this->subsidiary->getId()]);
        $connection->executeStatement('UPDATE guest_check_in_config SET enabled = 0, invitation_template_id = NULL, guest_list_headings = NULL');
        if (null !== $this->originalModes) {
            $connection->update('guest_check_in_config', $this->originalModes, ['id' => $this->config()->getId()]);
        }
        $connection->executeStatement('UPDATE app_settings SET public_base_url = NULL');
        parent::tearDown();
    }

    public function testOnlyOperationsStaffOpenTheCheckIns(): void
    {
        $this->client->loginUser($this->userWithRole('ROLE_CUSTOMERS'), 'main');
        $this->client->request('GET', '/operations/checkins');
        self::assertResponseStatusCodeSame(403);

        $this->client->loginUser($this->userWithRole('ROLE_OPERATIONS'), 'main');
        $this->client->request('GET', '/operations/checkins');
        self::assertResponseIsSuccessful();
        self::assertSelectorExists('a[href="/operations/checkins"]', 'The menu leads to the page.');
    }

    public function testEachChipListsItsStays(): void
    {
        $submitted = $this->createReservation(10, 2, 'Submitted');
        $this->submit($submitted);
        $soon = $this->createReservation(3, 2, 'Soon');
        $atDesk = $this->createReservation(2, 2, 'Desk');
        $this->markAtDesk($atDesk);
        $inHouse = $this->createReservation(-1, 3, 'Inhouse');
        $later = $this->createReservation(30, 2, 'Later');
        // Arrival and departure on the same day: no night, the list must still show it.
        $sameDay = $this->createReservation(4, 0, 'Sameday');
        $cancelled = $this->createReservation(3, 2, 'Cancelled', blocking: false);
        $this->loginAdmin();

        $crawler = $this->list(['view' => 'review']);
        self::assertResponseIsSuccessful();
        self::assertStringContainsString('Zu prüfen', $crawler->filter('.filter-chip[aria-current="page"]')->text());
        $this->assertListed($crawler, [$submitted], [$soon, $atDesk, $inHouse, $later, $cancelled]);

        $crawler = $this->list(['view' => 'pending']);
        self::assertResponseIsSuccessful();
        $this->assertListed($crawler, [$soon, $inHouse, $sameDay], [$submitted, $atDesk, $later, $cancelled]);
        self::assertStringContainsString('0 Nächte', $this->rowText($crawler, $sameDay));

        $crawler = $this->list(['view' => 'all', 'month' => $soon->getStartDate()->format('Y-m')]);
        $this->assertListed($crawler, [$soon], [$cancelled]);
        self::assertSelectorExists('.period-pager');

        // The chip and the property stay chosen for the next visit from the menu.
        $crawler = $this->client->request('GET', '/operations/checkins');
        self::assertStringContainsString('Alle', $crawler->filter('.filter-chip[aria-current="page"]')->text());
    }

    public function testFirstVisitOpensTheSubmissionsToReview(): void
    {
        $this->submit($this->createReservation(5, 2, 'Firstvisit'));
        $this->loginAdmin();

        $crawler = $this->list([]);

        self::assertResponseIsSuccessful();
        self::assertStringContainsString('Zu prüfen', $crawler->filter('.filter-chip[aria-current="page"]')->text());
    }

    public function testSearchFindsAFellowTravellerInAnyMonth(): void
    {
        $past = $this->createReservation(-60, 3, 'Booker', companion: ['Zacharias', 'Quxberg']);
        $other = $this->createReservation(-60, 3, 'Booker');
        $this->loginAdmin();

        $crawler = $this->list(['search' => 'Quxberg']);
        self::assertResponseIsSuccessful();
        $this->assertListed($crawler, [$past], [$other]);
        self::assertSelectorNotExists('.period-pager', 'A search ignores the month.');
        self::assertStringContainsString('Alle', $crawler->filter('.filter-chip[aria-current="page"]')->text(), 'A search looks through all stays.');

        $crawler = $this->list(['search' => 'zach quxb']);
        $this->assertListed($crawler, [$past], [$other]);

        $crawler = $this->list(['search' => (string) $other->getId()]);
        $this->assertListed($crawler, [$other], []);

        // Typing reloads the list only.
        $this->client->xmlHttpRequest('GET', '/operations/checkins', ['search' => 'Quxberg']);
        self::assertResponseIsSuccessful();
        self::assertStringNotContainsString('<html', (string) $this->client->getResponse()->getContent());
        self::assertStringContainsString('Quxberg, Zacharias', (string) $this->client->getResponse()->getContent());
    }

    public function testWithoutOnlineCheckInTheMonthIsListedWithTheRegistrationForm(): void
    {
        $this->config()->setEnabled(false);
        $this->em()->flush();
        $soon = $this->createReservation(3, 2, 'Offline');
        $this->loginAdmin();

        $crawler = $this->list(['view' => 'review', 'month' => $soon->getStartDate()->format('Y-m')]);

        self::assertResponseIsSuccessful();
        self::assertSelectorNotExists('.filter-chip');
        self::assertSelectorExists('[data-test="checkin-disabled"] a[href="/settings/guest-checkin"]');
        $this->assertListed($crawler, [$soon], []);
        self::assertSelectorNotExists('[data-controller="frontdesk-checkin"]');
    }

    public function testTheCellMailsTheInvitationAndSaysSo(): void
    {
        $this->useInvitationTemplate();
        $reservation = $this->createReservation(3, 2, 'Invite', email: 'invite-'.bin2hex(random_bytes(4)).'@example.com');
        $this->client->loginUser($this->userWithRole('ROLE_OPERATIONS'), 'main');
        $crawler = $this->list(['view' => 'pending']);
        $cell = $crawler->filter($this->cell($reservation));
        self::assertCount(1, $cell->filter('[data-frontdesk-checkin-intent-param="invite"]'));
        self::assertStringNotContainsString('Eingeladen am', $this->rowText($crawler, $reservation));

        $crawler = $this->client->request('POST', (string) $cell->attr('data-frontdesk-checkin-url-value'), [
            '_token' => (string) $cell->attr('data-frontdesk-checkin-token-value'),
            'intent' => 'invite',
        ]);

        self::assertResponseIsSuccessful();
        self::assertSame('true', $crawler->filter('[data-controller="frontdesk-checkin"]')->attr('data-frontdesk-checkin-notice-value'));
        self::assertStringContainsString('Die Einladung zum Online-Check-in wurde verschickt.', $crawler->filter('[data-test="checkin-notice-sent"]')->text());
        $this->em()->clear();
        self::assertCount(1, $this->em()->getRepository(MailCorrespondence::class)->findBy(['reservation' => $reservation->getId()]));

        // The list says so from now on, until the guest has checked in.
        $crawler = $this->list(['view' => 'pending']);
        self::assertStringContainsString('Eingeladen am '.date('d.m.Y'), $this->rowText($crawler, $reservation));
    }

    public function testMissingDataFollowsTheCheckInSettings(): void
    {
        $this->useFieldModes([
            'birthday_mode' => GuestCheckInFieldMode::REQUIRED,
            'nationality_mode' => GuestCheckInFieldMode::OPTIONAL,
            'id_document_mode' => GuestCheckInFieldMode::REQUIRED,
            'address_mode' => GuestCheckInFieldMode::REQUIRED,
            'contact_mode' => GuestCheckInFieldMode::HIDDEN,
            'companions_mode' => GuestCheckInFieldMode::REQUIRED,
        ]);
        $gaps = $this->createReservation(3, 2, 'Gaps', companion: ['Zoe', 'Gapsfellow']);
        $complete = $this->createReservation(4, 2, 'Complete');
        $booker = $complete->getBooker() ?? throw new \RuntimeException('Booker missing.');
        $booker->setBirthday(new \DateTimeImmutable('1980-05-01'));
        $booker->setIdType(IDCardType::PASSPORT);
        $booker->setIDNumber('X1234567');
        $address = (new CustomerAddresses())->setType('CUSTOMER_ADDRESS_TYPE_PRIVATE')->setAddress('Ring 1')->setZip('1010')->setCity('Wien')->setCountry('AT');
        $this->em()->persist($address);
        $booker->addCustomerAddress($address);
        $waiting = $this->createReservation(5, 2, 'Waiting');
        $this->submit($waiting);
        $departed = $this->createReservation(-5, 2, 'Departed');
        $this->em()->flush();
        $this->loginAdmin();

        $crawler = $this->list(['view' => 'pending']);
        // ID document and address are asked of the main guest only, as on the form.
        self::assertSame(
            ['Fehlt: Geburtsdatum, Ausweisdokument, Anschrift', 'Fehlt: Geburtsdatum'],
            $this->rowOf($crawler, $gaps)->filter('[title^="Pflichtangabe"]')->each(static fn (Crawler $hint): string => trim($hint->text())),
        );
        self::assertStringNotContainsString('erfasst', $this->rowText($crawler, $gaps), 'Both booked guests are recorded.');
        self::assertStringNotContainsString('Fehlt:', $this->rowText($crawler, $complete));
        $count = $this->rowOf($crawler, $complete)->filter('[data-test="guests-missing"]');
        self::assertSame('1 von 2 Gästen erfasst', trim($count->text()), 'Every guest is asked for, so a missing one is a gap.');

        // A submission waiting for review brings the data; a departed stay can no longer.
        self::assertStringNotContainsString('Fehlt:', $this->rowText($this->list(['view' => 'review']), $waiting));
        $crawler = $this->list(['search' => 'Departed']);
        self::assertStringNotContainsString('Fehlt:', $this->rowText($crawler, $departed));
        self::assertStringNotContainsString('erfasst', $this->rowText($crawler, $departed));

        // Without the requirement the count is told plainly; without the check-in no field is due.
        $this->useFieldModes(['companions_mode' => GuestCheckInFieldMode::OPTIONAL]);
        $crawler = $this->list(['view' => 'pending']);
        self::assertCount(1, $this->rowOf($crawler, $complete)->filter('[data-test="guests-recorded"]:contains("1 von 2 Gästen erfasst")'));
        $this->config()->setEnabled(false);
        $this->em()->flush();
        $crawler = $this->list(['search' => 'Gaps']);
        $this->assertListed($crawler, [$gaps], []);
        self::assertStringNotContainsString('Fehlt:', $this->rowText($crawler, $gaps));
    }

    /** An invitation is offered while the guest can still check in: during the stay too, not after it. */
    public function testTheInvitationIsOfferedUntilDeparture(): void
    {
        $this->useInvitationTemplate();
        $inHouse = $this->createReservation(-1, 3, 'Arrived', email: 'arrived-'.bin2hex(random_bytes(4)).'@example.com');
        $departed = $this->createReservation(-6, 2, 'Gone', email: 'gone-'.bin2hex(random_bytes(4)).'@example.com');
        $atDesk = $this->createReservation(2, 2, 'Deskdone', email: 'desk-'.bin2hex(random_bytes(4)).'@example.com');
        $this->markAtDesk($atDesk);
        $this->loginAdmin();

        $crawler = $this->list(['view' => 'pending']);
        self::assertCount(1, $crawler->filter($this->cell($inHouse))->filter('[data-frontdesk-checkin-intent-param="invite"]'), 'Arrived but not checked in: still worth inviting.');

        $crawler = $this->list(['search' => 'Gone']);
        $cell = $crawler->filter($this->cell($departed));
        self::assertCount(0, $cell->filter('[data-frontdesk-checkin-intent-param="invite"]'));
        self::assertCount(1, $cell->filter('[data-frontdesk-checkin-intent-param="mark"]'), 'A desk check-in can still be recorded.');

        // A page opened before departure still posts the invitation: nothing goes out.
        $crawler = $this->client->request('POST', (string) $cell->attr('data-frontdesk-checkin-url-value'), [
            '_token' => (string) $cell->attr('data-frontdesk-checkin-token-value'),
            'intent' => 'invite',
        ]);
        self::assertResponseIsSuccessful();
        self::assertStringContainsString('kein Online-Check-in möglich', $crawler->filter('[data-test="checkin-notice-failed"]')->text());

        $crawler = $this->list(['search' => 'Deskdone']);
        $cell = $crawler->filter($this->cell($atDesk));
        self::assertCount(0, $cell->filter('[data-frontdesk-checkin-intent-param="invite"]'));
        $crawler = $this->client->request('POST', (string) $cell->attr('data-frontdesk-checkin-url-value'), [
            '_token' => (string) $cell->attr('data-frontdesk-checkin-token-value'),
            'intent' => 'invite',
        ]);
        self::assertStringContainsString('Der Gast hat schon eingecheckt', $crawler->filter('[data-test="checkin-notice-failed"]')->text());

        $this->em()->clear();
        self::assertSame([], $this->em()->getRepository(MailCorrespondence::class)->findBy(['reservation' => [$departed->getId(), $atDesk->getId()]]));
    }

    public function testWithoutAnInvitationTemplateTheCellOffersNoInvitation(): void
    {
        $reservation = $this->createReservation(3, 2, 'Notemplate', email: 'none-'.bin2hex(random_bytes(4)).'@example.com');
        $this->loginAdmin();
        $crawler = $this->list(['view' => 'pending']);
        $cell = $crawler->filter($this->cell($reservation));
        self::assertCount(0, $cell->filter('[data-frontdesk-checkin-intent-param="invite"]'));

        $crawler = $this->client->request('POST', (string) $cell->attr('data-frontdesk-checkin-url-value'), [
            '_token' => (string) $cell->attr('data-frontdesk-checkin-token-value'),
            'intent' => 'invite',
        ]);

        self::assertResponseIsSuccessful();
        self::assertStringContainsString('Die Einladung wurde nicht verschickt', $crawler->filter('[data-test="checkin-notice-failed"]')->text());
        $this->em()->clear();
        self::assertSame([], $this->em()->getRepository(MailCorrespondence::class)->findBy(['reservation' => $reservation->getId()]));
    }

    public function testTheGuestsReservationHistoryShowsTheCheckIn(): void
    {
        $reservation = $this->createReservation(10, 2, 'History');
        $this->submit($reservation);
        $this->loginAdmin();

        $crawler = $this->client->request('GET', '/customers/'.$reservation->getBooker()?->getId().'/get');

        self::assertResponseIsSuccessful();
        $badge = $crawler->filter('a[data-url$="/reservation/get/'.$reservation->getId().'?tab=checkin"]');
        self::assertCount(1, $badge);
        self::assertSame('Check-in: Prüfen', trim($badge->text()));
    }

    public function testTheGuestListTakesAccessToOperationsAndGuests(): void
    {
        foreach (['ROLE_CUSTOMERS', 'ROLE_OPERATIONS'] as $role) {
            $this->client->loginUser($this->userWithRole($role), 'main');
            foreach (['GET', 'POST'] as $method) {
                $this->client->request($method, '/operations/checkins/guest-list');
                self::assertResponseStatusCodeSame(403);
            }
        }
        self::assertCount(0, $this->list([])->filter('[data-checkins-target="guestList"]'), 'Operations staff alone are not offered it.');

        $this->loginAdmin();
        self::assertCount(1, $this->list([])->filter('[data-checkins-target="guestList"]'));
        $this->client->request('POST', '/operations/checkins/guest-list', ['_token' => 'wrong']);
        self::assertResponseStatusCodeSame(403);
    }

    public function testTheGuestListHoldsConfirmedStaysOnceUntilAskedAgain(): void
    {
        $desk = $this->createReservation(3, 2, 'Desk', companion: ['Ben', 'Companion'], email: 'desk@example.com');
        $this->markAtDesk($desk);
        $last = $this->createReservation(5, 2, 'Lastday');
        $this->markAtDesk($last);
        foreach ([2 => 'Before', 6 => 'After'] as $day => $name) {
            $this->markAtDesk($this->createReservation($day, 4, $name));
        }
        $this->markAtDesk($this->createReservation(4, 2, 'Cancelled', blocking: false));
        $this->submit($this->createReservation(4, 2, 'Unreviewed'));
        $open = $this->createReservation(4, 2, 'Open');
        $this->loginAdmin();

        $form = $this->guestListForm();
        self::assertSame('2 Aufenthalte bereit', $form->filter('[data-test="guest-list-ready"]')->text());
        self::assertStringStartsWith('2 Aufenthalte warten', $form->filter('[data-test="guest-list-waiting"]')->text());
        self::assertCount(0, $form->filter('[name="again"]'));
        self::assertCount(0, $this->list(['view' => 'all', 'search' => (string) $desk->getId()])->filter('[data-exported-at]'), 'Looking does not mark anything.');

        $rows = $this->exportGuestList($form);
        self::assertResponseHeaderSame('Content-Type', 'text/csv; charset=UTF-8');
        self::assertSame(['Desk', 'Companion', 'Lastday'], array_column($rows, 2));
        self::assertSame([(string) $desk->getId(), (string) $desk->getId(), (string) $last->getId()], array_column($rows, 0));
        self::assertSame(['desk@example.com', '', ''], array_column($rows, 10));
        self::assertCount(1, $this->list(['search' => (string) $desk->getId()])->filter('[data-exported-at="'.date('Y-m-d').'"]'));

        // Nothing new: no file, until a further stay is confirmed
        $form = $this->guestListForm();
        self::assertSame('Nichts Neues zu exportieren', $form->filter('[data-test="guest-list-ready"]')->text());
        self::assertCount(1, $form->filter('button[type="submit"][disabled]'));
        $this->client->submit($form->filter('form')->form());
        self::assertResponseStatusCodeSame(409);

        $this->markAtDesk($this->em()->find(Reservation::class, $open->getId()) ?? throw new \RuntimeException('Stay missing.'));
        self::assertSame(['Open'], array_column($this->exportGuestList($this->guestListForm()), 2));

        // A lost file: everything once more
        self::assertSame(['Desk', 'Companion', 'Open', 'Lastday'], array_column($this->exportGuestList($this->guestListForm(['again' => '1'])), 2));
    }

    public function testWithoutOnlineCheckInTheGuestListWaitsForAllGuestsUntilArrival(): void
    {
        $this->config()->setEnabled(false);
        $this->em()->flush();
        $this->createReservation(3, 2, 'Complete', companion: ['Ben', 'Companion']);
        $this->createReservation(4, 2, 'Partial');
        $this->createReservation(4, 2, '')->getBooker()?->setFirstname('');
        $this->em()->flush();
        $this->loginAdmin();

        $form = $this->guestListForm();
        self::assertSame('Bei 2 Aufenthalten fehlen noch Gäste', $form->filter('[data-test="guest-list-waiting"]')->text());
        self::assertSame(['Complete', 'Companion'], array_column($this->exportGuestList($form), 2));
        self::assertSame('Nichts Neues zu exportieren', $this->guestListForm()->filter('[data-test="guest-list-ready"]')->text());
    }

    public function testWithoutOnlineCheckInArrivedStaysGoIntoTheGuestListAsTheyAre(): void
    {
        $this->config()->setEnabled(false);
        $this->em()->flush();
        $this->createReservation(0, 2, 'Arrived');
        $this->loginAdmin();
        $today = date('Y-m-d');

        self::assertSame(['Arrived'], array_column($this->exportGuestList($this->guestListForm(['from' => $today, 'to' => $today])), 2));
    }

    public function testTheGuestListOffersLateConfirmationsAndExportedStaysWhoseCheckInIsOpen(): void
    {
        $late = $this->createReservation(-20, 2, 'Late');
        $this->markAtDesk($late);
        $this->loginAdmin();
        $query = ['from' => '', 'to' => ''];
        self::assertSame(['Late'], array_column($this->exportGuestList($this->guestListForm($query)), 2));

        // The desk check-in taken back: a lost file can still be replaced
        $this->em()->getConnection()->executeStatement("UPDATE guest_check_in SET status = 'open' WHERE reservation_id = ?", [$late->getId()]);
        self::assertSame(['Late'], array_column($this->exportGuestList($this->guestListForm([...$query, 'again' => '1'])), 2));
    }

    public function testTheGuestListUsesTheColumnNamesOfTheSettings(): void
    {
        $this->config()->setGuestListHeadings(['birthday' => 'Geburt', 'street' => 'Strasse']);
        $this->em()->flush();
        $this->markAtDesk($this->createReservation(3, 2, 'Renamed'));
        $this->loginAdmin();

        $this->exportGuestList($this->guestListForm());

        self::assertStringStartsWith(
            "\u{FEFF}Gruppe;Vorname;Nachname;Firma;Strasse;Hausnummer;PLZ;Ort;Land;Staatsangehörigkeit;E-Mail;Geburt;Anreise;Abreise;Personen\r\n",
            (string) $this->client->getResponse()->getContent()
        );
    }

    public function testOfTwoGuestListsAtTheSameTimeOnlyOneGetsAStay(): void
    {
        $this->markAtDesk($this->createReservation(3, 2, 'Once'));
        $service = self::getContainer()->get(GuestListExportService::class);
        $select = fn (): GuestListSelection => $service->select(new \DateTimeImmutable('+3 days'), new \DateTimeImmutable('+3 days'), $this->subsidiary, false);
        $first = $select();
        $second = $select();

        self::assertStringContainsString('Once', (string) $service->export($first));
        self::assertNull($service->export($second));
    }

    /**
     * The export menu for arrivals in 3 to 5 days, the days entered the wrong way round.
     *
     * @param array<string, string> $query
     */
    private function guestListForm(array $query = []): Crawler
    {
        $crawler = $this->client->request('GET', '/operations/checkins/guest-list', [
            'from' => (new \DateTimeImmutable('+5 days'))->format('Y-m-d'),
            'to' => (new \DateTimeImmutable('+3 days'))->format('Y-m-d'),
            'subsidiary' => (string) $this->subsidiary->getId(),
            ...$query,
        ]);
        self::assertResponseIsSuccessful();

        return $crawler;
    }

    /** @return list<list<string|null>> the rows of the file without its headings */
    private function exportGuestList(Crawler $form): array
    {
        $this->client->submit($form->filter('form')->form());
        self::assertResponseIsSuccessful();
        $lines = explode("\r\n", trim((string) $this->client->getResponse()->getContent()));

        return array_map(static fn (string $line): array => str_getcsv($line, ';', '"', ''), array_slice($lines, 1));
    }

    /** @param array<string, string> $query */
    private function list(array $query): Crawler
    {
        return $this->client->request('GET', '/operations/checkins', [...$query, 'subsidiary' => (string) $this->subsidiary->getId()]);
    }

    /**
     * @param list<Reservation> $listed
     * @param list<Reservation> $notListed
     */
    private function assertListed(Crawler $crawler, array $listed, array $notListed): void
    {
        foreach ($listed as $reservation) {
            self::assertCount(1, $crawler->filter($this->row($reservation)), sprintf('Reservation %d should be listed.', $reservation->getId()));
        }
        foreach ($notListed as $reservation) {
            self::assertCount(0, $crawler->filter($this->row($reservation)), sprintf('Reservation %d should not be listed.', $reservation->getId()));
        }
    }

    /** Every row prints its registration form, with or without the online check-in. */
    private function row(Reservation $reservation): string
    {
        return 'table a[href$="/correspondence/registration/download/'.$reservation->getId().'"]';
    }

    private function rowOf(Crawler $crawler, Reservation $reservation): Crawler
    {
        return $crawler->filter($this->row($reservation))->closest('tr') ?? throw new \RuntimeException(sprintf('Reservation %d is not listed.', $reservation->getId()));
    }

    private function rowText(Crawler $crawler, Reservation $reservation): string
    {
        return $this->rowOf($crawler, $reservation)->text();
    }

    /**
     * Sets field modes of the check-in settings; tearDown() puts the ones found back.
     *
     * @param array<string, GuestCheckInFieldMode> $modes keyed by column
     */
    private function useFieldModes(array $modes): void
    {
        $connection = $this->em()->getConnection();
        $this->originalModes ??= $connection->fetchAssociative('SELECT address_mode, birthday_mode, nationality_mode, id_document_mode, contact_mode, companions_mode FROM guest_check_in_config WHERE id = ?', [$this->config()->getId()]) ?: null;
        $connection->update('guest_check_in_config', array_map(static fn (GuestCheckInFieldMode $mode): string => $mode->value, $modes), ['id' => $this->config()->getId()]);
        $this->em()->refresh($this->config());
    }

    private function cell(Reservation $reservation): string
    {
        return 'table [data-controller="frontdesk-checkin"][data-frontdesk-checkin-url-value$="/reservation/'.$reservation->getId().'/checkin"]';
    }

    private function submit(Reservation $reservation): void
    {
        $checkIn = new GuestCheckIn($reservation, 'Sel'.bin2hex(random_bytes(9)).'x');
        $checkIn->recordSubmission([
            'v' => 1,
            'arrivalTime' => '18:00',
            'message' => null,
            'mainGuest' => ['salutation' => 'Ms', 'firstname' => 'Anna', 'lastname' => 'Müller', 'nationality' => 'AT', 'address' => ['street' => 'Ring 1', 'zip' => '1010', 'city' => 'Wien', 'country' => 'AT']],
            'companions' => [],
        ], new \DateTimeImmutable());
        $this->em()->persist($checkIn);
        $this->em()->flush();
    }

    private function markAtDesk(Reservation $reservation): void
    {
        $checkIn = new GuestCheckIn($reservation, 'Sel'.bin2hex(random_bytes(9)).'x');
        $checkIn->markCheckedInAtDesk(new \DateTimeImmutable());
        $this->em()->persist($checkIn);
        $this->em()->flush();
    }

    /**
     * @param int                        $arrivalInDays days from today, negative for a stay already begun
     * @param array{string, string}|null $companion     first and last name of a fellow traveller
     */
    private function createReservation(int $arrivalInDays, int $nights, string $lastname, bool $blocking = true, ?array $companion = null, ?string $email = null): Reservation
    {
        $em = $this->em();
        $booker = new Customer();
        $booker->setSalutation('Frau');
        $booker->setFirstname('Anna');
        $booker->setLastname($lastname);
        if (null !== $email) {
            $address = (new CustomerAddresses())->setType('CUSTOMER_ADDRESS_TYPE_PRIVATE')->setEmail($email);
            $em->persist($address);
            $booker->addCustomerAddress($address);
        }
        $em->persist($booker);

        $reservation = new Reservation();
        $reservation->setReservationOrigin($em->getRepository(ReservationOrigin::class)->findOneBy([]));
        $reservation->setReservationStatus($em->getRepository(ReservationStatus::class)->findOneBy(['isBlocking' => $blocking]));
        $reservation->setPersons(2);
        $reservation->setStartDate(new \DateTime(sprintf('%+d days', $arrivalInDays)));
        $reservation->setEndDate(new \DateTime(sprintf('%+d days', $arrivalInDays + $nights)));
        $reservation->setAppartment($this->room);
        $reservation->setReservationDate(new \DateTime());
        $reservation->setIsConflict(false);
        $reservation->setIsConflictIgnored(false);
        $reservation->setUuid(Uuid::v4());
        $reservation->setBooker($booker);
        $reservation->addCustomer($booker);
        if (null !== $companion) {
            $guest = new Customer();
            $guest->setSalutation('');
            $guest->setFirstname($companion[0]);
            $guest->setLastname($companion[1]);
            $em->persist($guest);
            $reservation->addCustomer($guest);
        }
        $em->persist($reservation);
        $em->flush();

        $this->reservationIds[] = (int) $reservation->getId();
        $this->customerIds[] = (int) $booker->getId();
        if (isset($guest)) {
            $this->customerIds[] = (int) $guest->getId();
        }

        return $reservation;
    }

    private function useInvitationTemplate(): void
    {
        $template = $this->em()->createQueryBuilder()
            ->select('t')->from(Template::class, 't')->join('t.templateType', 'tt')
            ->where('tt.name = :type')->setParameter('type', 'TEMPLATE_RESERVATION_EMAIL')
            ->setMaxResults(1)->getQuery()->getSingleResult();
        $this->config()->setInvitationTemplate($template);
        $this->em()->flush();
    }

    private function config(): GuestCheckInConfig
    {
        return $this->em()->getRepository(GuestCheckInConfig::class)->findOneBy([]) ?? throw new \RuntimeException('Config row missing.');
    }

    private function loginAdmin(): void
    {
        $admin = $this->em()->getRepository(User::class)->findOneBy(['username' => 'test-admin']) ?? throw new \RuntimeException('Prepared test admin missing.');
        $this->client->loginUser($admin, 'main');
    }

    private function userWithRole(string $roleCode): User
    {
        $em = $this->em();
        $user = new User();
        $user->setUsername('test_'.bin2hex(random_bytes(6)));
        $user->setFirstname('Test');
        $user->setLastname('User');
        $user->setEmail(sprintf('test+%s@example.com', bin2hex(random_bytes(4))));
        $user->setActive(true);
        $user->setPassword(self::getContainer()->get(UserPasswordHasherInterface::class)->hashPassword($user, 'ChangeMe123!'));
        $user->setRoleEntities([$em->getRepository(Role::class)->findOneBy(['role' => $roleCode]) ?? throw new \RuntimeException('Role missing.')]);
        $em->persist($user);
        $em->flush();

        return $user;
    }

    private function em(): EntityManagerInterface
    {
        return self::getContainer()->get(EntityManagerInterface::class);
    }
}
