<?php

declare(strict_types=1);

namespace Tests\Unit\Domain;

use App\Enums\PaymentAttemptStatus;
use App\Enums\PurchaseOrderStatusEnum;
use App\Modules\Purchasing\Domain\StateMachines\PurchaseOrderStateMachine;
use App\Modules\Sales\Domain\StateMachines\CustomerInvoiceStateMachine;
use App\Modules\Sales\Domain\StateMachines\PaymentAttemptStateMachine;
use App\Modules\Sales\Domain\StateMachines\RegisterShiftStateMachine;
use App\Modules\Sales\Enums\CustomerInvoiceStatusEnum;
use App\Modules\Workforce\Domain\StateMachines\PayrollBatchStateMachine;
use App\Modules\Workforce\Enums\PayrollBatchStatusEnum;
use App\Platform\Exceptions\IllegalStateTransitionException;
use PHPUnit\Framework\TestCase;

class EntityStateMachinesTest extends TestCase
{
    public function test_payment_attempt_can_settle_after_timeout_but_cannot_reopen(): void
    {
        PaymentAttemptStateMachine::assertTransition(PaymentAttemptStatus::UnknownTimeout, PaymentAttemptStatus::Succeeded);

        $this->expectException(IllegalStateTransitionException::class);
        PaymentAttemptStateMachine::assertTransition(PaymentAttemptStatus::Succeeded, PaymentAttemptStatus::PendingProvider);
    }

    public function test_purchase_order_can_be_released_after_approval_but_not_from_draft(): void
    {
        PurchaseOrderStateMachine::assertTransition(PurchaseOrderStatusEnum::Approved, PurchaseOrderStatusEnum::Released);

        $this->expectException(IllegalStateTransitionException::class);
        PurchaseOrderStateMachine::assertTransition(PurchaseOrderStatusEnum::Draft, PurchaseOrderStatusEnum::Released);
    }

    public function test_customer_invoice_can_be_paid_after_posting_but_not_from_draft(): void
    {
        CustomerInvoiceStateMachine::assertTransition(CustomerInvoiceStatusEnum::POSTED, CustomerInvoiceStatusEnum::PAID);

        $this->expectException(IllegalStateTransitionException::class);
        CustomerInvoiceStateMachine::assertTransition(CustomerInvoiceStatusEnum::DRAFT, CustomerInvoiceStatusEnum::PAID);
    }

    public function test_payroll_batch_can_be_calculated_but_not_paid_from_draft(): void
    {
        PayrollBatchStateMachine::assertTransition(PayrollBatchStatusEnum::DRAFT, PayrollBatchStatusEnum::CALCULATING);

        $this->expectException(IllegalStateTransitionException::class);
        PayrollBatchStateMachine::assertTransition(PayrollBatchStatusEnum::DRAFT, PayrollBatchStatusEnum::PAID);
    }

    public function test_a_handover_can_return_to_open_but_cannot_reopen_a_closed_shift(): void
    {
        RegisterShiftStateMachine::assertTransition('handover_pending', 'open');

        $this->expectException(IllegalStateTransitionException::class);
        RegisterShiftStateMachine::assertTransition('closed', 'open');
    }
}
