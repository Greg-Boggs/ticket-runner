<?php

declare(strict_types=1);

namespace App\Command;

use Symfony\Bundle\FrameworkBundle\Console\Application as BaseApplication;
use Symfony\Component\HttpKernel\KernelInterface;

/**
 * The commands, under the app's own name and version instead of Symfony's.
 */
final class Application extends BaseApplication
{
    public function __construct(KernelInterface $kernel)
    {
        parent::__construct($kernel);
        $this->setName('Ticket Runner');
        // Only a built program has this file. See packaging/build.sh.
        $file = $kernel->getProjectDir().'/VERSION';
        $this->setVersion(is_file($file) ? trim((string) file_get_contents($file)) : 'development version');
        $this->setDefaultCommand('serve');
    }

    public function getLongVersion(): string
    {
        return $this->getName().' '.$this->getVersion();
    }
}
