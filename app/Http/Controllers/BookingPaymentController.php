<?php

namespace App\Http\Controllers;

use App\Models\ActivityLog;
use App\Models\BookingPayment;
use App\Models\ClientProfile;
use App\Models\PaymentMethod;
use App\Models\Provider;
use App\Models\SlotHold;
use App\Models\User;
use App\Models\ProviderAvailability;
use App\Services\SchedulingEngineService;
use App\Support\PublicStorageUrl;
use App\Support\TpsCache;
use Illuminate\Http\Request;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;

class BookingPaymentController extends Controller
{
    private const SERVICE_NAMES = [
        'psychotherapy' => 'Psychotherapy',
        'aba'           => 'ABA Therapy',
        'assessment'    => 'Assessment',
    ];

    private function isFullPaymentOnlyService(string $serviceSlug): bool
    {
        if (in_array($serviceSlug, PaymentSettingsController::FULL_ONLY, true)) {
            return true;
        }

        $service = DB::table('services')->where('slug', $serviceSlug)->first();
        $normalizedName = strtolower(preg_replace(
            '/[^a-z0-9]/i',
            '',
            (string) ($service->name ?? '')
        ));

        return $normalizedName === 'abatherapy';
    }

    private function isPsychotherapyService(string $serviceSlug, $service = null): bool
    {
        if ($serviceSlug === 'psychotherapy') {
            return true;
        }

        $service ??= DB::table('services')->where('slug', $serviceSlug)->first();
        $normalizedName = strtolower(preg_replace(
            '/[^a-z0-9]/i',
            '',
            (string) ($service->name ?? '')
        ));

        return str_contains($normalizedName, 'psychotherapy');
    }

    private function isAssessmentService(string $serviceSlug, $service = null): bool
    {
        if ($serviceSlug === 'assessment') {
            return true;
        }

        $service ??= DB::table('services')->where('slug', $serviceSlug)->first();
        $normalizedName = strtolower(preg_replace(
            '/[^a-z0-9]/i',
            '',
            str_replace('&', 'and', (string) ($service->name ?? ''))
        ));

        return in_array($normalizedName, ['assessmentandconsultation', 'assessmentconsultation'], true);
    }

    // ---------------------------------------------------------------
    // CLIENT
    // ---------------------------------------------------------------

    // GET /api/booking/payment-options?service=psychotherapy
    public function options(Request $request)
    {
        $data = $request->validate([
            'service'            => ['required', 'string', 'max:50'],
            'assessment_type_id' => ['nullable', 'integer'],
        ]);
        $identity = implode(':', [
            $data['service'],
            (int) ($data['assessment_type_id'] ?? 0),
        ]);

        $service = DB::table('services')->where('slug', $data['service'])->first();
        if (!$service || !$service->enabled) {
            return response()->json(['message' => 'This service is not currently available.'], 404);
        }

        $isAssessment = $this->isAssessmentService($data['service'], $service);

        return response()->json(TpsCache::remember('catalog', 'payment-options:' . $identity, 60, function () use ($data, $service, $isAssessment) {
        $settings = DB::table('payment_settings')->first();
        if ($isAssessment) {
            $typePrice = !empty($data['assessment_type_id'])
                ? (float) DB::table('assessment_types')
                    ->where('id', $data['assessment_type_id'])
                    ->where('enabled', true)
                    ->value('price')
                : 0;
            $price = $typePrice > 0
                ? $typePrice
                : (float) DB::table('service_prices')->where('service_id', 'assessment')->value('price');
        } else {
            $price = (float) DB::table('service_prices')->where('service_id', $data['service'])->value('price');
        }
        $fixedDownpayment = $this->isPsychotherapyService($data['service'], $service)
            ? (float) ($settings->psychotherapy_downpayment_amount ?? 750)
            : ($isAssessment
                ? (float) ($settings->assessment_downpayment_amount ?? 750)
                : null);

        return [
            'downpayment_allowed' => !$this->isFullPaymentOnlyService($data['service'])
                && ($fixedDownpayment === null || ($fixedDownpayment > 0 && $fixedDownpayment < $price)),
            'price'               => $price,
            'downpayment_percent' => (int) ($settings->downpayment_percent ?? 50),
            'downpayment_amount'  => $fixedDownpayment,
            'note'                => $settings->note ?? '',
            'methods'             => PaymentMethod::where('enabled', true)
                ->orderBy('sort')->orderBy('id')->get()
                ->map(fn ($m) => $m->toArrayPublic())->values(),
        ];
        }));
    }

    // POST /api/booking/payments
    public function submit(Request $request)
    {

        $data = $request->validate([
            'hold_id'   => ['required', 'integer'],
            'type'      => ['required', 'in:full,down'],
            'method_id' => ['required', 'integer'],
            'receipt'   => ['required', 'string'],
        ]);

        $user = $request->user();

        if (!preg_match('/^data:image\/(jpeg|png|webp);base64,/', $data['receipt'])) {
            return response()->json(['message' => 'Please upload a JPG or PNG screenshot.'], 422);
        }
        $binary = base64_decode(substr($data['receipt'], strpos($data['receipt'], ',') + 1), true);
        if ($binary === false || strlen($binary) > 5 * 1024 * 1024 || @getimagesizefromstring($binary) === false) {
            return response()->json(['message' => 'That receipt image could not be used. Try a smaller one.'], 422);
        }

        // ── SHA-256 duplicate-receipt detection ───────────────────────────────────
        $receiptHash = hash('sha256', $binary);

        // Check if this exact image was already used (across any user) in an
        // active or verified payment. Rejected payments are excluded so a
        // client can re-submit after a rejection without being blocked.
        $duplicate = BookingPayment::where('receipt_hash', $receiptHash)
            ->whereNotIn('status', ['rejected'])
            ->first();

        if ($duplicate) {
            return response()->json([
                'message' => '⚠️ Duplicate receipt detected. This screenshot has already been used for a previous payment submission. Please use a new, unique proof of payment.',
                'duplicate' => true,
            ], 409);
        }
        // ──────────────────────────────────────────────────────────────────────────

        return DB::transaction(function () use ($data, $user, $binary, $receiptHash) {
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
            $clientProfile = ClientProfile::where('user_id', $user->id)
                ->where('slot_hold_id', $hold->id)
                ->first();
            if (!$clientProfile) {
                return response()->json(['message' => 'Please complete your details first.'], 422);
            }
            $service = DB::table('services')->where('slug', $hold->service_id)->first();
            if (!$service || !$service->enabled) {
                return response()->json(['message' => 'This service is no longer available.'], 409);
            }

            $isAssessment = $this->isAssessmentService($hold->service_id, $service);
            if ($isAssessment && $hold->assessment_type_id) {
                $typePrice = (float) DB::table('assessment_types')
                    ->where('id', $hold->assessment_type_id)
                    ->where('enabled', true)
                    ->value('price');
                $priceServiceId = $isAssessment ? 'assessment' : $hold->service_id;
                $price = $typePrice > 0
                    ? $typePrice
                    : (float) DB::table('service_prices')->where('service_id', $priceServiceId)->value('price');
            } else {
                $priceServiceId = $isAssessment ? 'assessment' : $hold->service_id;
                $price = (float) DB::table('service_prices')->where('service_id', $priceServiceId)->value('price');
            }

            if ($price <= 0) {
                return response()->json(['message' => 'The price for this service is not set yet.'], 422);
            }

            $percent  = (int) (DB::table('payment_settings')->value('downpayment_percent') ?: 50);
            $psychotherapyDownpayment = (float) (DB::table('payment_settings')->value('psychotherapy_downpayment_amount') ?: 750);
            $assessmentDownpayment = (float) (DB::table('payment_settings')->value('assessment_downpayment_amount') ?: 750);
            $fullOnly = $this->isFullPaymentOnlyService($hold->service_id);
            $isPsychotherapy = $this->isPsychotherapyService($hold->service_id, $service);
            $fixedDownpaymentService = $isPsychotherapy || $isAssessment;
            $downAmount = $isPsychotherapy
                ? $psychotherapyDownpayment
                : ($isAssessment
                    ? $assessmentDownpayment
                    : round($price * $percent / 100, 2));
            if ($data['type'] === 'down' && (
                $fullOnly
                || ($fixedDownpaymentService
                    ? $downAmount <= 0 || $downAmount >= $price
                    : $percent >= 100)
            )) {
                return response()->json(['message' => 'Downpayment is not available for this service. Please pay in full.'], 422);
            }

            $method = PaymentMethod::where('enabled', true)->find($data['method_id']);
            if (!$method) {
                return response()->json(['message' => 'That payment method is not available.'], 422);
            }

            $paid    = $data['type'] === 'full' ? $price : $downAmount;
            $balance = round($price - $paid, 2);

            $path = 'receipts/' . Str::random(40) . '.jpg';
            Storage::disk('public')->put($path, $binary);

            $psychUserId = $isPsychotherapy
                ? Provider::where('id', $hold->provider_id)->value('user_id')
                : null;

            $attrs = [
                'user_id'              => $user->id,
                'provider_id'          => $hold->provider_id,
                'psychologist_user_id' => $psychUserId,
                'service_id'           => $hold->service_id,
                'assessment_type_id'   => $hold->assessment_type_id,
                'assessment_type_name' => $hold->assessment_type_name,
                'start_at'             => $hold->start_at,
                'end_at'               => $hold->end_at,
                'payment_type'         => $data['type'],
                'total_amount'         => $price,
                'amount_paid'          => $paid,
                'balance'              => $balance,
                'method_name'          => $method->name,
                'wallet_number'        => null,
                'reference_number'     => null,
                'receipt_path'         => $path,
                'receipt_hash'         => $receiptHash,
            ];

            // If the same client pays again for the same time, update the rejected row.
            $existing = BookingPayment::where('user_id', $user->id)
                ->where('status', 'rejected')
                ->where('provider_id', $hold->provider_id)
                ->where('service_id', $hold->service_id)
                ->where('start_at', $hold->start_at)
                ->where('end_at', $hold->end_at)
                ->latest('id')
                ->lockForUpdate()
                ->first();

            if ($existing) {
                if ($existing->receipt_path) {
                    Storage::disk('public')->delete($existing->receipt_path);
                }

                $existing->forceFill($attrs + [
                    'status'          => 'to_verify',
                    'approval_status' => 'pending',
                    'reviewed_by'     => null,
                    'reviewed_at'     => null,
                    'reject_reason'   => null,
                    'reminder_sent_at' => null,
                    'created_at'      => now(), // Make it appear at the top as a new entry again.
                ])->save();

                $payment = $existing;
            } else {
                $payment = BookingPayment::create($attrs + [
                    'reference' => 'TF-' . strtoupper(Str::random(8)),
                    'status'    => 'to_verify',
                ]);
            }

            $clientProfile->booking_payment_id = $payment->id;
            $clientProfile->save();
            $hold->delete(); // booking_payments now blocks the slot

            $cName = $clientProfile->full_name ?: trim(($user->first_name ?? '') . ' ' . ($user->last_name ?? ''));
            $sName = $this->isAssessmentService($payment->service_id, $service)
                ? 'Assessment & Consultation'
                : (self::SERVICE_NAMES[$payment->service_id] ?? ucfirst($payment->service_id));
            if ($payment->assessment_type_name) {
                $sName .= " ({$payment->assessment_type_name})";
            }
            ActivityLog::log(
                $user,
                'appointment_booked',
                'appointment',
                'Booked ' . $sName,
                "Client {$cName} booked an appointment for {$sName} (Ref: {$payment->reference}) and uploaded initial payment proof of ₱" . number_format((float) $payment->amount_paid, 2),
                $payment->reference,
                [
                    'client_name'   => $cName,
                    'service_name'  => $sName,
                    'amount'        => (float) $payment->amount_paid,
                    'payment_type'  => $payment->payment_type,
                    'start_at'      => $payment->start_at?->toIso8601String(),
                ]
            );

            return response()->json(['payment' => [
                'id'         => $payment->id,
                'reference'  => $payment->reference,
                'status'     => $payment->status,
                'amount_paid' => $payment->amount_paid,
                'balance'    => $payment->balance,
            ]], 201);
        });

    }

    // GET /api/booking/payments/latest
    public function latest(Request $request)
    {
        $p = BookingPayment::where('user_id', $request->user()->id)->latest('id')->first();

        if (!$p) {
            return response()->json(['payment' => null]);
        }

        if ($p->status === 'rejected' || $p->approval_status === 'declined') {
            $stage = 'rejected';
        } elseif ($p->status === 'to_verify') {
            $stage = 'payment_pending';
        } elseif ($p->approval_status === 'approved') {
            $stage = 'approved';
        } else {
            $stage = 'psychologist_pending';
        }

        $service = DB::table('services')->where('slug', $p->service_id)->first();
        $isPsychotherapy = $this->isPsychotherapyService($p->service_id, $service);
        $psych = $isPsychotherapy && $p->psychologist_user_id
            ? User::find($p->psychologist_user_id)
            : null;

        $reviewerId = $p->status === 'rejected'
            ? $p->reviewed_by
            : ($p->approval_status === 'declined' ? $p->approved_by : null);
        $reviewer = $reviewerId ? User::find($reviewerId) : null;
        return response()->json(['payment' => [
            'id'              => $p->id,
            'reference'       => $p->reference,
            'stage'           => $stage,
            'reason'          => $p->status === 'rejected' ? $p->reject_reason : $p->decline_reason,
            'rejected_by'     => $p->status === 'rejected'
                ? 'payment'
                : ($p->approval_status === 'declined'
                    ? ($isPsychotherapy ? 'psychologist' : 'clinic')
                    : null),
            'reviewer'        => $reviewer ? trim($reviewer->first_name . ' ' . $reviewer->last_name) : null,
            'reviewer_role'   => $reviewer?->role,
            'service_id'      => $p->service_id,
            'consent_type'    => $isPsychotherapy ? 'psychotherapy' : ($this->isFullPaymentOnlyService($p->service_id) ? 'aba' : null),
            'service_name'    => $p->assessment_type_name
                ? ((self::SERVICE_NAMES[$p->service_id] ?? $service->name ?? $p->service_id) . ' (' . $p->assessment_type_name . ')')
                : (self::SERVICE_NAMES[$p->service_id] ?? $service->name ?? $p->service_id),
            'assessment_type' => $p->assessment_type_name,
            'psychologist'    => $psych ? trim($psych->first_name . ' ' . $psych->last_name) : null,
            'date'            => $p->start_at->format('Y-m-d'),
            'start_time'      => $p->start_at->format('H:i'),
            'end_time'        => $p->end_at->format('H:i'),
            'total_amount'    => $p->total_amount,
            'amount_paid'     => $p->amount_paid,
            'balance'         => $p->balance,
        ]]);
    }

    public function retry(Request $request, $id)
    {
        $user = $request->user();
        $p    = BookingPayment::where('user_id', $user->id)->findOrFail($id);

        if ($p->status !== 'rejected') {
            return response()->json(['message' => 'Only a rejected payment can be paid again.'], 422);
        }
        if ($p->start_at->lte(now())) {
            return response()->json(['message' => 'That time has already passed. Please book a new schedule.'], 409);
        }

        return DB::transaction(function () use ($p, $user) {
            Provider::where('id', $p->provider_id)->lockForUpdate()->first();

            $covered = ProviderAvailability::where('provider_id', $p->provider_id)
                ->where('status', 'available')
                ->where('start_at', '<=', $p->start_at)
                ->where('end_at', '>=', $p->end_at)
                ->exists();

            $taken = BookingPayment::where('provider_id', $p->provider_id)
                ->where('id', '!=', $p->id)
                ->whereIn('status', ['to_verify', 'verified'])
                ->where('approval_status', '!=', 'declined')
                ->whereNull('cancelled_at')
                ->where('start_at', '<', $p->end_at)
                ->where('end_at', '>', $p->start_at)
                ->exists();

            $held = SlotHold::where('provider_id', $p->provider_id)
                ->where('user_id', '!=', $user->id)
                ->where('expires_at', '>', now())
                ->where('start_at', '<', $p->end_at)
                ->where('end_at', '>', $p->start_at)
                ->exists();

            if (!$covered || $taken || $held) {
                return response()->json([
                    'message' => 'That time is no longer available. Please book a new schedule.',
                ], 409);
            }

            // --- Scheduling-engine double-check ---
            $engineResult = app(SchedulingEngineService::class)->solve(
                serviceSlug:      $p->service_id,
                date:             Carbon::parse($p->start_at)->format('Y-m-d'),
                startTime:        Carbon::parse($p->start_at)->format('H:i'),
                endTime:          Carbon::parse($p->end_at)->format('H:i'),
                providerId:       $p->provider_id,
                excludeBookingId: $p->id,  // exclude this rejected booking from active_bookings
                userId:           $user->id,
            );

            if ($engineResult !== null && SchedulingEngineService::isNotFeasible($engineResult)) {
                $recs = SchedulingEngineService::allRecommendations($engineResult);
                Log::info('BookingPaymentController@retry: engine flagged NOT_FEASIBLE', [
                    'payment_id' => $p->id,
                    'user_id'    => $user->id,
                    'recs_count' => count($recs),
                ]);
                return response()->json([
                    'message'         => 'That time is no longer available. Please book a new schedule.',
                    'recommendations' => $recs,
                ], 409);
            }
            // -------------------------------------------------------

            SlotHold::where('user_id', $user->id)->delete();

            $hold = SlotHold::create([
                'provider_id' => $p->provider_id,
                'user_id'     => $user->id,
                'service_id'  => $p->service_id,
                'start_at'    => $p->start_at,
                'end_at'      => $p->end_at,
                'expires_at'  => now()->addMinutes(60),
            ]);

            $psych = $p->psychologist_user_id ? User::find($p->psychologist_user_id) : null;

            return response()->json([
                'service_id'   => $p->service_id,
                'previous' => [
                    'type'             => $p->payment_type,
                    'method_name'      => $p->method_name,
                    'wallet_number'    => $p->wallet_number,
                    'reference_number' => $p->reference_number,
                    'reason'           => $p->reject_reason,
                    'reviewer'         => ($r = $p->reviewed_by ? User::find($p->reviewed_by) : null)
                        ? trim($r->first_name . ' ' . $r->last_name)
                        : null,
                ],
                'psychologist' => $psych
                    ? ['id' => $psych->id, 'name' => trim($psych->first_name . ' ' . $psych->last_name)]
                    : null,
                'hold' => [
                    'id'          => $hold->id,
                    'provider_id' => $hold->provider_id,
                    'date'        => $hold->start_at->format('Y-m-d'),
                    'start_time'  => $hold->start_at->format('H:i'),
                    'end_time'    => $hold->end_at->format('H:i'),
                    'expires_at'  => $hold->expires_at->toIso8601String(),
                ],
                'engine_feasible' => SchedulingEngineService::isFeasible($engineResult),
            ], 201);
        });
    }

    // ---------------------------------------------------------------
    // CLIENT: BALANCE PAYMENT
    // ---------------------------------------------------------------

    private function latestBalance($paymentId)
    {
        return DB::table('balance_payments')
            ->where('booking_payment_id', $paymentId)
            ->orderByDesc('id')
            ->first();
    }

    private function balanceInfo($row): ?array
    {
        if (!$row) {
            return null;
        }

        return [
            'id'            => $row->id,
            'status'        => $row->status,
            'amount'        => (float) $row->amount,
            'method'        => $row->method_name,
            'account_name'  => $row->account_name,
            'reject_reason' => $row->reject_reason,
            'receipt_url'   => PublicStorageUrl::fromPath((string) $row->receipt_path),
            'created_at'    => Carbon::parse($row->created_at)->toIso8601String(),
            'reviewed_at'   => $row->reviewed_at ? Carbon::parse($row->reviewed_at)->toIso8601String() : null,
        ];
    }

    // GET /api/booking/balance/{id} - data for the balance page
    public function balanceShow(Request $request, $id)
    {
        $p    = BookingPayment::where('user_id', $request->user()->id)->findOrFail($id);
        $last = $this->latestBalance($p->id);

        $state   = 'due';
        $message = null;

        if ((float) $p->balance <= 0 || ($last && $last->status === 'verified')) {
            $state = 'paid';
        } elseif ($p->status !== 'verified') {
            $state   = 'unavailable';
            $message = 'Your downpayment has to be verified before you can pay the balance.';
        } elseif ($p->cancelled_at || $p->approval_status === 'declined') {
            $state   = 'unavailable';
            $message = 'This appointment is no longer active.';
        } elseif ($last && $last->status === 'to_verify') {
            $state = 'pending';
        }

        $settings = DB::table('payment_settings')->first();
        $psych    = $p->psychologist_user_id ? User::find($p->psychologist_user_id) : null;

        return response()->json([
            'state'   => $state,
            'message' => $message,
            'appointment' => [
                'id'           => $p->id,
                'reference'    => $p->reference,
                'service_name' => $p->assessment_type_name
                    ? ((self::SERVICE_NAMES[$p->service_id] ?? $p->service_id) . ' (' . $p->assessment_type_name . ')')
                    : (self::SERVICE_NAMES[$p->service_id] ?? $p->service_id),
                'psychologist' => $psych ? trim($psych->first_name . ' ' . $psych->last_name) : null,
                'date'         => $p->start_at->format('Y-m-d'),
                'start_time'   => $p->start_at->format('H:i'),
                'end_time'     => $p->end_at->format('H:i'),
                'total_amount' => (float) $p->total_amount,
                'amount_paid'  => (float) $p->amount_paid,
                'balance'      => (float) $p->balance,
            ],
            'last'    => $this->balanceInfo($last),
            'note'    => $settings->note ?? '',
            'methods' => PaymentMethod::where('enabled', true)
                ->orderBy('sort')->orderBy('id')->get()
                ->map(fn ($m) => $m->toArrayPublic())->values(),
        ]);
    }

    // POST /api/booking/balance/{id} - submit a balance receipt
    public function balanceSubmit(Request $request, $id)
    {
        $data = $request->validate([
            'method_id'    => ['required', 'integer'],
            'account_name' => ['required', 'string', 'min:2', 'max:120'],
            'receipt'      => ['required', 'string'],
        ]);

        if (!preg_match('/^data:image\/jpeg;base64,/', $data['receipt'])) {
            return response()->json(['message' => 'Please upload a JPG or PNG screenshot.'], 422);
        }
        $binary = base64_decode(substr($data['receipt'], strpos($data['receipt'], ',') + 1), true);
        if ($binary === false || strlen($binary) > 3 * 1024 * 1024 || @getimagesizefromstring($binary) === false) {
            return response()->json(['message' => 'That receipt image could not be used. Try a smaller one.'], 422);
        }

        $userId = $request->user()->id;

        return DB::transaction(function () use ($id, $userId, $data, $binary) {
            $p = BookingPayment::where('user_id', $userId)->lockForUpdate()->findOrFail($id);

            if ($p->status !== 'verified' || (float) $p->balance <= 0) {
                return response()->json(['message' => 'There is no balance to pay for this appointment.'], 422);
            }
            if ($p->cancelled_at || $p->approval_status === 'declined') {
                return response()->json(['message' => 'This appointment is no longer active.'], 422);
            }

            $last = $this->latestBalance($p->id);
            if ($last && in_array($last->status, ['to_verify', 'verified'], true)) {
                return response()->json(['message' => 'Your balance receipt is already being reviewed.'], 422);
            }

            $method = PaymentMethod::where('enabled', true)->find($data['method_id']);
            if (!$method) {
                return response()->json(['message' => 'That payment method is not available.'], 422);
            }

            $path = 'receipts/balance-' . Str::random(40) . '.jpg';
            Storage::disk('public')->put($path, $binary);

            $rowId = DB::table('balance_payments')->insertGetId([
                'booking_payment_id' => $p->id,
                'user_id'            => $userId,
                'amount'             => $p->balance, // Always use the server value, not the client value.
                'method_name'        => $method->name,
                'account_name'       => trim($data['account_name']),
                'receipt_path'       => $path,
                'status'             => 'to_verify',
                'created_at'         => now(),
                'updated_at'         => now(),
            ]);

            $u = User::find($userId);
            ActivityLog::log(
                $u,
                'balance_submitted',
                'payment',
                'Submitted Balance Payment',
                "Client " . trim(($u?->first_name ?? '') . ' ' . ($u?->last_name ?? '')) . " submitted balance payment proof of ₱" . number_format((float) $p->balance, 2) . " for Ref: {$p->reference}",
                $p->reference,
                ['amount' => (float) $p->balance]
            );

            return response()->json([
                'balance_payment' => $this->balanceInfo(DB::table('balance_payments')->find($rowId)),
            ], 201);
        });
    }

    // ---------------------------------------------------------------
    // ADMIN / AFFILIATE
    // ---------------------------------------------------------------

    /**
     * Psychotherapy: visible only to the selected psychologist.
     * ABA / Assessment: visible only to the assigned ADMIN (provider_id).
     */
    private function scoped(User $user)
    {
        $q = BookingPayment::query();

        if ($user->role === 'AFFILIATE') {
            return $q->where('psychologist_user_id', $user->id);
        }

        // ADMIN: psychotherapy assigned to them and ABA/Assessment assigned
        // only to their provider_id. They cannot view another Admin's appointment.
        $providerId = Provider::where('user_id', $user->id)->value('id');

        return $q->where(function ($w) use ($user, $providerId) {
            $w->where(function ($x) use ($user) {
                $x->where('service_id', 'psychotherapy')
                  ->where('psychologist_user_id', $user->id);
            })->orWhere(function ($x) use ($providerId) {
                $x->where('service_id', '!=', 'psychotherapy')
                  ->where('provider_id', $providerId ?? 0);
            });
        });
    }

    private function format(BookingPayment $p, $profiles, $users, $balances = null): array
    {
        $profile = $profiles['booking'][$p->id] ?? $profiles['user'][$p->user_id] ?? null;
        $u       = $users[$p->user_id] ?? null;

        // Latest balance receipt (use the preloaded list when available; otherwise, query).
        $bal         = $balances !== null ? ($balances[$p->id] ?? null) : $this->latestBalance($p->id);
        $balancePaid = $bal && $bal->status === 'verified';

        return [
            'id'               => $p->id,
            'reference'        => $p->reference,
            'client_name'      => $profile->full_name ?? trim(($u->first_name ?? '') . ' ' . ($u->last_name ?? '')),
            'client_email'     => $profile->email ?? ($u->email ?? ''),
            'client_mobile'    => $profile->mobile ?? ($u->phone ?? ''),
            'service_id'       => $p->service_id,
            'service_name'     => $p->assessment_type_name ? ((self::SERVICE_NAMES[$p->service_id] ?? $p->service_id) . ' (' . $p->assessment_type_name . ')') : (self::SERVICE_NAMES[$p->service_id] ?? $p->service_id),
            'assessment_type'  => $p->assessment_type_name,
            'date'             => $p->start_at->format('Y-m-d'),
            'start_time'       => $p->start_at->format('H:i'),
            'end_time'         => $p->end_at->format('H:i'),
            'payment_type'     => $p->payment_type,
            'method'           => $p->method_name,
            'wallet_number'    => $p->wallet_number,
            'reference_number' => $p->reference_number,
            'total_amount'     => $p->total_amount,
            'amount_paid'      => $p->amount_paid,
            'balance'          => $p->balance,
            'status'           => $p->status,
            'reject_reason'    => $p->reject_reason,
            'receipt_url'      => PublicStorageUrl::fromPath((string) $p->receipt_path),
            'created_at'       => $p->created_at->toIso8601String(),

            // --- Balance ---
            'balance_payment'    => $this->balanceInfo($bal),
            'balance_paid'       => (bool) $balancePaid,
            // Original downpayment (once the balance is paid, amount_paid is the full amount).
            'downpayment_amount' => $balancePaid
                ? round((float) $p->total_amount - (float) $bal->amount, 2)
                : (float) $p->amount_paid,
        ];
    }

    private function profilesFor($payments): array
    {
        $userIds = $payments->pluck('user_id')->unique();

        return [
            'booking' => ClientProfile::whereIn('booking_payment_id', $payments->pluck('id'))
                ->get()
                ->keyBy('booking_payment_id'),
            'user' => ClientProfile::whereIn('user_id', $userIds)
                ->whereNull('booking_payment_id')
                ->orderByDesc('id')
                ->get()
                ->keyBy('user_id'),
        ];
    }

    // GET /api/admin/payments  |  GET /api/affiliate/payments
    public function index(Request $request)
    {
        $rows = $this->scoped($request->user())->orderByDesc('created_at')->limit(300)->get();
        // Hide a rejected payment if the same client has a newer payment for the same time.
        $rows = $rows->reject(function ($p) use ($rows) {
            return $p->status === 'rejected'
                && $rows->contains(fn ($o) => $o->id > $p->id
                    && (int) $o->user_id === (int) $p->user_id
                    && (int) $o->provider_id === (int) $p->provider_id
                    && $o->start_at->equalTo($p->start_at));
        })->values();

        $ids      = $rows->pluck('user_id')->unique();
        $profiles = $this->profilesFor($rows);
        $users    = User::whereIn('id', $ids)->get()->keyBy('id');

        // Latest balance receipt for each payment.
        $balances = DB::table('balance_payments')
            ->whereIn('booking_payment_id', $rows->pluck('id'))
            ->orderBy('id')->get()
            ->groupBy('booking_payment_id')
            ->map(fn ($g) => $g->last());

        $active = $rows->whereIn('status', ['to_verify', 'verified']);

        return response()->json([
            'payments' => $rows->map(fn ($p) => $this->format($p, $profiles, $users, $balances))->values(),
            'stats'    => [
                'verified_total' => (float) $rows->where('status', 'verified')->sum('amount_paid'),
                // Include balance receipts awaiting review.
                'to_verify'      => $rows->where('status', 'to_verify')->count()
                    + $balances->where('status', 'to_verify')->count(),
                'balance_due'    => (float) $active->where('payment_type', 'down')->sum('balance'),
                'full_count'     => $active->where('payment_type', 'full')->count(),
                'down_count'     => $active->where('payment_type', 'down')->count(),
            ],
        ]);
    }

    private function review(Request $request, $id, string $status)
    {
        $user = $request->user();
        $p    = $this->scoped($user)->findOrFail($id);

        if ($p->status !== 'to_verify') {
            return response()->json(['message' => 'This payment was already reviewed.'], 422);
        }

        $reason = null;
        if ($status === 'rejected') {
            $reason = $request->validate(
                ['reason' => ['required', 'string', 'min:3', 'max:255']],
                ['reason.required' => 'Please write or choose a message for the client.']
            )['reason'];
        }

        $p->forceFill([
            'status'        => $status,
            'reviewed_by'   => $user->id,
            'reviewed_at'   => now(),
            'reject_reason' => $reason,
        ])->save();

        $cProfile = ClientProfile::where('booking_payment_id', $p->id)->first();
        $clientName = $cProfile?->full_name ?: 'Client';
        if ($status === 'verified') {
            ActivityLog::log(
                $user,
                'payment_verified',
                'payment',
                'Verified Initial Payment',
                "{$user->first_name} {$user->last_name} ({$user->role}) verified initial payment of ₱" . number_format((float) $p->amount_paid, 2) . " for client {$clientName} (Ref: {$p->reference})",
                $p->reference,
                ['client_name' => $clientName, 'amount' => (float) $p->amount_paid]
            );
        } else {
            ActivityLog::log(
                $user,
                'payment_rejected',
                'payment',
                'Rejected Initial Payment',
                "{$user->first_name} {$user->last_name} ({$user->role}) rejected initial payment for client {$clientName} (Ref: {$p->reference}). Reason: " . ($reason ?: 'Invalid receipt'),
                $p->reference,
                ['client_name' => $clientName, 'reason' => $reason]
            );
        }

        $profiles = $this->profilesFor(collect([$p]));
        $users    = User::where('id', $p->user_id)->get()->keyBy('id');

        return response()->json(['payment' => $this->format($p, $profiles, $users)]);
    }

    // POST /api/{admin|affiliate}/payments/{id}/verify
    public function verify(Request $request, $id)
    {
        return $this->review($request, $id, 'verified');
    }

    // POST /api/{admin|affiliate}/payments/{id}/reject
    public function reject(Request $request, $id)
    {
        return $this->review($request, $id, 'rejected');
    }

    // Admin / Affiliate: verify or reject a balance receipt.
    private function balanceReview(Request $request, $id, string $status)
    {
        $user = $request->user();
        $p    = $this->scoped($user)->findOrFail($id);

        $bal = DB::table('balance_payments')
            ->where('booking_payment_id', $p->id)
            ->where('status', 'to_verify')
            ->orderByDesc('id')
            ->first();

        if (!$bal) {
            return response()->json(['message' => 'There is no balance receipt waiting for review.'], 422);
        }

        $reason = null;
        if ($status === 'rejected') {
            $reason = $request->validate(
                ['reason' => ['required', 'string', 'min:3', 'max:255']],
                ['reason.required' => 'Please write or choose a message for the client.']
            )['reason'];
        }

        DB::transaction(function () use ($p, $bal, $status, $reason, $user) {
            DB::table('balance_payments')->where('id', $bal->id)->update([
                'status'        => $status,
                'reject_reason' => $reason,
                'reviewed_by'   => $user->id,
                'reviewed_at'   => now(),
                'updated_at'    => now(),
            ]);

            // Verified: the downpayment becomes a full payment.
            if ($status === 'verified') {
                $newPaid = round((float) $p->amount_paid + (float) $bal->amount, 2);
                $p->forceFill([
                    'payment_type' => 'full',
                    'amount_paid'  => $newPaid,
                    'balance'      => max(0, round((float) $p->total_amount - $newPaid, 2)),
                ])->save();
            }
        });

        $p->refresh();
        $profiles = $this->profilesFor(collect([$p]));
        $users    = User::where('id', $p->user_id)->get()->keyBy('id');

        $cProfile = $profiles['booking'][$p->id] ?? $profiles['user'][$p->user_id] ?? null;
        $clientName = $cProfile?->full_name ?: 'Client';
        if ($status === 'verified') {
            ActivityLog::log(
                $user,
                'balance_verified',
                'payment',
                'Verified Balance Payment',
                "{$user->first_name} {$user->last_name} ({$user->role}) verified balance payment of ₱" . number_format((float) $bal->amount, 2) . " for client {$clientName} (Ref: {$p->reference})",
                $p->reference,
                ['client_name' => $clientName, 'amount' => (float) $bal->amount]
            );
        } else {
            ActivityLog::log(
                $user,
                'balance_rejected',
                'payment',
                'Rejected Balance Payment',
                "{$user->first_name} {$user->last_name} ({$user->role}) rejected balance payment for client {$clientName} (Ref: {$p->reference}). Reason: " . ($reason ?: 'Rejected receipt'),
                $p->reference,
                ['client_name' => $clientName, 'reason' => $reason]
            );
        }

        return response()->json(['payment' => $this->format($p, $profiles, $users)]);
    }

    // POST /api/{admin|affiliate}/payments/{id}/balance/verify
    public function balanceVerify(Request $request, $id)
    {
        return $this->balanceReview($request, $id, 'verified');
    }

    // POST /api/{admin|affiliate}/payments/{id}/balance/reject
    public function balanceReject(Request $request, $id)
    {
        return $this->balanceReview($request, $id, 'rejected');
    }

    public function active(Request $request)
    {
        $p = BookingPayment::where('user_id', $request->user()->id)
            ->where('status', '!=', 'rejected')
            ->where('approval_status', '!=', 'declined')
            ->whereNull('cancelled_at')
            ->whereNull('completed_at')
            ->whereNull('flow_done_at')
            ->where('end_at', '>', now())
            ->latest('id')
            ->first();

        return response()->json([
            'active' => (bool) $p,
            'id'     => $p?->id,
        ]);
    }

    public function finish(Request $request, $id)
    {
        $p = BookingPayment::where('user_id', $request->user()->id)->findOrFail($id);

        if ($p->approval_status !== 'approved') {
            return response()->json(['message' => 'This booking is not approved yet.'], 422);
        }

        if (!$p->flow_done_at) {
            $p->forceFill(['flow_done_at' => now()])->save();
        }

        return response()->json(['message' => 'Done']);
    }
}
