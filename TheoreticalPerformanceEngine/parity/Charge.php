<?php

declare(strict_types=1);

namespace App\Accounts;

require_once '/opt/tpe-parity/Posting.php';

final readonly class Charge extends Posting
{
    protected function operation(): string
    {
        return 'charge';
    }
}
