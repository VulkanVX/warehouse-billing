<?php

declare(strict_types=1);

namespace App\Console\Commands;

use App\Billing\BillingInvariant;
use App\Billing\CandidateClients;
use App\Billing\InvoiceBatch;
use App\Billing\WeeklyRun;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\Log;
use Throwable;

final class GenerateInvoices extends Command
{
    protected $signature = 'invoices:generate
        {--json : Print the summary as JSON}
        {--if-due : Do nothing unless the latest Monday run is still owed}';

    protected $description = 'Invoice arrived orders and retry collection of outstanding invoices';

    public function handle(CandidateClients $candidates, InvoiceBatch $billing, WeeklyRun $weekly): int
    {
        try {
            $summary = $this->option('if-due') ? $weekly->run() : $billing->process($candidates->scan());
        } catch (Throwable $error) {
            // Previous groups may already have committed, even within this scan page.
            $this->reportFailure('Billing run', BillingInvariant::reason($error));
            if ($this->option('json')) {
                $this->line(json_encode(['complete' => false, 'code' => 'billing_interrupted'], JSON_THROW_ON_ERROR));
            } else {
                $this->error('Totals unavailable. Some payments may have committed. Rerun billing and reconcile.');
            }

            return self::FAILURE;
        }

        if ($summary === null) {
            return self::SUCCESS;
        }

        foreach ($summary['errors'] as $id => $reason) {
            $this->reportFailure("Client {$id}", $reason);
        }
        $summary['failed'] = count($summary['errors']);
        unset($summary['errors']);

        if ($this->option('json')) {
            $this->line(json_encode($summary, JSON_THROW_ON_ERROR));
        } else {
            $this->table(['Clients', 'Issued', 'Paid', 'Open', 'Failed', 'Collected (EUR)'], [array_values($summary)]);
        }

        return $summary['failed'] === 0 ? self::SUCCESS : self::FAILURE;
    }

    private function reportFailure(string $scope, string $reason): void
    {
        $message = "{$scope} failed. {$reason}.";
        Log::error($message);
        if (! $this->option('json')) {
            $this->error($message);
        }
    }
}
