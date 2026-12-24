<?php

declare(strict_types=1);

namespace App\Http;

use App\Accounts\Receipt;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;
use PDOException;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpKernel\Exception\HttpExceptionInterface;
use Throwable;

final class ApiErrors
{
    public static function response(Receipt $receipt, array $headers = []): Response
    {
        return new Response($receipt->body, $receipt->status, [
            'Content-Type' => $receipt->status === 200 ? 'application/json' : 'application/problem+json',
            'Cache-Control' => 'no-store',
        ] + $headers);
    }

    public static function render(Throwable $e): Response
    {
        if ($e instanceof InvalidInput) {
            return self::response(Receipt::problem($e->getStatusCode(), $e->problemCode, $e->getMessage()));
        }

        $status = $e instanceof HttpExceptionInterface ? $e->getStatusCode() : 500;
        $headers = $e instanceof HttpExceptionInterface ? $e->getHeaders() : [];
        if ($e instanceof PDOException) {
            $state = (string) ($e->errorInfo[0] ?? $e->getCode());
            // PostgreSQL always sends its own code. HY000 means the connection was lost before it could.
            if (str_starts_with($state, '08') || str_starts_with($state, '53')
                || in_array($state, ['7', 'HY000', '40001', '40003', '40P01', '55P03', '57014', '57P01', '57P02', '57P03'], true)) {
                $status = 503;
            }
        }

        $code = match ($status) {
            404 => 'not_found',
            405 => 'method_not_allowed',
            413 => 'body_too_large',
            503 => 'service_unavailable',
            default => $status >= 500 ? 'internal_error' : 'request_error',
        };
        $extra = [];
        if ($status >= 500) {
            $extra['request_id'] = $headers['X-Request-ID'] = (string) Str::uuid();
            // Log the controller action and SQLSTATE only. Query exceptions include SQL and bindings.
            Log::error('Warehouse request failed', $extra + [
                'operation' => request()->route()?->getActionMethod() ?? 'unrouted',
                'status' => $status,
                'exception_class' => $e::class,
                'sqlstate' => preg_match('/\A[A-Z0-9]{5}\z/', $state ?? '') ? $state : null,
            ]);
        }

        return self::response(Receipt::problem($status, $code, Response::$statusTexts[$status] ?? 'Request failed', $extra), $headers);
    }
}
