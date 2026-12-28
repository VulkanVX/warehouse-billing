<?php

declare(strict_types=1);

namespace App\Billing;

use App\Shared\ClientTransaction;
use Illuminate\Support\Facades\DB;
use PDO;
use PDOException;
use RuntimeException;

final readonly class InvoiceBatch
{
    public function __construct(
        private ClientTransaction $transaction,
        private IssueInvoice $issue,
        private SettleOpenInvoices $settle,
        private bool $directLinks = false,
        private ?PDO $owner = null,
        private ?WeeklyStatements $statements = null,
    ) {}

    public function scheduled(PDO $owner): self
    {
        $direct = WeeklyWorkers::directLinks();

        return new self($this->transaction, $this->issue, $this->settle, $direct, $owner,
            $direct ? new WeeklyStatements($owner) : null);
    }

    /**
     * @param iterable<array<int, int>> $pages Client IDs mapped to already-counted open invoices.
     * @param positive-int $transactionSize Maximum wallets to lock together, including deferred work.
     */
    public function process(iterable $pages, int $transactionSize = CandidateClients::PAGE_SIZE, ?WeeklyWorkers $workers = null): array
    {
        $summary = [
            'clients' => 0, 'issued' => 0, 'paid' => 0, 'open' => 0,
            'failed' => 0, 'collected' => '0.00', 'errors' => [],
        ];
        $busy = [];
        foreach ($pages as $page) {
            $summary['clients'] += count($page);
            $summary['open'] += array_sum($page);
            $groups = array_chunk(array_keys($page, 0, true), $transactionSize);
            if ($workers && $workers->dispatch($groups, $this, $summary, $busy)) {
                continue;
            }
            foreach ($groups as $ids) {
                $this->apply($ids, $summary, $busy);
            }
        }

        // All ready clients have committed. Wait once, without any unrelated
        // locks, then collect any other wallets released in the meantime.
        if ($busy) {
            $this->apply([array_shift($busy)], $summary);

            $waiting = [];
            foreach (array_chunk($busy, $transactionSize) as $ids) {
                $this->apply($ids, $summary, $waiting);
            }
            foreach ($waiting as $id) {
                $summary['errors'][$id] = 'Client still locked';
            }
        }

        return $summary;
    }

    /**
     * Bill a group in one transaction. If any record in it is at fault, bill its
     * clients one by one, so a damaged client can only ever stop itself.
     */
    public function apply(array $ids, array &$summary, ?array &$busy = null): void
    {
        if (! $ids) {
            return;
        }

        try {
            $result = $this->execute($ids, $busy !== null);
        } catch (BillingInvariant|PDOException $error) {
            if (! BillingInvariant::canIsolate($error)) {
                throw $error;
            }
            if (count($ids) === 1) {
                $summary['errors'][$ids[0]] = BillingInvariant::reason($error);

                return;
            }
            foreach ($ids as $id) {
                $this->apply([$id], $summary, $busy);
            }

            return;
        }

        foreach ($result['busy'] ?? [] as $id) {
            $busy[] = $id;
        }
        foreach (['issued', 'paid', 'open'] as $field) {
            $summary[$field] += $result[$field];
        }
        $summary['collected'] = bcadd($summary['collected'], $result['collected'], 2);
    }

    /**
     * @param  list<int>  $clientIds
     * @return array{issued: int, paid: int, open: int, collected: string, busy?: list<int>}
     */
    public function execute(array $clientIds, bool $skipBusy = false): array
    {
        return $this->transaction->runMany($clientIds, function (array $rows) use ($clientIds): array {
            if ($this->owner && DB::connection()->getPdo() !== $this->owner) {
                throw new RuntimeException('Lost the weekly session.');
            }
            $locked = array_column($rows, 'id');
            $skipped = count($locked) === count($clientIds) ? [] : ['busy' => array_values(array_diff($clientIds, $locked))];
            if (! $locked) {
                return ['issued' => 0, 'paid' => 0, 'open' => 0, 'collected' => '0.00'] + $skipped;
            }
            $issued = $this->issue->execute($locked, $this->directLinks, $this->statements);
            $payment = $this->settle->execute($locked, $this->directLinks, $this->statements);

            return [
                'issued' => $issued,
                'paid' => $payment['paid'],
                'open' => $payment['open'],
                // The total across clients can exceed PHP_INT_MAX cents.
                'collected' => bcdiv($payment['cents'], '100', 2),
            ] + $skipped;
        }, $skipBusy);
    }
}
