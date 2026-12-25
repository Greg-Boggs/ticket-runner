<?php

declare(strict_types=1);

namespace App\Controller;

use App\Git\GitException;
use App\GitHub\GitHubException;
use App\Project\Project;
use App\Prompt\Placeholder;
use App\Prompt\PromptText;
use App\Runner\AgentStep;
use App\Runner\CannotContinue;
use App\Runner\StepSetting;
use App\Setup\AgentMenus;
use App\Setup\Preview;
use App\Setup\Setup;
use App\Setup\Template;
use App\Storage\GoStore;
use App\Storage\ProjectStore;
use App\Storage\StepSettingStore;
use App\T3\Settings;
use App\T3\T3Exception;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpKernel\Exception\BadRequestHttpException;
use Symfony\Component\Routing\Attribute\Route;

/**
 * Chooses the agent, the prompt and the time limit for each step.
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
        private readonly Template $template,
        private readonly Settings $t3Settings,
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
            $choices[$step->value] = ['agent' => $agent->agent ?? '', 'model' => $agent->model ?? '', 'effort' => $agent?->effort() ?? ''] + $this->saved($project, $step);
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
            $choices[$step->value] = ['agent' => $text('agent'), 'model' => $text('model'), 'effort' => $text('effort')] + array_filter([
                // Browsers send Windows line endings.
                'prompt' => isset($sent['prompt']) ? str_replace("\r\n", "\n", $text('prompt')) : null,
                'minutes' => isset($sent['minutes']) ? $text('minutes') : null,
            ], is_string(...));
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
     * The message that an agent would get, for a text that may not be saved yet.
     */
    #[Route('/preview', name: '_preview', methods: ['POST'])]
    public function preview(int $project, Request $request, Preview $preview): Response
    {
        $this->project($project);
        $step = AgentStep::tryFrom($request->request->getString('step')) ?? throw new BadRequestHttpException();
        $text = trim(str_replace("\r\n", "\n", $request->request->getString('prompt')));
        $problem = PromptText::problem($step, $text);
        if (null === $problem) {
            try {
                return $this->json($preview->of($project, $step, $text));
            } catch (CannotContinue|GitException|GitHubException $e) {
                $problem = $e->getMessage();
            }
        }

        return $this->json(['problem' => $problem], Response::HTTP_UNPROCESSABLE_ENTITY);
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
     * @param array<string, array{agent: string, model: string, effort: string, prompt?: string, minutes?: string}> $choices
     * @param array<string, string>                                                                                 $problems
     */
    private function show(Project $project, array $choices, array $problems, ?string $down, bool $saved = false, int $status = Response::HTTP_OK): Response
    {
        foreach (AgentStep::cases() as $step) {
            $choices[$step->value] += $this->saved($project->id, $step);
        }
        $agents = [];
        try {
            $agents = $this->menus->of($project);
        } catch (T3Exception $e) {
            $down ??= $e->getMessage();
        }

        return $this->render('setup/page.html.twig', [
            'project' => $project,
            'steps' => array_map(static fn (AgentStep $step): array => ['value' => $step->value, 'label' => $step->label(), 'carriesOn' => $step->carriesOn(), 'followsBuild' => $step->followsBuild(), 'original' => PromptText::original($step), 'placeholders' => Placeholder::in($step)], AgentStep::cases()),
            'maxMinutes' => Setup::MAX_MINUTES,
            'choices' => $choices,
            'problems' => $problems,
            'agents' => $agents,
            'down' => $down,
            'permission' => $this->t3Settings->permissionMode($project->folder),
            'resumes' => $this->t3Settings->resumesAfterLimits(),
            'saved' => $saved && [] === $problems && null === $down,
            'leftOut' => $saved ? array_map(static fn (AgentStep $step): string => $step->label(), $this->template->leftOut($project)) : [],
        ], new Response(status: null === $down ? $status : Response::HTTP_BAD_GATEWAY));
    }

    /**
     * @return array{prompt: string, minutes: string}
     */
    private function saved(int $project, AgentStep $step): array
    {
        $limit = $this->settings->timeLimit($project, $step)
            ?? ($step->followsBuild() ? $this->settings->timeLimit($project, AgentStep::Build) : null)
            ?? StepSetting::TIME_LIMIT;

        return ['prompt' => $this->settings->prompt($project, $step) ?? PromptText::original($step), 'minutes' => (string) max(1, intdiv($limit, 60))];
    }

    private function project(int $id): Project
    {
        return $this->projects->find($id) ?? throw $this->createNotFoundException();
    }
}
