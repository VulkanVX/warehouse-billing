<?php

declare(strict_types=1);

namespace App\Http;

use Symfony\Component\HttpKernel\Exception\HttpException;

final class InvalidInput extends HttpException
{
    public function __construct(int $status, public readonly string $problemCode, string $title)
    {
        parent::__construct($status, $title);
    }
}
