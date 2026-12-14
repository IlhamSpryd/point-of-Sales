<?php

declare(strict_types=1);

namespace App\Modules\Sales\Controllers;

use App\Http\Controllers\Controller;
use App\Modules\Sales\Models\Shift;
use App\Modules\Sales\Services\ShiftService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Gate;
use Illuminate\View\View;

class ShiftController extends Controller
{
    public function __construct(protected ShiftService $shiftService) {}

    /**
     * Menampilkan dashboard manajemen shift.
     */
    public function index(): View
    {
        abort_unless(
            Gate::any(['viewAny', 'open'], Shift::class),
            403,
            'This action is unauthorized.'
        );

        return view('shifts.index');
    }

    /**
     * Membuka shift baru untuk pengguna saat ini melalui ShiftService.
     */
    public function open(Request $request): JsonResponse
    {
        Gate::authorize('open', Shift::class);

        $validated = $request->validate([
            'opening_balance' => 'required|integer|min:0',
        ]);

        try {
            $shift = $this->shiftService->openShift((int) Auth::id(), (int) $validated['opening_balance']);
        } catch (\DomainException $e) {
            return response()->json([
                'success' => false,
                'message' => $e->getMessage(),
                'require_pin_setup' => true,
            ], 422);
        }

        if (! $shift) {
            return response()->json([
                'success' => false,
                'message' => 'You already have an active register shift or the shift could not be opened.',
            ], 422);
        }

        return response()->json([
            'success' => true,
            'message' => 'Register shift opened successfully.',
            'shift' => $shift,
        ]);
    }

    /**
     * Menutup shift aktif melalui ShiftService.
     */
    public function close(Request $request, Shift $shift): JsonResponse
    {
        Gate::authorize('close', $shift);

        $validated = $request->validate([
            'closing_balance' => 'required|integer|min:0',
            'notes' => 'nullable|string|max:500',
            'supervisor_pin' => 'nullable|digits:6',
        ]);

        try {
            $closed = $this->shiftService->closeShiftForCashier(
                (int) Auth::id(),
                (int) $validated['closing_balance'],
                $validated['notes'] ?? null,
                $validated['supervisor_pin'] ?? null,
            );
        } catch (\DomainException $exception) {
            return response()->json(['success' => false, 'message' => $exception->getMessage()], 422);
        }

        if (! $closed) {
            return response()->json([
                'success' => false,
                'message' => 'Failed to close register shift or no active shift found.',
            ], 422);
        }

        return response()->json([
            'success' => true,
            'message' => 'Register shift closed successfully.',
            'shift' => $closed,
        ]);
    }

    /**
     * Mencatat pergerakan kas laci (cash in / cash out) melalui ShiftService.
     */
    public function recordCashMovement(Request $request, Shift $shift): JsonResponse
    {
        Gate::authorize('recordCashMovement', $shift);

        $validated = $request->validate([
            'type' => 'required|string|in:cash_in,cash_out',
            'amount' => 'required|integer|min:1',
            'category' => 'required|string|max:100',
            'reason' => 'required|string|max:255',
            'receipt_reference' => 'nullable|string|max:100',
        ]);

        try {
            $movement = $this->shiftService->recordCashMovement(
                (int) Auth::id(),
                $shift->id,
                $validated['type'],
                (int) $validated['amount'],
                $validated['category'],
                $validated['reason'],
                $validated['receipt_reference'] ?? null
            );

            return response()->json([
                'success' => true,
                'message' => 'Cash movement recorded successfully.',
                'movement' => $movement,
            ]);
        } catch (\Throwable $e) {
            return response()->json([
                'success' => false,
                'message' => $e->getMessage(),
            ], 422);
        }
    }

    /**
     * Menampilkan ringkasan kas laci shift.
     */
    public function show(Shift $shift): JsonResponse
    {
        Gate::authorize('view', $shift);

        $summary = $this->shiftService->getCashSummary($shift);

        return response()->json([
            'success' => true,
            'shift' => $shift,
            'summary' => $summary,
        ]);
    }

    /**
     * Menginisiasi serah terima shift ke kasir lain.
     */
    public function initiateHandover(Request $request, Shift $shift): JsonResponse
    {
        Gate::authorize('handover', $shift);

        $validated = $request->validate([
            'to_user_id' => 'required|integer',
            'counted_cash_at_handover' => 'required|integer|min:0',
            'notes' => 'nullable|string|max:500',
            'pin' => 'nullable|string',
        ]);

        try {
            $handover = $this->shiftService->initiateHandover(
                $shift->id,
                (int) Auth::id(),
                (int) $validated['to_user_id'],
                (int) $validated['counted_cash_at_handover'],
                $validated['pin'] ?? null,
                $validated['notes'] ?? null
            );

            return response()->json([
                'success' => true,
                'message' => 'Shift handover initiated successfully.',
                'handover' => $handover,
            ]);
        } catch (\Throwable $e) {
            return response()->json([
                'success' => false,
                'message' => $e->getMessage(),
            ], 422);
        }
    }

    /**
     * Menerima serah terima shift.
     */
    public function acceptHandover(Request $request, int $handoverId): JsonResponse
    {
        $validated = $request->validate([
            'pin' => 'nullable|string',
            'supervisor_pin' => 'nullable|string',
            'supervisor_user_id' => 'nullable|integer',
        ]);

        try {
            $shift = $this->shiftService->acceptHandover(
                $handoverId,
                (int) Auth::id(),
                $validated['pin'] ?? null,
                $validated['supervisor_pin'] ?? null,
                isset($validated['supervisor_user_id']) ? (int) $validated['supervisor_user_id'] : null
            );

            return response()->json([
                'success' => true,
                'message' => 'Shift handover accepted successfully.',
                'shift' => $shift,
            ]);
        } catch (\Throwable $e) {
            return response()->json([
                'success' => false,
                'message' => $e->getMessage(),
            ], 422);
        }
    }

    /**
     * Membatalkan serah terima shift.
     */
    public function cancelHandover(Request $request, int $handoverId): JsonResponse
    {
        try {
            $shift = $this->shiftService->cancelHandover($handoverId, (int) Auth::id());

            return response()->json([
                'success' => true,
                'message' => 'Shift handover cancelled.',
                'shift' => $shift,
            ]);
        } catch (\Throwable $e) {
            return response()->json([
                'success' => false,
                'message' => $e->getMessage(),
            ], 422);
        }
    }

    /**
     * Menutup shift secara paksa oleh Supervisor / Manager.
     */
    public function forceClose(Request $request, Shift $shift): JsonResponse
    {
        Gate::authorize('forceClose', $shift);

        $validated = $request->validate([
            'closing_balance' => 'required|integer|min:0',
            'supervisor_pin' => 'required|string',
            'reason' => 'required|string|max:500',
        ]);

        try {
            $closed = $this->shiftService->forceCloseShift(
                $shift->id,
                (int) Auth::id(),
                (int) $validated['closing_balance'],
                $validated['supervisor_pin'],
                $validated['reason']
            );

            return response()->json([
                'success' => true,
                'message' => 'Register shift force closed by supervisor.',
                'shift' => $closed,
            ]);
        } catch (\Throwable $e) {
            return response()->json([
                'success' => false,
                'message' => $e->getMessage(),
            ], 422);
        }
    }
}
