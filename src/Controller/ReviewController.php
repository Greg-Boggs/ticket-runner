<?php

declare(strict_types=1);

namespace App\Controller;

use App\Go\GoButton;
use App\LocalTimeZone;
use App\Setup\Doctor;
use App\Storage\GoStore;
use App\Storage\ProjectStore;
use App\Storage\ReadyStore;
use App\View\ReviewView;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Routing\Attribute\Route;

/**
 * Shows what there is to review where Go last stopped.
 */
#[Route('/projects/{project<\d+>}/review', name: 'review')]
final class ReviewController extends AbstractController
{
    public function __construct(
        private readonly ProjectStore $projects,
        private readonly ReviewView $review,
        private readonly GoButton $go,
        private readonly GoStore $goStore,
        private readonly Doctor $doctor,
        private readonly ReadyStore $ready,
    ) {
    }

    #[Route('', name: '', methods: ['GET'])]
    public function page(int $project, Request $request): Response
    {
        return $this->render('review/page.html.twig', $this->data($project) + ['sent' => $request->query->getBoolean('sent'), 'moved' => $request->query->getBoolean('moved')]);
    }

    /**
     * The part of the page that changes. The page asks for it every 2 seconds.
     */
    #[Route('/now', name: '_now', methods: ['GET'])]
    public function now(int $project): Response
    {
        $this->doctor->look();

        return $this->render('review/_now.html.twig', $this->data($project));
    }

    /**
     * @return array<string, mixed>
     */
    private function data(int $project): array
    {
        $found = $this->projects->find($project) ?? throw $this->createNotFoundException();

        return ['project' => $found, 'ready' => $this->ready->last()?->for($found->repository->account), 'review' => $this->review->of($found), 'bar' => $this->go->bar($project), 'state' => $this->goStore->get($project), 'zone' => LocalTimeZone::get()];
    }
}
