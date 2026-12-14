<?php

declare(strict_types=1);

namespace App\Modules\Sales\Domain\StateMachines;

use App\Platform\Exceptions\IllegalStateTransitionException;

final class RegisterShiftStateMachine
{
    private const TRANSITIONS = [
        'open' => ['handover_pending', 'closing', 'closed'],
        'handover_pending' => ['open', 'closed'],
        'closing' => ['closed'],
    ];

    public static function assertTransition(string $from, string $to, string $reason = ''): void
    {
        if (! in_array($to, self::TRANSITIONS[$from] ?? [], true)) {
            throw new IllegalStateTransitionException('RegisterShift', $from, $to, $reason);
        }
    }
}
