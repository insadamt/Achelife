<?php

// Applies the same three-decimal rounding policy before persistence and completion comparison.
// Depends on Brick decimal arithmetic, matching Eloquent's historical decimal cast without float comparisons.

namespace App\Services\Habits;

use Brick\Math\BigDecimal;
use Brick\Math\RoundingMode;

class NormalizeHabitNumericValue
{
    public function execute(string $value): string
    {
        return (string) BigDecimal::of($value)->toScale(3, RoundingMode::HalfUp);
    }

    public function reachesTarget(string $value, string $target): bool
    {
        return BigDecimal::of($value)->isGreaterThanOrEqualTo(BigDecimal::of($target));
    }
}
