<?php

namespace App\Http\Controllers;

use App\Models\ActivityLog;
use App\Models\BookingPayment;
use App\Models\SlotHold;
use App\Models\User;
use App\Models\ConsentForm;
use App\Services\SchedulingEngineService;
use App\Support\PublicStorageUrl;
use App\Support\TpsCache;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;

class ClientAppointmentController extends Controller
{
    private const SERVICE_NAMES = [
        'psychotherapy' => 'Psychotherapy',
        'aba'           => 'ABA Therapy',
        'assessment'    => 'Assessment',
    ];

    // upcoming | completed | cancelled
    private function tab(BookingPayment $p): string
    {
        if ($p->cancelled_at || $p->status === 'rejected' || $p->approval_status === 'declined') {
            return 'cancelled';
        }
        if ($p->completed_at) {
            return 'completed';
        }
        if ($p->end_at->isPast()) {
            return $p->approval_status === 'approved' ? 'completed' : 'cancelled'; // The appointment elapsed without approval.
        }
        return 'upcoming';
    }

    private function label(BookingPayment $p): string
    {
        if ($p->cancelled_at)                    return 'Cancelled';
        if ($p->status === 'rejected')           return 'Payment not verified';
        if ($p->approval_status === 'declined')  return 'Declined';
        if ($p->completed_at)                    return 'Completed';
        if ($p->end_at->isPast())                return $p->approval_status === 'approved' ? 'Completed' : 'Expired';
        if ($p->status === 'to_verify')          return 'Pending payment verification';
        if ($p->approval_status === 'approved')  return 'Confirmed';
        return 'Pending approval';
    }

    // Cancellation/rescheduling is allowed only for upcoming appointments that have not started.
    private function canChange(BookingPayment $p): bool
    {
        return $this->tab($p) === 'upcoming' && $p->start_at->isFuture();
    }

    private function canCancel(BookingPayment $p): bool
    {
        return $this->canChange($p) && !$p->start_at->isToday();
    }

    private function isAba(BookingPayment $p, $serviceNames): bool
    {
        $name = $serviceNames[$p->service_id] ?? self::SERVICE_NAMES[$p->service_id] ?? '';

        return $p->service_id === 'aba'
            || strtolower(preg_replace('/[^a-z0-9]/i', '', (string) $name)) === 'abatherapy';
    }

    private function isPsychotherapy(BookingPayment $p, $serviceNames): bool
    {
        $name = $serviceNames[$p->service_id] ?? self::SERVICE_NAMES[$p->service_id] ?? '';

        return $p->service_id === 'psychotherapy'
            || str_contains(strtolower(preg_replace('/[^a-z0-9]/i', '', (string) $name)), 'psychotherapy');
    }

    private function consentStatus(BookingPayment $p, $consentIds, $serviceNames): string
    {
        if (!$this->isAba($p, $serviceNames) && !$this->isPsychotherapy($p, $serviceNames)) {
            return 'not_required';
        }

        return $consentIds->contains($p->id) ? 'submitted' : 'pending';
    }

    private function format(BookingPayment $p, $psychs, $consentIds, $serviceNames): array
{
    $psych = $p->psychologist_user_id ? ($psychs[$p->psychologist_user_id] ?? null) : null;
    $serviceName = self::SERVICE_NAMES[$p->service_id] ?? $serviceNames[$p->service_id] ?? $p->service_id;

    return [
        'id'                   => $p->id,
        'reference'            => $p->reference,
        'tab'                  => $this->tab($p),
        'label'                => $this->label($p),
        'service_id'           => $p->service_id,
        'service_name'         => $p->assessment_type_name ? ($serviceName . ' (' . $p->assessment_type_name . ')') : $serviceName,
        'assessment_type'      => $p->assessment_type_name,
        'provider_id'          => $p->provider_id,
        'psychologist_user_id' => $p->psychologist_user_id,
        'psychologist'         => $psych ? trim($psych->first_name . ' ' . $psych->last_name) : null,
        'date'                 => $p->start_at->format('Y-m-d'),
        'start_time'           => $p->start_at->format('H:i'),
        'end_time'             => $p->end_at->format('H:i'),
        'payment_type'         => $p->payment_type,
        'method'               => $p->method_name,
        'reference_number'     => $p->reference_number,
        'total_amount'         => $p->total_amount,
        'amount_paid'          => $p->amount_paid,
        'balance'              => $p->balance,
        'receipt_url'          => $p->receipt_path
            ? PublicStorageUrl::fromPath((string) $p->receipt_path)
            : null,
        'consent_status'       => $this->consentStatus($p, $consentIds, $serviceNames),
        'reschedule_count'     => $p->reschedule_count,
        'cancel_reason'        => $p->cancel_reason,
        'can_reschedule'       => $this->canChange($p),
        'can_cancel'           => $this->canCancel($p),
    ];
}

private function consentLookup($rows)
{
    return ConsentForm::whereIn('booking_payment_id', $rows->pluck('id'))->pluck('booking_payment_id');
}

private function serviceNameLookup($rows)
{
    return DB::table('services')
        ->whereIn('slug', $rows->pluck('service_id')->unique())
        ->pluck('name', 'slug');
}
    private function psychLookup($rows)
    {
        return User::whereIn('id', $rows->pluck('psychologist_user_id')->filter()->unique())
            ->get()->keyBy('id');
    }

    // GET /api/my-appointments
    public function index(Request $request)
    {
        BookingPayment::completeEnded();
        $user = $request->user();

        $identity = implode(':', [$user->role, $user->id]);

        return response()->json(TpsCache::remember('appointments', 'client:index:' . $identity, 15, function () use ($user) {
        $rows = BookingPayment::where('user_id', $user->id)
            ->where(function ($query) {
                $query->where('approval_status', 'approved')
                    ->orWhere('status', 'rejected')
                    ->orWhere('approval_status', 'declined')
                    ->orWhereNotNull('cancelled_at')
                    ->orWhere('end_at', '<=', now());
            })
            ->orderByDesc('start_at')
            ->limit(200)
            ->get();


        $psychs   = $this->psychLookup($rows);
        $consents = $this->consentLookup($rows);
        $serviceNames = $this->serviceNameLookup($rows);

        return [
            'appointments' => $rows->map(fn ($p) => $this->format($p, $psychs, $consents, $serviceNames))->values(),
        ];
        }));
    }

    // POST /api/my-appointments/{id}/cancel
    public function cancel(Request $request, $id)
    {
        $reason = $request->validate(['reason' => ['nullable', 'string', 'max:255']])['reason'] ?? null;

        return DB::transaction(function () use ($request, $id, $reason) {
            $p = BookingPayment::where('user_id', $request->user()->id)
                ->lockForUpdate()->findOrFail($id);

            if (!$this->canCancel($p)) {
                return response()->json(['message' => 'This appointment can no longer be cancelled.'], 422);
            }

            $p->forceFill([
                'cancelled_at'  => now(),
                'cancel_reason' => $reason,
            ])->save();

            $user = $request->user();
            ActivityLog::log(
                $user,
                'appointment_cancelled',
                'appointment',
                'Cancelled Appointment',
                "Client {$user->first_name} {$user->last_name} cancelled appointment (Ref: {$p->reference}). Reason: " . ($reason ?: 'No reason specified'),
                $p->reference,
                ['client_name' => trim($user->first_name . ' ' . $user->last_name), 'reason' => $reason]
            );

              $rows = collect([$p]);
              return response()->json(['appointment' => $this->format($p, $this->psychLookup($rows), $this->consentLookup($rows), $this->serviceNameLookup($rows))]);
        });
    }

    // POST /api/my-appointments/{id}/reschedule   body: { hold_id }
    public function reschedule(Request $request, $id)
    {
        $data = $request->validate(['hold_id' => ['required', 'integer']]);
        $user = $request->user();

        return DB::transaction(function () use ($data, $user, $id) {
            $p = BookingPayment::where('user_id', $user->id)->lockForUpdate()->findOrFail($id);

            if (!$this->canChange($p)) {
                return response()->json(['message' => 'This appointment can no longer be rescheduled.'], 422);
            }

            $hold = SlotHold::where('id', $data['hold_id'])
                ->where('user_id', $user->id)
                ->where('expires_at', '>', now())
                ->lockForUpdate()
                ->first();

            if (!$hold) {
                return response()->json([
                    'message' => 'Your held time has expired. Please pick a date and time again.',
                ], 409);
            }

            if ($hold->service_id !== $p->service_id) {
                return response()->json(['message' => 'The new time must be for the same service.'], 422);
            }

            // Psychotherapy: kailangang parehong psychologist
            if ($p->service_id === 'psychotherapy' && (int) $hold->provider_id !== (int) $p->provider_id) {
                return response()->json(['message' => 'Please choose a time with the same psychologist.'], 422);
            }

            // --- Scheduling-engine double-check for the NEW slot ---
            $engineResult = app(SchedulingEngineService::class)->solve(
                serviceSlug:      $hold->service_id,
                date:             \Carbon\Carbon::parse($hold->start_at)->format('Y-m-d'),
                startTime:        \Carbon\Carbon::parse($hold->start_at)->format('H:i'),
                endTime:          \Carbon\Carbon::parse($hold->end_at)->format('H:i'),
                providerId:       $hold->provider_id,
                excludeBookingId: $p->id,  // exclude the current booking being rescheduled
                userId:           $user->id, // needed for Stage 2 history recommendations
            );

            if ($engineResult !== null && SchedulingEngineService::isNotFeasible($engineResult)) {
                $recs = SchedulingEngineService::allRecommendations($engineResult);
                Log::info('ClientAppointmentController@reschedule: engine flagged NOT_FEASIBLE', [
                    'booking_payment_id' => $p->id,
                    'hold_id'            => $hold->id,
                    'user_id'            => $user->id,
                    'recs_count'         => count($recs),
                ]);
                return response()->json([
                    'message'         => 'That time was just taken or is no longer available. Please pick another.',
                    'recommendations' => $recs,
                ], 409);
            }
            // -------------------------------------------------------

            $p->forceFill([
                'original_start_at' => $p->original_start_at ?? $p->start_at,
                'start_at'          => $hold->start_at,
                'end_at'            => $hold->end_at,
                'provider_id'       => $hold->provider_id, // ABA/Assessment: a different Admin may be assigned.
                'reschedule_count'  => $p->reschedule_count + 1,
                'rescheduled_at'    => now(),
                'reminder_sent_at'  => null,
                'one_hour_reminder_sent_at' => null,
            ])->save();

            $hold->delete();

            ActivityLog::log(
                $user,
                'appointment_rescheduled',
                'appointment',
                'Rescheduled Appointment',
                "Client {$user->first_name} {$user->last_name} rescheduled appointment (Ref: {$p->reference}) to " . $p->start_at->format('M d, Y h:i A'),
                $p->reference,
                [
                    'client_name' => trim($user->first_name . ' ' . $user->last_name),
                    'new_start'   => $p->start_at->toIso8601String(),
                ]
            );

              $rows = collect([$p]);
              return response()->json(['appointment' => $this->format($p, $this->psychLookup($rows), $this->consentLookup($rows), $this->serviceNameLookup($rows))]);
        });
    }
}