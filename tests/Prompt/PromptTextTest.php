<?php

declare(strict_types=1);

namespace App\Tests\Prompt;

use App\Prompt\Placeholder;
use App\Prompt\PromptText;
use App\Runner\AgentStep;
use PHPUnit\Framework\TestCase;

final class PromptTextTest extends TestCase
{
    public function testTheOriginalsCanBeUsed(): void
    {
        foreach (AgentStep::cases() as $step) {
            self::assertNull(PromptText::problem($step, PromptText::original($step)));
        }
    }

    public function testOnlyRealPlaceholdersAreFilledIn(): void
    {
        $asked = [];
        $text = PromptText::fill('[PR] [pr] [x] [ ] [a-z] [link](https://a) \[PR] \[WIP] [test log]', static function (Placeholder $placeholder) use (&$asked): string {
            $asked[] = $placeholder;

            return Placeholder::TestLog === $placeholder ? 'It says [PR] and \1 $1.' : '#5';
        });
        self::assertSame('#5 #5 [x] [ ] [a-z] [link](https://a) [PR] [WIP] It says [PR] and \1 $1.', $text);
        self::assertSame([Placeholder::Pr, Placeholder::TestLog], $asked);
    }

    public function testMistakesArePointedOut(): void
    {
        self::assertNull(PromptText::problem(AgentStep::Build, 'Do [Ticket] with \[WIP], [x] and [a link](https://a).'));
        self::assertStringContainsString('[WIP]', (string) PromptText::problem(AgentStep::Build, 'Start the title with [WIP].'));
        self::assertStringContainsString('[test-log]', (string) PromptText::problem(AgentStep::FixTests, '[test-log]'));
        self::assertSame('[test log] cannot be filled in at this step.', PromptText::problem(AgentStep::Review, '[test log]'));
        self::assertNotNull(PromptText::problem(AgentStep::Build, " \n"));
    }
}
