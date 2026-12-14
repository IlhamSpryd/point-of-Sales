<?php

declare(strict_types=1);

namespace App\Modules\Purchasing\Exceptions;

use DomainException;

final class SupplierInvoicePriceToleranceExceededException extends DomainException
{
    public function __construct()
    {
        parent::__construct('Invoice unit price exceeds the purchasing tolerance. The invoice is on hold for variance approval.');
    }
}
