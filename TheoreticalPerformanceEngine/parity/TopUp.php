<?php

declare(strict_types=1);

namespace App\Accounts;

require_once '/opt/tpe-parity/Posting.php';

final readonly class TopUp extends Posting
{
    protected function operation(): string
    {
        return 'top-up';
    }
}
