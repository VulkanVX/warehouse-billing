<?php

declare(strict_types=1);

namespace App\Console\Commands;

use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;

final class Reconcile extends Command
{
    protected $signature = 'billing:reconcile';

    protected $description = 'Check wallets, order totals and invoice payments without changing any data';

    public function handle(): int
    {
        $errors = DB::select(file_get_contents(database_path('reconcile.sql')));
        if ($errors !== []) {
            $this->error('Inconsistent records (showing the first 50)');
            $this->table(['Check', 'Client', 'Record'], array_map(fn ($e) => (array) $e, $errors));

            return self::FAILURE;
        }
        $this->info('Balances, journal entries, invoices and payments reconcile.');

        return self::SUCCESS;
    }
}
