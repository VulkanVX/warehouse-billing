<?php

declare(strict_types=1);

namespace App\Orders;

enum OrderStatus: string
{
    case Ordered = 'ordered';
    case Arrived = 'arrived';
    case Problem = 'problem';

    // Keep this fixed predicate visible to PostgreSQL's partial-index planner.
    public const string BILLABLE = "status = '".self::Arrived->value."' AND invoice_id IS NULL";
}
