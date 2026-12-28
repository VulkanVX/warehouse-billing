<?php

use App\Billing\WeeklyRun;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

return new class extends Migration
{
    public function up(): void
    {
        DB::unprepared(file_get_contents(database_path('warehouse.sql')));
        // A new installation owes nothing for the Monday before it existed.
        DB::table('billing_runs')->insert(['due_at' => WeeklyRun::dueAt()->toIso8601String(), 'pending' => '[]']);
    }

    public function down(): void
    {
        DB::unprepared(<<<'SQL'
            DROP TABLE arrival_hints, invoice_lines, request_receipts, wallet_entries, orders, invoices, clients,
                billing_runs, seed_markers;
            DROP FUNCTION guard_order(), guard_invoice(), reject_edit(),
                guard_invoice_links(), require_invoice_orders(), remember_arrivals(),
                protect_line_index(), reset_line_index();
            SQL);
    }
};
