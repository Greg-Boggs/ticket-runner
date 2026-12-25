<?php

declare(strict_types=1);

namespace App\Controller;

use App\LocalTimeZone;
use App\Runner\AgentWork;
use App\Runner\RunnerLock;
use App\Runner\Ticket;
use App\Storage\FindingStore;
use App\Storage\JobStore;
use App\Storage\ProjectStore;
use App\Storage\TicketStore;
use App\T3\T3Exception;
use App\View\JobView;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Routing\Attribute\Route;

/**
 * Shows one ticket: where it is, what the agents did, and how it got there.
 */
#[Route('/projects/{project<\d+>}/tickets/{number<\d+>}', name: 'ticket', methods: ['GET'])]
final class TicketController extends AbstractController
{
    public function __construct(
        private readonly ProjectStore $projects,
        private readonly TicketStore $tickets,
        private readonly JobStore $jobs,
        private readonly FindingStore $findings,
        private readonly RunnerLock $lock,
    ) {
    }

    #[Route('', name: '')]
    public function page(int $project, int $number): Response
    {
        return $this->render('ticket/page.html.twig', $this->data($this->ticket($project, $number)));
    }

    /**
     * The part of the page that changes. The page asks for it every 2 seconds.
     */
    #[Route('/now', name: '_now')]
    public function now(int $project, int $number): Response
    {
        return $this->render('ticket/_now.html.twig', $this->data($this->ticket($project, $number)));
    }

    /**
     * T3 only says which thread it started once the agent is done, so look it up when someone wants to see it.
     */
    #[Route('/jobs/{job<\d+>}/thread', name: '_thread')]
    public function thread(int $project, int $number, int $job, AgentWork $agents): Response
    {
        $ticket = $this->ticket($project, $number);
        foreach ($this->jobs->forTicket($ticket->id) as $row) {
            if ($row['id'] !== $job) {
                continue;
            }
            try {
                $link = $agents->thread($ticket, $row)->link ?? '';
                $problem = 'T3 Code has no thread for this job. If it has just started, try again in a moment.';
            } catch (T3Exception $e) {
                $link = '';
                $problem = $e->getMessage();
            }

            return str_starts_with($link, 'https://')
                ? $this->redirect($link)
                : $this->render('ticket/no_thread.html.twig', ['ticket' => $ticket, 'problem' => $problem], new Response(status: 502));
        }

        throw $this->createNotFoundException();
    }

    private function ticket(int $project, int $number): Ticket
    {
        $id = $this->projects->findTicket($project, $number) ?? throw $this->createNotFoundException();

        return $this->tickets->get($id);
    }

    /**
     * @return array<string, mixed>
     */
    private function data(Ticket $ticket): array
    {
        return [
            'ticket' => $ticket,
            'state' => JobView::words($ticket->progress->state->value),
            'reason' => null === $ticket->progress->stuckReason ? null : JobView::words($ticket->progress->stuckReason->value),
            'idle' => $ticket->progress->state->needsRunner() && !$this->lock->isHeld(),
            'jobs' => array_reverse(array_map(JobView::from(...), $this->jobs->forTicket($ticket->id))),
            'findings' => $this->findings->forTicket($ticket->id),
            'history' => array_reverse($this->tickets->history($ticket->id)),
            'zone' => LocalTimeZone::get(),
        ];
    }
}
