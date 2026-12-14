<?php

declare(strict_types=1);

namespace App\Platform\Workflow;

use App\Modules\Organization\Models\User;
use App\Platform\Audit\ImmutableAuditWriter;
use App\Platform\Authorization\AbilityEvaluator;
use App\Platform\Configuration\TypedConfigService;
use App\Platform\Workflow\Exceptions\SegregationOfDutiesViolationException;
use DomainException;

/**
 * Enterprise Maker-Checker Guard for Segregation of Duties (SoD) and Payload Tamper Detection (EXT-04, ADR-110).
 */
class MakerCheckerGuard
{
    public function isEnforcedFor(int $tenantId): bool
    {
        return (bool) app(TypedConfigService::class)->get('finance.enforce_maker_checker', $tenantId);
    }

    public function assertFinancialApproval(
        int $tenantId,
        ?int $storeId,
        int $makerId,
        int $checkerId,
        string $ability,
        string $subjectType,
        ?int $subjectId = null,
        bool $auditOverride = true,
    ): void {
        if (! $this->isEnforcedFor($tenantId)) {
            return;
        }

        $evaluator = app(AbilityEvaluator::class);
        $context = ['tenant_id' => $tenantId, 'store_id' => $storeId];
        $users = User::query()->where('tenant_id', $tenantId)->where('is_active', true)->with('role');
        $checker = (clone $users)->find($checkerId);
        if ($checker === null || ! $evaluator->can($checker, $ability, $context)) {
            throw new DomainException('The checker is not authorized to approve this transaction.');
        }
        if ($makerId !== $checkerId) {
            return;
        }

        $anotherChecker = (clone $users)->whereKeyNot($checkerId)->lazyById()
            ->contains(fn (User $candidate): bool => $evaluator->can($candidate, $ability, ['tenant_id' => $tenantId]));
        $this->assertCanApprove($makerId, $checkerId, ! $anotherChecker);

        if ($auditOverride && app(ImmutableAuditWriter::class)->write(
            tenantId: $tenantId,
            action: 'SOLO_OWNER_OVERRIDE',
            userId: $checkerId,
            storeId: $storeId,
            subjectType: $subjectType,
            subjectId: $subjectId,
            payload: ['ability' => $ability, 'maker_id' => $makerId],
        ) === null) {
            throw new DomainException('The solo-owner override could not be recorded.');
        }
    }

    /**
     * Enforces Segregation of Duties (SoD) invariant between requester and approver.
     *
     * @param  int  $requesterId  User ID who submitted or created the approval request
     * @param  int  $approverId  User ID attempting to approve the request
     * @param  bool  $allowSelfApprovalForMicroTenant  Explicit exemption for 1-person micro-tenants
     *
     * @throws SegregationOfDutiesViolationException
     */
    public function assertCanApprove(
        int $requesterId,
        int $approverId,
        bool $allowSelfApprovalForMicroTenant = false
    ): void {
        if ($requesterId === $approverId && ! $allowSelfApprovalForMicroTenant) {
            throw SegregationOfDutiesViolationException::forUser($approverId);
        }
    }

    /**
     * Computes a deterministic SHA-256 hash of the approval subject payload snapshot.
     * Recursively sorts array keys so hashing is order-independent and deterministic.
     *
     * @param  array<string|int, mixed>  $payload
     */
    public function computePayloadHash(array $payload): string
    {
        $normalized = $this->normalizeArray($payload);

        return hash('sha256', (string) json_encode($normalized, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE));
    }

    /**
     * Verifies that the current payload matches the expected snapshot hash.
     *
     * @param  string  $expectedHash  Pre-computed snapshot SHA-256 hash
     * @param  array<string|int, mixed>  $currentPayload  Current payload to verify
     */
    public function verifyPayloadIntegrity(string $expectedHash, array $currentPayload): bool
    {
        $currentHash = $this->computePayloadHash($currentPayload);

        return hash_equals($expectedHash, $currentHash);
    }

    /**
     * Recursively sorts array keys for deterministic serialization.
     *
     * @param  array<string|int, mixed>  $data
     * @return array<string|int, mixed>
     */
    private function normalizeArray(array $data): array
    {
        ksort($data);

        foreach ($data as $key => $value) {
            if (is_array($value)) {
                $data[$key] = $this->normalizeArray($value);
            }
        }

        return $data;
    }
}
