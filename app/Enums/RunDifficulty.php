<?php

namespace App\Enums;

/**
 * How hard the feature request is, chosen when the run is started, so the
 * metrics can be compared per category.
 */
enum RunDifficulty: string
{
    case Easy = 'easy';
    case Medium = 'medium';
    case Hard = 'hard';
    case Extreme = 'extreme';
}
