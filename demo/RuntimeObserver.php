<?php
declare(strict_types=1);

use Illuminate\Database\Events\TransactionCommitting;
use Illuminate\Http\Request;
use Illuminate\Routing\Events\RouteMatched;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Symfony\Component\HttpFoundation\Response;
use Workerman\Protocols\Http\Request as Incoming;

require_once __DIR__.'/Trace.php';

/** Test hooks are available only on the private demo loopback listeners. */
final class RuntimeObserver
{
    private Trace $trace;
    private bool $loseAck = false;
    private string $path;
    private readonly bool $weekly;

    public function __construct(int $port)
    {
        $this->weekly = $port >= 8085;
        if (getenv('DB_HOST') !== ($this->weekly ? 'weekly-db' : 'sandbox')) {
            throw new RuntimeException('Unexpected demo host');
        }
        // Exactly one listener set per process. Never retain a previous request's trace.
        $this->trace = new Trace();
        Event::listen(RouteMatched::class, fn ($event) =>
            $this->trace->record('Laravel · '.$event->route->getActionName()));
        Event::listen(TransactionCommitting::class, function ($event) {
            if (!$this->loseAck) {
                return;
            }
            $this->loseAck = false;
            $event->connection->getPdo()->commit();
            $this->trace->record('COMMIT confirmed by PDO · injected acknowledgement loss before Laravel sees success');
            $lost = new PDOException('Demo acknowledgement lost');
            $lost->errorInfo = ['08007'];
            throw $lost;
        });
    }

    public function begin(Incoming $wire): bool
    {
        $id = (string) $wire->header('x-demo-db', '');
        $file = (string) $wire->header('x-demo-trace', '');
        if (!preg_match('/\A[0-9a-f]{32}\z/', $id) || !preg_match('/\A[0-9a-f]{32}\z/', $file)) {
            return false;
        }
        $this->trace->beginRequest();
        $this->trace->record('TPE · resident Laravel worker · original billing core');
        $this->path = '/tmp/'.$file;
        $this->loseAck = !$this->weekly && $wire->header('x-demo-lose-ack') === '1';
        if ($this->weekly) {
            return config('database.connections.pgsql.host') === 'weekly-db'
                && config('database.connections.pgsql.database') === 'weekly_'.$id
                && app()->configurationIsCached();
        }
        $target = 'demo_'.$id;
        if (config('database.connections.pgsql.database') !== $target) {
            DB::purge('pgsql');
            config(['database.connections.pgsql.database' => $target]);
        }
        return true;
    }

    public function finish(Request $request, Response $response): void
    {
        $this->loseAck = false;
        $label = $request->getMethod().' '.$request->getRequestUri();
        $op = $this->trace->finish($label, $response->getStatusCode(), '');
        file_put_contents($this->path, json_encode($op, JSON_THROW_ON_ERROR));
    }
}
