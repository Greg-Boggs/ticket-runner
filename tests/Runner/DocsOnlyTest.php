<?php

declare(strict_types=1);

namespace App\Tests\Runner;

use App\Runner\DocsOnly;
use PHPUnit\Framework\TestCase;

final class DocsOnlyTest extends TestCase
{
    public function testWhatCountsAsDocumentation(): void
    {
        self::assertSame([], DocsOnly::others(['README', 'README.md', 'docs/plan.md', 'docs/images/screen.png', 'src/Pay/README.md', 'LICENSE', 'license.txt', 'guide.RST']));
        $others = ['src/docs/Page.php', 'requirements.txt', 'composer.json', 'readme.php', '.github/workflows/test.yml', "odd\nname.sh"];
        self::assertSame($others, DocsOnly::others($others));
    }
}
