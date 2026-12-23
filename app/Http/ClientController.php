<?php

declare(strict_types=1);

namespace App\Http;

use App\Accounts\Charge;
use App\Accounts\GetClient;
use App\Accounts\InvoicePage;
use App\Accounts\TopUp;
use Illuminate\Http\Request;
use InvalidArgumentException;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;

final class ClientController
{
    public function topUp(Request $request, TopUp $action, string $id): Response
    {
        $id = $this->clientId($id);
        $input = AmountInput::from($request);

        return ApiErrors::response($action->execute($id, $input->cents, $input->key));
    }

    public function charge(Request $request, Charge $action, string $id): Response
    {
        $id = $this->clientId($id);
        $input = AmountInput::from($request);

        return ApiErrors::response($action->execute($id, $input->cents, $input->key));
    }

    public function show(Request $request, GetClient $action, string $id): JsonResponse
    {
        $id = $this->clientId($id);
        try {
            $page = InvoicePage::from($id, $request->query());
        } catch (InvalidArgumentException $e) {
            throw new InvalidInput(422, 'invalid_page', $e->getMessage());
        }

        return new JsonResponse($action->execute($id, $page), 200, ['Cache-Control' => 'no-store']);
    }

    private function clientId(string $id): int
    {
        if ((string) (int) $id !== $id || (int) $id < 1) {
            throw new NotFoundHttpException;
        }

        return (int) $id;
    }
}
