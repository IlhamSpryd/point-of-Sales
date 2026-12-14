<?php

declare(strict_types=1);

namespace App\Modules\Sales\Domain\StateMachines;

use App\Modules\Sales\Enums\CustomerInvoiceStatusEnum as Status;
use App\Platform\Exceptions\IllegalStateTransitionException;

final class CustomerInvoiceStateMachine
{
    public static function canTransition(?Status $from, Status $to, bool $allowReplay = true): bool
    {
        return $from !== null && (($allowReplay && $from === $to) || in_array($to, self::allowedTransitionsFrom($from), true));
    }

    public static function assertTransition(?Status $from, Status $to, string $reason = '', bool $allowReplay = true): void
    {
        if (! self::canTransition($from, $to, $allowReplay)) {
            throw new IllegalStateTransitionException('CustomerInvoice', $from->value ?? '', $to->value, $reason);
        }
    }

    /** @return list<Status> */
    public static function allowedTransitionsFrom(Status $from): array
    {
        return match ($from) {
            Status::DRAFT => [Status::POSTED],
            Status::POSTED => [Status::PARTIALLY_PAID, Status::PAID, Status::VOIDED],
            Status::PARTIALLY_PAID => [Status::POSTED, Status::PAID],
            Status::PAID => [Status::PARTIALLY_PAID, Status::POSTED],
            Status::VOIDED => [],
        };
    }
}
