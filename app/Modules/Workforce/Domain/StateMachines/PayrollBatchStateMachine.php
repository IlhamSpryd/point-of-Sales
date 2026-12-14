<?php

declare(strict_types=1);

namespace App\Modules\Workforce\Domain\StateMachines;

use App\Modules\Workforce\Enums\PayrollBatchStatusEnum as Status;
use App\Platform\Exceptions\IllegalStateTransitionException;

final class PayrollBatchStateMachine
{
    public static function canTransition(Status $from, Status $to): bool
    {
        return $from === $to || in_array($to, self::allowedTransitionsFrom($from), true);
    }

    public static function assertTransition(Status $from, Status $to, string $reason = '', bool $allowReplay = true): void
    {
        if ((! $allowReplay && $from === $to) || ! self::canTransition($from, $to)) {
            throw new IllegalStateTransitionException('PayrollBatch', $from->value, $to->value, $reason);
        }
    }

    /** @return list<Status> */
    public static function allowedTransitionsFrom(Status $from): array
    {
        return match ($from) {
            Status::DRAFT => [Status::CALCULATING, Status::VOIDED],
            Status::CALCULATING => [Status::CALCULATED, Status::VOIDED],
            Status::CALCULATED => [Status::CALCULATING, Status::PENDING_APPROVAL, Status::FINALIZED, Status::VOIDED],
            Status::PENDING_APPROVAL => [Status::CALCULATING, Status::APPROVED, Status::FINALIZED, Status::VOIDED],
            Status::APPROVED => [Status::CALCULATING, Status::FINALIZED, Status::VOIDED],
            Status::FINALIZED => [Status::PAYMENT_PENDING, Status::PAID],
            Status::PAYMENT_PENDING => [Status::PAID],
            Status::PAID, Status::VOIDED => [],
        };
    }
}
