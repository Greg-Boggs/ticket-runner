<?php

declare(strict_types=1);

namespace App\Controller;

use App\Project\Project;
use App\Runner\AgentStep;
use App\Setup\AgentMenus;
use App\Setup\Setup;
use App\Storage\GoStore;
use App\Storage\ProjectStore;
use App\Storage\StepSettingStore;
use App\T3\T3Exception;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Routing\Attribute\Route;

/**
 * Chooses the agent, model and effort for each step.
 */
#[Route('/projects/{project<\d+>}/setup', name: 'setup')]
final class SetupController extends AbstractController
{
    public function __construct(
        private readonly ProjectStore $projects,
        private readonly StepSettingStore $settings,
        private readonly Setup $setup,
        private readonly AgentMenus $menus,
        private readonly GoStore $go,
    ) {
    }

    #[Route('', name: '', methods: ['GET'])]
    public function page(int $project, Request $request): Response
    {
        $found = $this->project($project);
        $down = null;
        try {
            $this->setup->check($project);
        } catch (T3Exception $e) {
            $down = $e->getMessage();
        }
        $choices = [];
        foreach (AgentStep::cases() as $step) {
            $agent = $this->settings->find($project, $step)?->agent;
            $choices[$step->value] = ['agent' => $agent->agent ?? '', 'model' => $agent->model ?? '', 'effort' => $agent?->effort() ?? ''];
        }

        return $this->show($found, $choices, $this->settings->problems($project), $down, $request->query->getBoolean('saved'));
    }

    #[Route('', name: '_save', methods: ['POST'])]
    public function save(int $project, Request $request): Response
    {
        $found = $this->project($project);
        $choices = [];
        foreach (AgentStep::cases() as $step) {
            $sent = $request->request->all($step->value);
            $text = static fn (string $name): string => \is_string($sent[$name] ?? null) ? trim($sent[$name]) : '';
            $choices[$step->value] = ['agent' => $text('agent'), 'model' => $text('model'), 'effort' => $text('effort')];
        }
        try {
            $problems = $this->setup->save($found, $choices);
        } catch (T3Exception $e) {
            return $this->show($found, $choices, [], $e->getMessage());
        }

        if ([] !== $problems) {
            return $this->show($found, $choices, $problems, null, status: Response::HTTP_UNPROCESSABLE_ENTITY);
        }
        // The queue may have stopped because of the old choice.
        $this->go->clearProblems($project);

        return $this->redirectToRoute('setup', ['project' => $project, 'saved' => 1], Response::HTTP_SEE_OTHER);
    }

    /**
     * For when you have just signed in to an agent, or T3 got new models.
     */
    #[Route('/again', name: '_again', methods: ['POST'])]
    public function again(int $project): Response
    {
        try {
            $this->menus->of($this->project($project), askAgain: true);
        } catch (T3Exception) {
            // The page asks T3 too, and says what is wrong.
        }

        return $this->redirectToRoute('setup', ['project' => $project], Response::HTTP_SEE_OTHER);
    }

    /**
     * @param array<string, array{agent: string, model: string, effort: string}> $choices
     * @param array<string, string>                                              $problems
     */
    private function show(Project $project, array $choices, array $problems, ?string $down, bool $saved = false, int $status = Response::HTTP_OK): Response
    {
        $agents = [];
        try {
            $agents = $this->menus->of($project);
        } catch (T3Exception $e) {
            $down ??= $e->getMessage();
        }

        return $this->render('setup/page.html.twig', [
            'project' => $project,
            'steps' => AgentStep::cases(),
            'choices' => $choices,
            'problems' => $problems,
            'agents' => $agents,
            'down' => $down,
            'saved' => $saved && [] === $problems && null === $down,
        ], new Response(status: null === $down ? $status : Response::HTTP_BAD_GATEWAY));
    }

    private function project(int $id): Project
    {
        return $this->projects->find($id) ?? throw $this->createNotFoundException();
    }
}
