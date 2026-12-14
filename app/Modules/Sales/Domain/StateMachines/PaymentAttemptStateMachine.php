<?php

declare(strict_types=1);

namespace App\Modules\Sales\Domain\StateMachines;

use App\Enums\PaymentAttemptStatus;
use App\Platform\Exceptions\IllegalStateTransitionException;

final class PaymentAttemptStateMachine
{
    public static function canTransition(PaymentAttemptStatus|string $from, PaymentAttemptStatus $to): bool
    {
        $state = $from instanceof PaymentAttemptStatus ? $from : PaymentAttemptStatus::tryFrom($from);

        return $state !== null && ($state === $to || in_array($to, self::allowedTransitionsFrom($state), true));
    }

    public static function assertTransition(PaymentAttemptStatus|string $from, PaymentAttemptStatus $to, string $reason = ''): void
    {
        if (! self::canTransition($from, $to)) {
            throw new IllegalStateTransitionException('PaymentAttempt', $from instanceof PaymentAttemptStatus ? $from->value : $from, $to->value, $reason);
        }
    }

    /** @return list<PaymentAttemptStatus> */
    public static function allowedTransitionsFrom(PaymentAttemptStatus $from): array
    {
        return match ($from) {
            PaymentAttemptStatus::Initiated => [
                PaymentAttemptStatus::PendingProvider, PaymentAttemptStatus::UnknownTimeout,
                PaymentAttemptStatus::Succeeded, PaymentAttemptStatus::Failed,
                PaymentAttemptStatus::Expired, PaymentAttemptStatus::Cancelled,
            ],
            PaymentAttemptStatus::PendingProvider, PaymentAttemptStatus::UnknownTimeout => [
                PaymentAttemptStatus::UnknownTimeout,
                PaymentAttemptStatus::Succeeded, PaymentAttemptStatus::Failed,
                PaymentAttemptStatus::Expired, PaymentAttemptStatus::Cancelled,
            ],
            default => [],
        };
    }
}
