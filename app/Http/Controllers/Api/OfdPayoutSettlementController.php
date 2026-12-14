<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api;

use App\Modules\Integration\Services\OfdPayoutSettlementService;
use App\Modules\Organization\Models\User;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

final class OfdPayoutSettlementController
{
    public function __invoke(Request $request, string $provider, OfdPayoutSettlementService $settlements): JsonResponse
    {
        $actor = $request->user();
        abort_unless($actor instanceof User && $this->hasPayoutAbility($actor->currentAccessToken()), 403);
        $signature = $request->header('X-Signature');
        $timestamp = $request->header('X-Timestamp');
        abort_unless(is_string($signature) && preg_match('/^[0-9a-f]{64}$/D', $signature) === 1
            && is_string($timestamp) && preg_match('/^\d{10}$/D', $timestamp) === 1
            && abs(time() - (int) $timestamp) <= 300, 401);

        $reference = ['required', 'string', 'max:100', 'regex:/^[A-Za-z0-9_.:-]+$/D'];
        $amount = ['required', 'string', 'regex:/^(0|[1-9]\d{0,11})\.\d{2}$/D'];
        $data = $request->validate([
            'merchant_id' => $reference,
            'payout_reference' => $reference,
            'bank_reference' => $reference,
            'currency' => ['required', 'in:IDR'],
            'amount' => [...$amount, 'numeric', 'gt:0'],
            'legs' => ['required', 'array', 'list', 'min:1', 'max:100'],
            'legs.*' => ['required', 'array:order_reference,capture,fee,promotion,refund,chargeback,payout'],
            'legs.*.order_reference' => [...$reference, 'distinct:strict'],
            'legs.*.capture' => $amount,
            'legs.*.fee' => $amount,
            'legs.*.promotion' => $amount,
            'legs.*.refund' => $amount,
            'legs.*.chargeback' => $amount,
            'legs.*.payout' => $amount,
        ]);

        $replayed = $settlements->settle($actor, $provider, $data, $request->getContent(), $timestamp, $signature);

        return response()->json(['status' => $replayed ? 'already_settled' : 'settled'], $replayed ? 200 : 201);
    }

    private function hasPayoutAbility(mixed $token): bool
    {
        return $token instanceof \Laravel\Sanctum\PersonalAccessToken && $token->can('ofd:payouts:settle');
    }
}
