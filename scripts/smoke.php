<?php

declare(strict_types=1);

// Run through scripts/smoke.sh on an isolated fresh demo, never a customer's database.
if (getenv('SMOKE_DEMO') !== '1') {
    throw new RuntimeException('Use sh scripts/smoke.sh to start an isolated smoke test.');
}

function expectSame(mixed $actual, mixed $expected): void
{
    if ($actual !== $expected) {
        throw new RuntimeException('Expected '.json_encode($expected).', received '.json_encode($actual));
    }
}

function requestDemo(string $path, int $status = 200, ?string $body = null, ?string $key = null): array
{
    $ctx = stream_context_create(['http' => [
        'method' => $body === null ? 'GET' : 'POST',
        'header' => "Content-Type: application/json\r\n".($key === null ? '' : "Idempotency-Key: $key\r\n"),
        'content' => $body ?? '',
        'timeout' => 5,
        'ignore_errors' => true,
    ]]);
    $raw = file_get_contents('http://127.0.0.1:8000'.$path, false, $ctx);
    expectSame((int) explode(' ', $http_response_header[0])[1], $status);

    return json_decode($raw, true, flags: JSON_THROW_ON_ERROR);
}

function billDemo(): array
{
    exec('php artisan invoices:generate --json', $lines, $code);
    expectSame($code, 0);

    return json_decode(implode('', $lines), true, flags: JSON_THROW_ON_ERROR);
}

if (in_array('--after-restart', $argv, true)) {
    expectSame(requestDemo('/clients/2')['balance'], '0.00');
    expectSame(requestDemo('/clients/2')['invoices'][0]['status'], 'paid');
    expectSame(requestDemo('/clients/1')['balance'], '64.99');
    expectSame(requestDemo('/clients/2/top-up', 200, '{"amount":30}', 'demo-30')['balance'], '0.00');
    expectSame(requestDemo('/clients/2')['balance'], '0.00');
    expectSame(billDemo()['collected'], '0.00');
    echo "Persistence, retry receipt and restart checks passed.\n";
    exit;
}

expectSame(requestDemo('/clients/2')['balance'], '50.00');
expectSame(requestDemo('/clients/1')['invoices'], []);
// A fresh demo owes nothing for last Monday, so the scheduler leaves it for the reviewer.
exec('php artisan invoices:generate --if-due --json', $due, $code);
expectSame([$due, $code], [[], 0]);
expectSame(requestDemo('/clients/1')['invoices'], []);
expectSame(billDemo(), ['clients' => 3, 'issued' => 3, 'paid' => 2, 'open' => 1, 'failed' => 0, 'collected' => '47.00']);
expectSame(billDemo()['collected'], '0.00');
$invoice = requestDemo('/clients/2')['invoices'][0];
expectSame($invoice['status'], 'open');
expectSame($invoice['total'], '80.00');
expectSame($invoice['order_ids'], [4]);
$summary = requestDemo('/clients/2?include_orders=0')['invoices'][0];
unset($invoice['order_ids']);
expectSame($summary, $invoice);
$credit = requestDemo('/clients/2/top-up', 200, '{"amount":"30.00"}', 'demo-30');
expectSame($credit['balance'], '0.00');
expectSame($credit['settled_invoice_ids'], [$invoice['id']]);
expectSame(requestDemo('/clients/2/top-up', 200, '{"amount":30}', 'demo-30'), $credit);
expectSame(requestDemo('/clients/2/top-up', 409, '{"amount":31}', 'demo-30')['code'], 'idempotency_conflict');
expectSame(requestDemo('/clients/2/charge', 409, '{"amount":1}')['shortfall'], '1.00');
expectSame(requestDemo('/clients/1/charge', 200, '{"amount":0.01}')['balance'], '64.99');
requestDemo('/clients/1/charge', 422, '{"amount":0.001}');
requestDemo('/clients/1/top-up', 422, '{"amount":"92233720368547758.08"}');
requestDemo('/clients/1/top-up', 400, '{"amount":1,"amount":2}');
requestDemo('/clients/1/top-up', 405);
requestDemo('/clients/1', 405, '{"amount":1,"_method":"GET"}');
requestDemo('/clients/1/top-up', 422, '{"amount":1,"_method":"PUT"}');
requestDemo('/clients/99999', 404);
expectSame(requestDemo('/clients/3')['invoices'], []);
echo "HTTP, billing, shortfall, replay and error checks passed.\n";
