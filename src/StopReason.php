<?php

declare(strict_types=1);

namespace Componenta\Retry;

enum StopReason
{
    case ConditionDeclined;
    case AttemptsExhausted;
    case TimeBudgetExhausted;
}
