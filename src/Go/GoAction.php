<?php

declare(strict_types=1);

namespace App\Go;

enum GoAction: string
{
    case Go = 'go';
    case Pause = 'pause';

    /** Your notes from the review page. */
    case Back = 'back';

    /** Only the stopping point, while it runs. */
    case Change = 'change';
}
