<?php

declare(strict_types=1);

namespace Database\Seeders;

use App\Shared\ClientTransaction;
use App\Wallet\Wallet;
use App\Wallet\WalletWriter;
use Illuminate\Database\Seeder;
use Illuminate\Support\Facades\DB;
use RuntimeException;

final class DatabaseSeeder extends Seeder
{
    public function run(ClientTransaction $transactions, WalletWriter $writer): void
    {
        if (app()->isProduction()) {
            throw new RuntimeException('Demo fixtures are disabled in production.');
        }

        DB::transaction(function () use ($transactions, $writer) {
            if (! DB::table('seed_markers')->insertOrIgnore(['name' => 'demo-v1'])) {
                return;
            }

            $fixtures = [
                ['Austėja', 10000, [['arrived', 2000], ['arrived', 1500], ['problem', 5000]]],
                ['Mantas', 5000, [['arrived', 8000]]],
                ['Ieva', 0, [['ordered', 1200], ['problem', 800]]],
                ['Jonas', 1200, [['arrived', 1200]]],
            ];

            // The demo URLs must survive a failed seed. Sequence increments do not roll back.
            foreach ($fixtures as $index => [$name, $opening, $orders]) {
                $id = $index + 1;
                DB::table('clients')->insert(['id' => $id, 'name' => $name]);
                if ($opening > 0) {
                    $transactions->run($id, fn (Wallet $wallet) => $writer->open($wallet, $opening));
                }

                foreach ($orders as [$status, $amount]) {
                    DB::table('orders')->insert([
                        'client_id' => $id,
                        'status' => $status,
                        'amount_cents' => $amount,
                    ]);
                }
            }

            DB::statement("SELECT setval(pg_get_serial_sequence('clients', 'id'), max(id)) FROM clients");
        });
    }
}
