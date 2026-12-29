<?php

declare(strict_types=1);

namespace App\Controller;

use App\Git\GitException;
use App\GitHub\Epic;
use App\GitHub\GitHub;
use App\GitHub\GitHubException;
use App\Go\GoAction;
use App\Go\GoButton;
use App\Go\StartAt;
use App\Go\StopAt;
use App\LocalTimeZone;
use App\Project\CannotMove;
use App\Project\InvalidProject;
use App\Project\NewProject;
use App\Project\PlanFiles;
use App\Project\Project;
use App\Project\Reorder;
use App\Setup\Doctor;
use App\Storage\GoStore;
use App\Storage\NoteStore;
use App\Storage\ProjectStore;
use App\Storage\ReadyStore;
use App\Storage\ReviewStore;
use App\View\QueueView;
use App\View\TicketCount;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpKernel\Exception\BadRequestHttpException;
use Symfony\Component\Routing\Attribute\Route;

/**
 * Adds projects, chooses which of their tickets to work on, and shows how far they are.
 */
#[Route('/projects', name: 'project')]
final class ProjectController extends AbstractController
{
    /** Long enough for a book. */
    private const int MAX_PLAN = 500_000;

    public function __construct(
        private readonly ProjectStore $projects,
        private readonly GitHub $gitHub,
        private readonly QueueView $queue,
        private readonly GoButton $go,
        private readonly GoStore $goStore,
        private readonly ReviewStore $reviews,
        private readonly NoteStore $notes,
        private readonly Doctor $doctor,
        private readonly ReadyStore $ready,
        private readonly TicketCount $count,
    ) {
    }

    #[Route('/new', name: '_new', methods: ['GET', 'POST'])]
    public function new(Request $request, NewProject $new): Response
    {
        $values = array_map(static fn (string $name): string => $request->request->getString($name), ['name' => 'name', 'repository' => 'repository', 'folder' => 'folder', 'account' => 'account']);
        $allowNoTests = $request->request->getBoolean('allow_no_tests');
        $problems = [];
        if ($request->isMethod('POST')) {
            try {
                $id = $new->add($values['name'], $values['repository'], $values['folder'], $values['account'], $allowNoTests);

                return $this->redirectToRoute('project_plan', ['project' => $id], Response::HTTP_SEE_OTHER);
            } catch (InvalidProject $e) {
                $problems = $e->problems;
            }
        }
        $accounts = [];
        try {
            $accounts = $this->gitHub->accounts();
            $signedOut = [] === $accounts ? 'gh is not signed in to GitHub. Run: gh auth login' : null;
        } catch (GitHubException $e) {
            $signedOut = $e->getMessage();
        }

        return $this->render('project/new.html.twig', [
            'values' => $values,
            'allowNoTests' => $allowNoTests,
            'problems' => $problems,
            'accounts' => $accounts,
            'signedOut' => $signedOut,
        ], new Response(status: [] === $problems ? 200 : 422));
    }

    #[Route('/{project<\d+>}', name: '', methods: ['GET'])]
    public function page(int $project, Request $request): Response
    {
        return $this->render('project/page.html.twig', $this->data($project) + ['moved' => $request->query->getBoolean('moved')]);
    }

    /**
     * The part of the page that changes. The page asks for it every 2 seconds.
     */
    #[Route('/{project<\d+>}/now', name: '_now', methods: ['GET'])]
    public function now(int $project): Response
    {
        $found = $this->project($project);
        $this->doctor->look();
        $this->count->look($found);

        return $this->render('project/_now.html.twig', $this->data($project));
    }

    #[Route('/{project<\d+>}/find-empty-epics', name: '_find_empty_epics', methods: ['POST'])]
    public function findEmptyEpics(int $project, Request $request): Response
    {
        $found = $this->project($project);
        try {
            $epics = array_values(array_filter($this->gitHub->epics($found->repository), static fn (Epic $epic): bool => $epic->isEmpty));
        } catch (GitHubException $e) {
            return $this->refuse($project, 'The epics could not be read from GitHub. '.$e->getMessage(), Response::HTTP_BAD_GATEWAY);
        }
        if ([] === $epics) {
            return $this->refuse($project, 'There is no open epic without tickets on GitHub.');
        }
        $done = $this->go->queueTicketWriting($project, $request->request->getString('token'), $epics);

        return $this->redirectToRoute('project', ['project' => $project] + ($done ? [] : ['moved' => 1]), Response::HTTP_SEE_OTHER);
    }

    /**
     * A press on an out-of-date page changes nothing. Either way the page then shows where things are.
     */
    #[Route('/{project<\d+>}/go', name: '_go', methods: ['POST'])]
    public function go(int $project, Request $request): Response
    {
        $found = $this->project($project);
        $action = GoAction::tryFrom($request->request->getString('action'));
        // The menu is not there when everything is done, but you can still send notes.
        $stopAt = StopAt::tryFrom($request->request->getString('until')) ?? (GoAction::Back === $action ? StopAt::Pr : null);
        if (null === $stopAt || null === $action) {
            throw new BadRequestHttpException();
        }
        $token = $request->request->getString('token');
        // Notes are only sent along while they can be sent back. Go must never merge something that you wrote notes on.
        if (GoAction::Back === $action || (GoAction::Go === $action && '' !== trim($request->request->getString('notes')))) {
            $done = $this->go->sendBack($project, $token, $request->request->getString('notes'));

            return $this->redirectToRoute('review', ['project' => $project, $done ? 'sent' : 'moved' => 1], Response::HTTP_SEE_OTHER);
        }
        $start = $request->request->getString('start');
        $startAt = '' === $start ? StartAt::Docs : StartAt::tryFrom($start) ?? throw new BadRequestHttpException();
        $epics = [];
        // The menu is only there before the first Go. An older page that still has it is turned down below.
        if ('' !== $start && [] === $this->projects->tickets($project)) {
            if (StartAt::Build === $startAt) {
                return $this->redirectToRoute('project_choose', ['project' => $project], Response::HTTP_SEE_OTHER);
            }
            if (StartAt::Docs === $startAt && null === $this->projects->plan($project)) {
                return $this->redirectToRoute('project_plan', ['project' => $project], Response::HTTP_SEE_OTHER);
            }
            if (StartAt::Tickets === $startAt) {
                try {
                    $epics = array_values(array_filter($this->gitHub->epics($found->repository), static fn (Epic $epic): bool => $epic->isEmpty));
                } catch (GitHubException $e) {
                    return $this->refuse($project, 'The epics could not be read from GitHub. '.$e->getMessage(), Response::HTTP_BAD_GATEWAY);
                }
                if ([] === $epics) {
                    return $this->refuse($project, 'There is no open epic without tickets on GitHub. An epic is an issue with the label "epic". If the tickets are there already, start with "Build tickets".');
                }
            }
        }
        $done = $this->go->press($project, $token, $stopAt, $action, $startAt, $epics);

        return $this->redirectToRoute('project', ['project' => $project] + ($done ? [] : ['moved' => 1]), Response::HTTP_SEE_OTHER);
    }

    /**
     * A move says which ticket it goes in front of, so sending it twice does no harm.
     */
    #[Route('/{project<\d+>}/tickets/{number<\d+>}/move', name: '_move', methods: ['POST'])]
    public function move(int $project, int $number, Request $request, Reorder $reorder): Response
    {
        $this->project($project);
        $before = $request->request->getString('before');
        if (!ctype_digit($before)) {
            throw new BadRequestHttpException();
        }
        try {
            $reorder->move($project, $number, (int) $before);
        } catch (CannotMove $e) {
            return $this->refuse($project, $e->getMessage());
        }

        return $this->redirectToRoute('project', ['project' => $project], Response::HTTP_SEE_OTHER);
    }

    /**
     * With a file in the address, the box has the text of that file. It is not saved until you send the form.
     */
    #[Route('/{project<\d+>}/plan', name: '_plan', methods: ['GET', 'POST'])]
    public function plan(int $project, Request $request, PlanFiles $planFiles): Response
    {
        $found = $this->project($project);
        $plan = $this->projects->plan($project) ?? '';
        $problem = null;
        $files = [];
        $file = $request->query->getString('file');
        $loaded = false;
        $fileProblem = null;
        try {
            $files = $planFiles->all($found);
            if ('' !== $file && !$request->isMethod('POST')) {
                $text = $planFiles->read($found, $file);
                $fileProblem = match (true) {
                    null === $text => \sprintf('%s is not there any more, or it is not a text file.', $file),
                    '' === trim($text) => \sprintf('%s is empty.', $file),
                    mb_strlen($text) > self::MAX_PLAN => \sprintf('%s is too long. A plan can have %s characters at most.', $file, number_format(self::MAX_PLAN)),
                    default => null,
                };
                if (null !== $text && null === $fileProblem) {
                    $plan = $text;
                    $loaded = true;
                }
            }
        } catch (GitException $e) {
            $fileProblem = 'The files of this project could not be listed. '.$e->getMessage();
        }
        if ($request->isMethod('POST')) {
            $plan = str_replace("\r\n", "\n", $request->request->getString('plan'));
            if ('' === trim($plan) && '' !== $request->request->getString('file')) {
                try {
                    $plan = $planFiles->read($found, $request->request->getString('file')) ?? '';
                } catch (GitException $e) {
                    $fileProblem = 'The file could not be read. '.$e->getMessage();
                }
            }
            $problem = match (true) {
                '' === trim($plan) => 'Choose a file or paste a plan.',
                mb_strlen($plan) > self::MAX_PLAN => \sprintf('This is too long. It can have %s characters at most.', number_format(self::MAX_PLAN)),
                default => null,
            };
            if (null === $problem) {
                $this->projects->savePlan($project, $plan);

                return $this->redirectToRoute('project', ['project' => $project], Response::HTTP_SEE_OTHER);
            }
        }

        return $this->render('project/plan.html.twig', [
            'project' => $found,
            'plan' => $plan,
            'problem' => $problem,
            'max' => self::MAX_PLAN,
            'files' => $files,
            'file' => '' === $file ? $planFiles->likely($files) : $file,
            'loaded' => $loaded,
            'file_problem' => $fileProblem,
            'has_docs' => StartAt::Docs === $this->projects->startAt($project) && 'docs' === ($this->projects->tickets($project)[0]['kind'] ?? null),
            'has_tickets' => [] !== $this->projects->tickets($project),
        ], new Response(status: null === $problem ? 200 : 422));
    }

    #[Route('/{project<\d+>}/tickets', name: '_choose', methods: ['GET', 'POST'])]
    public function choose(int $project, Request $request): Response
    {
        $found = $this->project($project);
        $epics = [];
        $problem = null;
        try {
            // Asked again when saving, so a ticket that was closed in the meantime is not added.
            $epics = $this->gitHub->epics($found->repository);
        } catch (GitHubException $e) {
            $problem = $e->getMessage();
        }
        if ($request->isMethod('POST') && null === $problem) {
            // It is the last field. Without it the form did not arrive whole, and tickets would seem to be unticked.
            $shown = $request->request->getString('shown') ?: throw new BadRequestHttpException('The list of tickets did not arrive whole.');
            $this->projects->choose($project, $epics, self::numbers(explode(',', $shown)), self::numbers($request->request->all('tickets')));

            return $this->redirectToRoute('project', ['project' => $project], Response::HTTP_SEE_OTHER);
        }

        $chosen = array_column($this->projects->tickets($project), null, 'number');
        $gone = $chosen;
        foreach ($epics as $epic) {
            foreach ($epic->tickets as $ticket) {
                unset($gone[$ticket->number]);
            }
        }

        return $this->render('project/choose.html.twig', [
            'project' => $found,
            'epics' => $epics,
            'chosen' => $chosen,
            // Chosen before, but closed since, or no longer under an open epic.
            'gone' => array_filter($gone, static fn (array $row): bool => 1 !== $row['started'] && 'docs' !== $row['kind']),
            'problem' => $problem,
        ], new Response(status: null === $problem ? 200 : 502));
    }

    private function refuse(int $project, string $why, int $status = Response::HTTP_CONFLICT): Response
    {
        return $this->render('project/page.html.twig', $this->data($project) + ['moved' => false, 'refused' => $why], new Response(status: $status));
    }

    private function project(int $id): Project
    {
        return $this->projects->find($id) ?? throw $this->createNotFoundException();
    }

    /**
     * @return array<string, mixed>
     */
    private function data(int $project): array
    {
        $found = $this->project($project);

        return ['project' => $found, 'ready' => $this->ready->last()?->for($found->repository->account), 'queue' => $this->queue->of($project), 'count' => $this->count->of($project), 'bar' => $this->go->bar($project), 'state' => $this->goStore->get($project), 'stop' => $this->reviews->find($project), 'notes' => array_filter($this->notes->all($project), static fn (array $note): bool => NoteStore::TICKET === $note['kind']), 'zone' => LocalTimeZone::get()];
    }

    /**
     * @param array<mixed> $values
     *
     * @return list<int>
     */
    private static function numbers(array $values): array
    {
        return array_values(array_map(intval(...), array_filter($values, static fn (mixed $value): bool => \is_string($value) && ctype_digit($value))));
    }
}
