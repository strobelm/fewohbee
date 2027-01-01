<?php

declare(strict_types=1);

namespace App\Controller;

use App\Service\GuestCheckIn\GuestListExportService;
use App\Service\GuestCheckIn\GuestListSelection;
use App\Service\OperationsFilterService;
use Doctrine\Persistence\ManagerRegistry;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\Clock\ClockInterface;
use Symfony\Component\HttpFoundation\HeaderUtils;
use Symfony\Component\HttpFoundation\InputBag;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Security\Http\Attribute\IsGranted;
use Symfony\Contracts\Translation\TranslatorInterface;

/**
 * Guest list export of the check-in overview. It hands out addresses and birthdays in bulk, so
 * it takes access to the guest records on top of the operations pages.
 */
#[IsGranted('ROLE_OPERATIONS')]
#[IsGranted('ROLE_CUSTOMERS')]
#[Route('/operations/checkins/guest-list')]
final class GuestListExportController extends AbstractController
{
    /**
     * The days of arrival offered at first. A month back as well, so that a check-in confirmed
     * late is not missed; stays exported before are left out anyway.
     */
    private const DAYS_BACK = 30;
    private const DAYS_AHEAD = 7;

    public function __construct(
        private readonly GuestListExportService $guestList,
        private readonly OperationsFilterService $filterService,
        private readonly ManagerRegistry $doctrine,
        private readonly ClockInterface $clock,
    ) {
    }

    /** The export menu: period, what the file would hold and what is left out. */
    #[Route('', name: 'operations.checkins.guest_list', methods: ['GET'])]
    public function form(Request $request): Response
    {
        [$from, $to] = $this->period($request->query);

        return $this->render('Operations/CheckIns/_guest_list.html.twig', [
            'from' => $from,
            'to' => $to,
            'subsidiaryId' => $request->query->getString('subsidiary', 'all'),
            'selection' => $this->select($request->query),
        ]);
    }

    /** Downloads the file and marks its stays as exported. */
    #[Route('', name: 'operations.checkins.guest_list.export', methods: ['POST'])]
    public function export(Request $request, TranslatorInterface $translator): Response
    {
        if (!$this->isCsrfTokenValid('guest-list-export', $request->request->getString('_token'))) {
            return new Response($translator->trans('flash.invalidtoken'), Response::HTTP_FORBIDDEN);
        }

        $csv = $this->guestList->export($this->select($request->request));
        if (null === $csv) {
            return new Response($translator->trans('guest_checkin.export.ready', ['%count%' => 0]), Response::HTTP_CONFLICT);
        }

        return new Response($csv, Response::HTTP_OK, [
            'Content-Type' => 'text/csv; charset=UTF-8',
            'Content-Disposition' => HeaderUtils::makeDisposition(
                HeaderUtils::DISPOSITION_ATTACHMENT,
                sprintf('guests_%s.csv', $this->clock->now()->format('Y-m-d_Hi'))
            ),
        ]);
    }

    /** @param InputBag<string> $input */
    private function select(InputBag $input): GuestListSelection
    {
        [$from, $to] = $this->period($input);
        $subsidiary = $this->filterService->resolveSubsidiary($this->doctrine->getManager(), $input->getString('subsidiary', 'all'));

        return $this->guestList->select($from, $to, $subsidiary, $input->getBoolean('again'));
    }

    /**
     * @param InputBag<string> $input
     *
     * @return array{\DateTimeImmutable, \DateTimeImmutable} first and last day of arrival, also when entered the wrong way round
     */
    private function period(InputBag $input): array
    {
        $today = $this->clock->now();
        $from = $this->filterService->resolveDate($input->getString('from') ?: $today->modify('-'.self::DAYS_BACK.' days')->format('Y-m-d'));
        $to = $this->filterService->resolveDate($input->getString('to') ?: $today->modify('+'.self::DAYS_AHEAD.' days')->format('Y-m-d'));

        return [min($from, $to), max($from, $to)];
    }
}
