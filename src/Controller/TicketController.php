<?php

declare(strict_types=1);

namespace App\Controller;

use App\GitHub\GitHubException;
use App\LocalTimeZone;
use App\Runner\AgentWork;
use App\Runner\CannotContinue;
use App\Runner\RunnerLock;
use App\Runner\StuckTickets;
use App\Runner\Ticket;
use App\Storage\FindingStore;
use App\Storage\GoStore;
use App\Storage\JobStore;
use App\Storage\ProjectStore;
use App\Storage\TicketStore;
use App\T3\T3Exception;
use App\Ticket\TicketState;
use App\View\JobView;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpKernel\Exception\BadRequestHttpException;
use Symfony\Component\Routing\Attribute\Route;

/**
 * Shows one ticket: where it is, what the agents did, and how it got there.
 */
#[Route('/projects/{project<\d+>}/tickets/{number<\d+>}', name: 'ticket')]
final class TicketController extends AbstractController
{
    public function __construct(
        private readonly ProjectStore $projects,
        private readonly TicketStore $tickets,
        private readonly JobStore $jobs,
        private readonly FindingStore $findings,
        private readonly RunnerLock $lock,
        private readonly GoStore $go,
    ) {
    }

    #[Route('', name: '', methods: ['GET'])]
    public function page(int $project, int $number): Response
    {
        return $this->render('ticket/page.html.twig', $this->data($this->ticket($project, $number)));
    }

    /**
     * The part of the page that changes. The page asks for it every 2 seconds.
     */
    #[Route('/now', name: '_now', methods: ['GET'])]
    public function now(int $project, int $number): Response
    {
        return $this->render('ticket/_now.html.twig', $this->data($this->ticket($project, $number)));
    }

    /**
     * T3 only says which thread it started once the agent is done, so look it up when someone wants to see it.
     */
    #[Route('/jobs/{job<\d+>}/thread', name: '_thread', methods: ['GET'])]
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
                : $this->problem($ticket, 'Cannot open the chat', $problem);
        }

        throw $this->createNotFoundException();
    }

    /**
     * Your decision about a stuck ticket.
     */
    #[Route('/decide', name: '_decide', methods: ['POST'])]
    public function decide(int $project, int $number, Request $request, StuckTickets $stuck): Response
    {
        $ticket = $this->ticket($project, $number);
        // A second click, or a page that is out of date, changes nothing.
        if (TicketState::Stuck === $ticket->progress->state) {
            try {
                match ($request->request->getString('choice')) {
                    'retry' => $stuck->retry($ticket, $request->request->getString('note')),
                    'skip' => $stuck->skip($ticket),
                    'done' => $stuck->finishedByHand($ticket),
                    default => throw new BadRequestHttpException(),
                };
            } catch (CannotContinue|GitHubException|T3Exception $e) {
                return $this->problem($ticket, 'Nothing has changed', $e->getMessage());
            }
            // What the queue said about the stuck ticket is out of date now.
            $this->go->clearProblems($project);
            try {
                $stuck->label($project);
            } catch (GitHubException $e) {
                return $this->problem($ticket, 'Your choice is saved', 'But the label on GitHub could not be changed. The app tries again when the queue runs. '.$e->getMessage());
            }
        }

        if ($request->request->getBoolean('to_queue')) {
            return $this->redirectToRoute('project', ['project' => $project], Response::HTTP_SEE_OTHER);
        }

        return $this->redirectToRoute('ticket', ['project' => $project, 'number' => $number], Response::HTTP_SEE_OTHER);
    }

    private function problem(Ticket $ticket, string $title, string $problem): Response
    {
        return $this->render('ticket/problem.html.twig', ['ticket' => $ticket, 'title' => $title, 'problem' => $problem], new Response(status: 502));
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
            'idle' => $ticket->progress->state->needsRunner() && !($this->lock->isHeld() && $this->go->get($ticket->projectId)->busy),
            'jobs' => array_reverse(array_map(JobView::from(...), $this->jobs->forTicket($ticket->id))),
            'findings' => $this->findings->forTicket($ticket->id),
            'history' => array_reverse($this->tickets->history($ticket->id)),
            'zone' => LocalTimeZone::get(),
        ];
    }
}
