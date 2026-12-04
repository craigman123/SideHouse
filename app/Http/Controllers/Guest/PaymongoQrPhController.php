<?php

namespace App\Http\Controllers\Guest;

use App\Enums\CreditReason;
use App\Http\Controllers\Controller;
use App\Models\Booking;
use App\Models\CardPurchase;
use App\Models\CreditPaymentHold;
use App\Models\Membership;
use App\Models\PaymentReference;
use App\Models\PaymongoMaintenanceWindow;
use App\Services\CreditService;
use App\Services\CouponRedemptionService;
use App\Services\UserAccessService;
use App\Support\MembershipTerm;
use Illuminate\Database\Eloquent\Collection as EloquentCollection;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\Response as PaymongoResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use Illuminate\Validation\ValidationException;
use Symfony\Component\HttpKernel\Exception\HttpExceptionInterface;
use Throwable;

/**
 * Handles the PayMongo QR Ph flow for a booking.
 *
 * IMPORTANT CHANGE FROM THE FIRST VERSION:
 * createQr() now takes a booking_id, not a bare amount. The booking must
 * already exist as 'pending' (created by storeBooking()/store() first,
 * same as your gcash/maya flow creates a pending Booking before payment
 * confirms). This endpoint just attaches a QR Ph Payment Intent to that
 * existing booking and persists the intent id on it, so the webhook below
 * has something exact to match against — no amount/reference guessing.
 */
class PaymongoQrPhController extends Controller
{
    private const API_BASE = 'https://api.paymongo.com/v1';
    
    private const MAX_WEBHOOK_PAYLOAD_SIZE = 64 * 1024;

    /**
     * POST /guest-book/payment/qrph
     * Body: { booking_id: number, token: string }
     *
     * Called right after storeBooking()/store() returns a booking_id for a
     * payment_method === 'qrph' booking. Re-derives the amount from the
     * booking itself server-side — never trust a client-sent amount.
     *
     * `token` must match the booking's poll_token, so only the guest who
     * actually owns this booking (i.e. has the waiting-page link) can
     * generate a QR for it — booking_id alone is not sufficient, since IDs
     * are sequential and guessable.
     */
    public function createQr(Request $request, ?CardPurchase $purchase = null)
    {
        $diagnostics = [
            'phase' => 'intent',
            'http_status' => null,
            'paymongo_error_code' => null,
            'payment_reference' => null,
            'claim_token' => null,
        ];

        try {
            return $this->createQrRequest($request, $purchase, $diagnostics);
        } catch (ValidationException $exception) {
            return response()->json([
                'message' => $exception->getMessage(),
                'errors' => $exception->errors(),
            ], 422);
        } catch (ModelNotFoundException) {
            return response()->json(['message' => 'The requested payment was not found.'], 404);
        } catch (HttpExceptionInterface $exception) {
            return response()->json([
                'message' => $exception->getMessage() ?: 'This request could not be completed.',
            ], $exception->getStatusCode());
        } catch (Throwable $exception) {
            $paymentReference = $diagnostics['payment_reference'];
            $claimToken = $diagnostics['claim_token'];
            if ($paymentReference instanceof PaymentReference && is_string($claimToken)) {
                try {
                    $this->releaseClaim($paymentReference, $claimToken);
                } catch (Throwable $releaseException) {
                    $this->logQrFailure(
                        $diagnostics['phase'],
                        $paymentReference,
                        $purchase !== null,
                        null,
                        null,
                        $releaseException,
                    );
                }
            }

            $this->logQrFailure(
                $diagnostics['phase'],
                $paymentReference instanceof PaymentReference ? $paymentReference : null,
                $purchase !== null,
                $diagnostics['http_status'],
                $diagnostics['paymongo_error_code'],
                $exception,
            );

            return response()->json([
                'message' => 'Could not generate the payment QR. Please try again.',
            ], 500);
        }
    }

    private function createQrRequest(Request $request, ?CardPurchase $purchase, array &$diagnostics)
    {
        $validated = $purchase
            ? $request->validate(['check_only' => ['nullable', 'boolean']])
            : $request->validate([
                'booking_id' => ['required', 'integer', 'exists:bookings,id'],
                'token' => ['nullable', 'string'],
                'check_only' => ['nullable', 'boolean'],
            ]);

        $booking = null;
        if ($purchase) {
            $user = $request->user();
            $userAccess = app(UserAccessService::class);
            if (
                ! $user
                || $userAccess->isRealAdmin($user, $request)
                || $userAccess->realRole($user) !== 'user'
                || (int) $purchase->user_id !== (int) $user->user_id
            ) {
                return response()->json(['message' => 'Card purchase not found.'], 404);
            }

            if (
                $purchase->status !== 'pending'
                || ! $purchase->expires_at
                || $purchase->expires_at->isPast()
            ) {
                return response()->json(['message' => 'This Card purchase is no longer awaiting payment.'], 409);
            }

            $paymentReference = $purchase->paymentReference;
            if (! $paymentReference) {
                return response()->json(['message' => 'Payment reference missing for this Card purchase.'], 422);
            }
            if ((int) round((float) $paymentReference->amount * 100) !== (int) round((float) $purchase->amount_due * 100)) {
                return response()->json(['message' => 'The payment amount does not match this Card purchase.'], 409);
            }
        } else {
            $booking = Booking::findOrFail($validated['booking_id']);

            $isOwner = auth()->check() && $booking->user_id === auth()->id();
            $hasValidToken = $booking->poll_token
                && !empty($validated['token'] ?? null)
                && hash_equals($booking->poll_token, $validated['token']);

            if (! $isOwner && ! $hasValidToken) {
                abort(403);
            }

            if ($booking->status !== 'pending') {
                return response()->json(['message' => 'This booking is no longer awaiting payment.'], 409);
            }

            if ($booking->payment_method !== 'qrph') {
                return response()->json(['message' => 'This booking is not set up for QR Ph payment.'], 409);
            }

            $paymentReference = $booking->paymentReference;
            if (! $paymentReference) {
                return response()->json(['message' => 'Payment reference missing for this booking.'], 422);
            }
        }

        $diagnostics['payment_reference'] = $paymentReference;

        if (PaymongoMaintenanceWindow::isCurrentlyActive()) {
            return response()->json([
                'message' => 'QR Ph payments are temporarily unavailable due to scheduled Transaction Maintenance Service. Please select another timeslot.',
            ], 503);
        }

        $isTestMode = str_starts_with((string) config('services.paymongo.secret'), 'sk_test_');

        if ($paymentReference->qr_image_url) {
            $response = [
                'qr_image_url' => $paymentReference->qr_image_url,
                'payment_intent_id' => $paymentReference->payment_intent_id,
                'expires_at' => $paymentReference->qr_code_expires_at?->toIso8601String(),
            ];
            $testUrl = $this->cachedTestUrl($booking, $purchase, $paymentReference->payment_intent_id, $isTestMode);
            if ($testUrl !== null) {
                $response['test_url'] = $testUrl;
            }

            return response()->json($response);
        }

        if (($validated['check_only'] ?? false) === true) {
            return response()->json([
                'qr_image_url' => $paymentReference->qr_image_url ?? null,
            ], 200);
        }

        // Atomically claim the PaymentReference before making any PayMongo
        // calls. The intent covers the WHOLE checkout (its amount is the
        // PaymentReference total, and the webhook confirms every sibling
        // booking under it) — so the claim belongs here, not on whichever
        // single Booking row the guest's URL happens to reference. Two
        // simultaneous requests both reading payment_intent_id as null
        // used to both pass and both call out to PayMongo — this row lock
        // + immediate claim write closes that window. We claim with a
        // temporary sentinel (not a real intent id yet) so the webhook
        // never matches against it accidentally, then overwrite it with
        // the real intent id once PayMongo responds.
        $claimToken = 'claiming:' . (string) \Illuminate\Support\Str::uuid();
        $diagnostics['claim_token'] = $claimToken;

        $claimed = DB::transaction(function () use ($paymentReference, $claimToken, $booking, $purchase) {
            $locked = PaymentReference::where('id', $paymentReference->id)->lockForUpdate()->first();
            if (! $locked) {
                return 'stale';
            }

            if ($purchase) {
                $freshPurchase = CardPurchase::query()
                    ->whereKey($purchase->id)
                    ->lockForUpdate()
                    ->first();
                if (
                    ! $freshPurchase
                    || $freshPurchase->status !== 'pending'
                    || ! $freshPurchase->expires_at
                    || $freshPurchase->expires_at->isPast()
                    || (int) $freshPurchase->payment_reference_id !== (int) $locked->id
                ) {
                    return 'stale';
                }
            } else {
                $freshBooking = Booking::find($booking->id);
                if (
                    ! $freshBooking
                    || $freshBooking->status !== 'pending'
                    || (int) $freshBooking->payment_reference_id !== (int) $locked->id
                ) {
                    return 'stale';
                }
            }

            if ($locked->payment_intent_id) {
                return null;
            }

            $locked->update(['payment_intent_id' => $claimToken]);
            return $locked;
        });

        if ($claimed === 'stale') {
            return response()->json([
                'message' => $purchase
                    ? 'This Card purchase is no longer awaiting payment.'
                    : 'This booking is no longer awaiting payment.',
            ], 409);
        }

        if (!$claimed) {
            $current = $paymentReference->fresh();

            $hasRealIntent = $current->payment_intent_id
                && !str_starts_with((string) $current->payment_intent_id, 'claiming:');

            // Not a real conflict — this is the SAME checkout's QR being
            // asked for again (e.g. the guest refreshed the waiting page,
            // or the URL references a different sibling date under the
            // same PaymentReference). A previous call already generated
            // and stored it below, so just hand that back instead of
            // erroring, as long as it hasn't expired.
            if ($hasRealIntent && $current->qr_image_url && $current->qr_code_expires_at?->isFuture()) {
                $response = [
                    'payment_intent_id' => $current->payment_intent_id,
                    'qr_image_url' => $current->qr_image_url,
                    'expires_at' => $current->qr_code_expires_at->toIso8601String(),
                ];
                $testUrl = $this->cachedTestUrl($booking, $purchase, $current->payment_intent_id, $isTestMode);
                if ($testUrl !== null) {
                    $response['test_url'] = $testUrl;
                }

                return response()->json($response);
            }

            // Either a genuinely concurrent request is mid-flight right
            // now (payment_intent_id is still the "claiming:" sentinel),
            // or the previously-generated QR has expired with nothing
            // fresh to hand back yet. PayMongo's idempotency key below is
            // derived from the PaymentReference id, so simply retrying
            // can't produce a fresh intent for an expired one — the guest
            // needs to cancel and rebook.
            return response()->json([
                'message' => $hasRealIntent
                    ? ($purchase
                        ? 'Your payment QR has expired. Please contact the venue for help.'
                        : 'Your payment QR has expired. Please cancel and rebook to try again.')
                    : ($purchase
                        ? 'A payment QR is already being generated for this Card purchase.'
                        : 'A payment QR already exists for this booking.'),
                'payment_intent_id' => $hasRealIntent ? $current->payment_intent_id : null,
            ], 409);
        }

        $paymentReference = $claimed;

        $amountCentavos = (int) round($paymentReference->amount * 100);
        $secretKey = config('services.paymongo.secret');

        if (!$secretKey) {
            $this->logQrFailure('intent', $paymentReference, $purchase !== null, null, null);
            $this->releaseClaim($paymentReference, $claimToken);
            return response()->json(['message' => 'Payment is not configured yet. Please contact the venue.'], 502);
        }

        // Deterministic idempotency key from the PaymentReference ID — if
        // this request is retried (e.g. a client timeout followed by a
        // retry) PayMongo will return the same intent instead of creating
        // a second one, even outside of our own row-lock window.
        $idempotencyKey = 'qrph-intent-' . $paymentReference->id;

        $diagnostics['phase'] = 'intent';
        $diagnostics['http_status'] = null;
        $diagnostics['paymongo_error_code'] = null;
        try {
            $intentResponse = Http::withBasicAuth($secretKey, '')
                ->timeout(10)
                ->withHeaders(['Idempotency-Key' => $idempotencyKey])
                ->post(self::API_BASE . '/payment_intents', [
                    'data' => [
                        'attributes' => [
                            'amount' => $amountCentavos,
                            'currency' => 'PHP',
                            'payment_method_allowed' => ['qrph'],
                            'description' => $purchase
                                ? "Side House Card purchase — Payment #{$paymentReference->id}"
                                : "Side House Paddlers — Payment #{$paymentReference->id}",
                            'metadata' => $purchase
                                ? ['card_purchase_id' => (string) $purchase->id]
                                : ['booking_id' => (string) $booking->id],
                        ],
                    ],
                ]);
        } catch (ConnectionException $exception) {
            $this->logQrFailure('intent', $paymentReference, $purchase !== null, null, null, $exception);
            $this->releaseClaim($paymentReference, $claimToken);

            return response()->json([
                'message' => 'Payment provider did not respond. Please try again.',
            ], 502);
        }

        $this->setQrResponseDiagnostics($diagnostics, 'intent', $intentResponse);
        if ($intentResponse->failed()) {
            $this->logQrFailure(
                'intent',
                $paymentReference,
                $purchase !== null,
                $intentResponse->status(),
                $this->paymongoErrorCode($intentResponse),
            );
            $this->releaseClaim($paymentReference, $claimToken);
            return response()->json(['message' => 'Could not start payment. Please try again.'], 502);
        }

        $intent = $intentResponse->json('data');
        $intentId = $intent['id'];
        $clientKey = $intent['attributes']['client_key'];

        $diagnostics['phase'] = 'method';
        $diagnostics['http_status'] = null;
        $diagnostics['paymongo_error_code'] = null;
        try {
            $methodResponse = Http::withBasicAuth($secretKey, '')
                ->timeout(10)
                ->post(self::API_BASE . '/payment_methods', [
                    'data' => ['attributes' => ['type' => 'qrph']],
                ]);
        } catch (ConnectionException $exception) {
            $this->logQrFailure('method', $paymentReference, $purchase !== null, null, null, $exception);
            $this->releaseClaim($paymentReference, $claimToken);

            return response()->json([
                'message' => 'Payment provider did not respond. Please try again.',
            ], 502);
        }

        $this->setQrResponseDiagnostics($diagnostics, 'method', $methodResponse);
        if ($methodResponse->failed()) {
            $this->logQrFailure(
                'method',
                $paymentReference,
                $purchase !== null,
                $methodResponse->status(),
                $this->paymongoErrorCode($methodResponse),
            );
            $this->releaseClaim($paymentReference, $claimToken);
            return response()->json(['message' => 'Could not start payment. Please try again.'], 502);
        }

        $methodId = $methodResponse->json('data.id');

        $diagnostics['phase'] = 'attach';
        $diagnostics['http_status'] = null;
        $diagnostics['paymongo_error_code'] = null;
        try {
            $attachResponse = Http::withBasicAuth($secretKey, '')
                ->timeout(10)
                ->post(self::API_BASE . "/payment_intents/{$intentId}/attach", [
                    'data' => [
                        'attributes' => [
                            'payment_method' => $methodId,
                            'client_key' => $clientKey,
                        ],
                    ],
                ]);
        } catch (ConnectionException $exception) {
            $this->logQrFailure('attach', $paymentReference, $purchase !== null, null, null, $exception);
            $this->releaseClaim($paymentReference, $claimToken);

            return response()->json([
                'message' => 'Payment provider did not respond. Please try again.',
            ], 502);
        }

        $this->setQrResponseDiagnostics($diagnostics, 'attach', $attachResponse);
        if ($attachResponse->failed()) {
            $this->logQrFailure(
                'attach',
                $paymentReference,
                $purchase !== null,
                $attachResponse->status(),
                $this->paymongoErrorCode($attachResponse),
            );
            $this->releaseClaim($paymentReference, $claimToken);
            return response()->json(['message' => 'Could not start payment. Please try again.'], 502);
        }

        $attached = $attachResponse->json('data');

        $qrImageUrl = $attached['attributes']['next_action']['code']['image_url'] ?? null;
        $qrExpiresAt = $attached['attributes']['next_action']['code']['expires_at'] ?? null;
        $testUrl = $attached['attributes']['next_action']['code']['test_url'] ?? null;

        if (!$qrImageUrl) {
            $diagnostics['phase'] = 'no-qr-image';
            $this->logQrFailure(
                'no-qr-image',
                $paymentReference,
                $purchase !== null,
                $attachResponse->status(),
                $this->paymongoErrorCode($attachResponse),
            );
            $this->releaseClaim($paymentReference, $claimToken);
            return response()->json(['message' => 'Could not generate QR. Please try again.'], 502);
        }

        // The critical line that was a TODO before — this is what lets the
        // webhook below find the right PaymentReference (and therefore all
        // of its sibling bookings) by an exact id, no matching heuristics
        // needed. Stored on PaymentReference, not Booking, since the
        // intent covers the whole checkout, not one date.
        $paymentReference->update([
            'payment_intent_id' => $intentId,
            'qr_image_url' => $qrImageUrl,
            'qr_code_expires_at' => $qrExpiresAt,
        ]);

        $testUrlForResponse = null;
        $testUrlExpiresAt = $this->parseQrExpiry($qrExpiresAt);
        if (
            $isTestMode
            && ($booking || $purchase)
            && $this->isSafeTestUrl($testUrl)
            && $testUrlExpiresAt?->isFuture()
        ) {
            if ($booking) {
                foreach ($paymentReference->bookings()->pluck('id') as $bookingId) {
                    Cache::put(
                        $this->testUrlCacheKey((int) $bookingId, $intentId),
                        $testUrl,
                        $testUrlExpiresAt,
                    );
                }
            }
            if ($purchase) {
                Cache::put(
                    $this->cardPurchaseTestUrlCacheKey((int) $purchase->id, $intentId),
                    $testUrl,
                    $testUrlExpiresAt,
                );
            }

            $testUrlForResponse = $testUrl;
        }

        $response = [
            'payment_intent_id' => $intentId,
            'qr_image_url' => $qrImageUrl,
            'expires_at' => $qrExpiresAt,
        ];
        if ($testUrlForResponse !== null) {
            $response['test_url'] = $testUrlForResponse;
        }

        return response()->json($response);
    }

    private function setQrResponseDiagnostics(
        array &$diagnostics,
        string $phase,
        PaymongoResponse $response,
    ): void {
        $diagnostics['phase'] = $phase;
        $diagnostics['http_status'] = $response->status();
        $diagnostics['paymongo_error_code'] = $this->paymongoErrorCode($response);
    }

    private function paymongoErrorCode(PaymongoResponse $response): ?string
    {
        $code = $response->json('errors.0.code');

        return is_string($code) ? $code : null;
    }

    private function logQrFailure(
        string $phase,
        ?PaymentReference $paymentReference,
        bool $isPurchase,
        ?int $httpStatus,
        ?string $errorCode,
        ?Throwable $exception = null,
    ): void {
        $context = [
            'phase' => $phase,
            'http_status' => $httpStatus,
            'paymongo_error_code' => $errorCode,
            'payment_reference_id' => $paymentReference?->id,
            'payment_type' => $isPurchase ? 'card_purchase' : 'booking',
        ];

        if ($exception !== null) {
            $context['exception_class'] = $exception::class;
        }

        Log::error('PayMongo QR generation failed', $context);
    }

    private function cachedTestUrl(
        ?Booking $booking,
        ?CardPurchase $purchase,
        ?string $paymentIntentId,
        bool $isTestMode,
    ): ?string
    {
        if (!$isTestMode || (!$booking && !$purchase) || !$paymentIntentId) {
            return null;
        }

        if ($booking) {
            $cacheKey = $this->testUrlCacheKey((int) $booking->id, $paymentIntentId);
        } elseif ($purchase) {
            $cacheKey = $this->cardPurchaseTestUrlCacheKey((int) $purchase->id, $paymentIntentId);
        } else {
            return null;
        }
        $testUrl = Cache::get($cacheKey);

        return $this->isSafeTestUrl($testUrl) ? $testUrl : null;
    }

    private function testUrlCacheKey(int $bookingId, string $paymentIntentId): string
    {
        return 'paymongo:qrph:test-url:'.$bookingId.':'.hash('sha256', $paymentIntentId);
    }

    private function cardPurchaseTestUrlCacheKey(int $purchaseId, string $paymentIntentId): string
    {
        return 'paymongo:qrph:test-url:card-purchase:'.$purchaseId.':'.hash('sha256', $paymentIntentId);
    }

    private function isSafeTestUrl(mixed $url): bool
    {
        if (!is_string($url) || filter_var($url, FILTER_VALIDATE_URL) === false) {
            return false;
        }

        $parts = parse_url($url);
        if (!is_array($parts)) {
            return false;
        }

        $host = strtolower((string) ($parts['host'] ?? ''));
        $port = $parts['port'] ?? null;
        $isPayMongoHost = $host === 'paymongo.com' || str_ends_with($host, '.paymongo.com');

        return strtolower((string) ($parts['scheme'] ?? '')) === 'https'
            && $isPayMongoHost
            && !isset($parts['user'])
            && !isset($parts['pass'])
            && ($port === null || $port === 443);
    }

    private function parseQrExpiry(mixed $expiresAt): ?Carbon
    {
        if (is_numeric($expiresAt)) {
            return Carbon::createFromTimestampUTC((int) $expiresAt);
        }

        if (!is_string($expiresAt) || trim($expiresAt) === '') {
            return null;
        }

        $timestamp = strtotime($expiresAt);

        return $timestamp === false ? null : Carbon::createFromTimestampUTC($timestamp);
    }

    /**
     * POST /guest-book/payment/qrph/webhook
     *
     * A PayMongo `payment.paid` event's data.attributes.data is a Payment
     * resource, which carries payment_intent_id in ITS attributes — one
     * level deeper than a naive read of the event would expect.
     *
     * DEDUPE: durable, DB-backed instead of cache-based. The old
     * Cache::add() approach marked an event "done" the instant it was
     * first seen — before we knew processing actually succeeded. If
     * anything threw partway through (a DB blip, an unexpected null),
     * the event was permanently marked processed in cache even though the
     * booking was never actually confirmed, and PayMongo's retry would
     * just get swallowed as "Already processed" forever, with no record
     * anything went wrong.
     *
     * Here the claim (insert/lock the events row) and the completion
     * (mark it 'completed') are two separate writes. A crash in between
     * leaves the row as 'processing' or 'failed' — visibly retryable, and
     * durable across cache flushes/restarts — instead of silently lying
     * about success.
     */
    public function webhook(Request $request)
    {
        $signatureHeader = $request->header('Paymongo-Signature', '');
        $payload = $request->getContent();

        if (!$this->verifySignature($payload, $signatureHeader)) {
            Log::warning('PayMongo webhook signature mismatch', ['ip' => $request->ip()]);
            return response()->json(['message' => 'Invalid signature'], 400);
        }

        $contentLength = strlen($payload);
        if ($contentLength > self::MAX_WEBHOOK_PAYLOAD_SIZE) {
            Log::warning('PayMongo webhook payload ignored: exceeds size limit', [
                'reason' => 'payload_too_large',
                'size' => $contentLength,
                'max_size' => self::MAX_WEBHOOK_PAYLOAD_SIZE,
                'ip' => $request->ip()
            ]);
            return response()->json(['message' => 'Ignored'], 200);
        }

        $event = json_decode($payload, true);
        if ($event === null && json_last_error() !== JSON_ERROR_NONE) {
            Log::warning('PayMongo webhook ignored: malformed JSON', [
                'reason' => 'malformed_json',
                'error' => json_last_error_msg(),
                'ip' => $request->ip()
            ]);
            return response()->json(['message' => 'Ignored'], 200);
        }

        if (!is_array($event) || !isset($event['data']) || !is_array($event['data'])) {
            Log::warning('PayMongo webhook ignored: missing data object', [
                'reason' => 'missing_data_object',
                'ip' => $request->ip()
            ]);
            return response()->json(['message' => 'Ignored'], 200);
        }

        $eventData = $event['data'];
        if (!isset($eventData['attributes']) || !is_array($eventData['attributes'])) {
            Log::warning('PayMongo webhook ignored: missing event attributes', [
                'reason' => 'missing_event_attributes',
                'ip' => $request->ip()
            ]);
            return response()->json(['message' => 'Ignored'], 200);
        }

        $attributes = $eventData['attributes'];

        // 5. Extract event type and ID with fallbacks
        $eventType = $attributes['type'] ?? null;
        $eventId = $eventData['id'] ?? null;
        $hasEventId = is_string($eventId) && $eventId !== '';
        if (!$hasEventId) {
            Log::warning('PayMongo webhook event is missing its event ID', [
                'reason' => 'missing_event_id',
                'event_type' => $eventType,
            ]);
        }

        // 6. Route to appropriate handler
        if ($eventType === 'qrph.expired') {
            return $this->handleExpired($event);
        }

        if ($eventType !== 'payment.paid') {
            // Acknowledge unknown events (they might be new types)
            Log::info('PayMongo webhook ignored (unknown type)', ['type' => $eventType, 'event_id' => $eventId]);
            return response()->json(['message' => 'Ignored'], 200);
        }

        if (!$hasEventId) {
            return response()->json(['message' => 'Ignored'], 200);
        }

        if (!isset($attributes['data']) || !is_array($attributes['data'])) {
            Log::warning('PayMongo webhook payment.paid ignored: missing payment resource', [
                'reason' => 'missing_payment_resource',
                'event_id' => $eventId,
                'ip' => $request->ip()
            ]);
            return response()->json(['message' => 'Ignored'], 200);
        }

        $paymentResource = $attributes['data'];
        if (!isset($paymentResource['attributes']) || !is_array($paymentResource['attributes'])) {
            Log::warning('PayMongo webhook payment.paid ignored: missing payment attributes', [
                'reason' => 'missing_payment_attributes',
                'event_id' => $eventId,
                'ip' => $request->ip()
            ]);
            return response()->json(['message' => 'Ignored'], 200);
        }

        $paymentAttrs = $paymentResource['attributes'];

        // 8. Extract intent_id and validate type
        $intentId = $paymentAttrs['payment_intent_id'] ?? null;
        if (!$intentId || !is_string($intentId)) {
            Log::warning('PayMongo webhook payment.paid missing or invalid payment_intent_id', [
                'reason' => 'missing_or_invalid_payment_intent_id',
                'event_id' => $eventId,
                'ip' => $request->ip()
            ]);

            $eventRowId = $this->claimWebhookEvent('paymongo', $eventId, $eventType, $payload);
            if ($eventRowId === null) {
                return response()->json(['message' => 'Already processed'], 200);
            }
            $this->markWebhookEvent($eventRowId, 'completed');

            return response()->json(['message' => 'Ignored'], 200);
        }

        // 9. Amount validation (ensure it exists and is numeric)
        $paidAmount = $paymentAttrs['amount'] ?? null;
        $paidCurrency = $paymentAttrs['currency'] ?? null;
        $hasCardPurchaseMetadata = is_array($paymentAttrs['metadata'] ?? null)
            && array_key_exists('card_purchase_id', $paymentAttrs['metadata']);
        $cardPurchaseMetadataId = $hasCardPurchaseMetadata
            ? $paymentAttrs['metadata']['card_purchase_id']
            : null;
        if (!is_numeric($paidAmount) || $paidAmount < 0) {
            Log::warning('PayMongo webhook payment.paid ignored: invalid amount', [
                'reason' => 'invalid_amount',
                'event_id' => $eventId,
                'ip' => $request->ip()
            ]);
            return response()->json(['message' => 'Ignored'], 200);
        }

        // 10. Proceed with the existing deduplication and processing logic
        // (the rest of your existing code, starting from $eventRowId = $this->claimWebhookEvent...)
        // We'll keep the deduplication and update logic as-is.

        // ========== EXISTING CODE BELOW (keep as is) ==========
        // We'll copy the rest from your original method, but we'll wrap the try-catch.
        $eventRowId = $this->claimWebhookEvent('paymongo', $eventId, $eventType, $payload);

        if ($eventRowId === null) {
            return response()->json(['message' => 'Already processed'], 200);
        }

        try {
            // Wrap everything in a transaction with lock
            $result = DB::transaction(function () use (
                $intentId,
                $paidAmount,
                $paidCurrency,
                $eventRowId,
                $hasCardPurchaseMetadata,
                $cardPurchaseMetadataId,
            ) {
                // Lock the payment reference first
                $paymentReference = PaymentReference::where('payment_intent_id', $intentId)
                    ->lockForUpdate()
                    ->first();

                if (!$paymentReference) {
                    return 'no_reference';
                }

                $cardResult = $this->processCardPurchasePayment(
                    $paymentReference,
                    $paidAmount,
                    $paidCurrency,
                    $hasCardPurchaseMetadata,
                    $cardPurchaseMetadataId,
                );
                if ($cardResult !== null) {
                    return $cardResult;
                }

                $expectedAmount = (int) round($paymentReference->amount * 100);
                if ((int) $paidAmount !== $expectedAmount || $paidCurrency !== 'PHP') {
                    return 'amount_mismatch';
                }

                // Re-check all bookings under this payment reference while locked
                $bookings = Booking::where('payment_reference_id', $paymentReference->id)
                    ->where('status', 'pending')
                    ->lockForUpdate()
                    ->get();
                $cancelledBookings = Booking::query()
                    ->where('payment_reference_id', $paymentReference->id)
                    ->where('status', 'cancelled')
                    ->lockForUpdate()
                    ->get();
                $hasCancelledBookings = $cancelledBookings->isNotEmpty();
                $hasPaidBookings = Booking::query()
                    ->where('payment_reference_id', $paymentReference->id)
                    ->where('status', 'paid')
                    ->exists();
                $latePaymentForCancelledBooking = $hasCancelledBookings
                    && ! $hasPaidBookings
                    && $paymentReference->confirmed_at === null;

                if ($bookings->isEmpty()) {
                    $creditStatusCanRecover = $paymentReference->credit_status === 'released'
                        || ($latePaymentForCancelledBooking && $paymentReference->credit_status === 'none');

                    if ((int) $paymentReference->cash_due > 0
                        && $creditStatusCanRecover
                        && $paymentReference->late_payment_processed_at === null) {
                        $this->recoverLatePayment(
                            $paymentReference,
                            $cancelledBookings,
                            (int) $paymentReference->cash_due,
                            $latePaymentForCancelledBooking,
                        );
                    }
                    return $hasCancelledBookings && ! $hasPaidBookings
                        ? 'cancelled_no_pending'
                        : 'no_pending';
                }

                if ($latePaymentForCancelledBooking && $paymentReference->credit_status === 'none') {
                    $cancelledCashDue = (int) $cancelledBookings->sum('cash_due');
                    $allocatedCashDue = $cancelledCashDue + (int) $bookings->sum('cash_due');
                    if ($allocatedCashDue !== (int) $paymentReference->cash_due) {
                        return 'cancelled_allocation_mismatch';
                    }

                    if ($cancelledCashDue > 0 && $paymentReference->late_payment_processed_at === null) {
                        $this->recoverLatePayment(
                            $paymentReference,
                            $cancelledBookings,
                            $cancelledCashDue,
                            true,
                            true,
                        );
                    }
                }

                // Update all pending bookings
                $updatedCount = Booking::where('payment_reference_id', $paymentReference->id)
                    ->where('status', 'pending')
                    ->update([
                        'status' => 'paid',
                        'confirmed_at' => now(),
                    ]);

                if ($updatedCount > 0 && !$paymentReference->isConfirmed()) {
                    $paymentReference->update([
                        'confirmed_at' => now(),
                        'cash_paid' => (int) $paymentReference->cash_due,
                        'credit_status' => ($paymentReference->given_used + $paymentReference->reserved_used) > 0
                            ? 'paid'
                            : 'none',
                    ]);
                    \App\Models\CreditPaymentHold::query()
                        ->where('payment_reference_id', $paymentReference->id)
                        ->where('status', 'held')
                        ->update(['status' => 'paid', 'released_at' => null]);
                    Booking::where('payment_reference_id', $paymentReference->id)
                        ->where('status', 'paid')
                        ->update([
                            'cash_paid' => DB::raw('cash_due'),
                        ]);
                    app(CouponRedemptionService::class)->redeemForPayment($paymentReference);
                }

                return $latePaymentForCancelledBooking ? 'cancelled_with_pending' : 'success';
            });

            if (str_starts_with($result, 'card_')) {
                $error = in_array($result, ['card_amount_mismatch', 'card_reference_mismatch'], true)
                    ? str_replace('_', ' ', $result)
                    : null;
                $this->markWebhookEvent($eventRowId, 'completed', $error);

                if ($result === 'card_amount_mismatch') {
                    Log::warning('PayMongo webhook card purchase amount or currency mismatch', [
                        'event_id' => $eventId,
                        'intent_id' => $intentId,
                    ]);
                    return response()->json(['message' => 'Card purchase payment needs review'], 200);
                }

                if ($result === 'card_reference_mismatch') {
                    Log::warning('PayMongo webhook card purchase reference mismatch', [
                        'event_id' => $eventId,
                        'intent_id' => $intentId,
                    ]);
                    return response()->json(['message' => 'Card purchase payment needs review'], 200);
                }

                if ($result === 'card_late_payment') {
                    Log::warning('PayMongo card purchase payment arrived after expiry or cancellation', [
                        'event_id' => $eventId,
                        'intent_id' => $intentId,
                        'recovery' => 'reserved_credit',
                    ]);
                    return response()->json(['message' => 'Late card payment recovery recorded'], 200);
                }

                if (in_array($result, ['card_term_review', 'card_credit_hold_review'], true)) {
                    Log::warning('PayMongo card purchase needs review before activation', [
                        'event_id' => $eventId,
                        'intent_id' => $intentId,
                        'reason' => $result,
                    ]);
                    return response()->json(['message' => 'Card purchase payment needs review'], 200);
                }

                if ($result === 'card_paid') {
                    return response()->json(['message' => 'OK'], 200);
                }

                return response()->json(['message' => 'Card purchase already processed'], 200);
            }

            if ($result === 'no_reference') {
                $this->markWebhookEvent($eventRowId, 'completed');
                Log::warning('PayMongo webhook payment.paid has no matching payment reference', [
                    'reason' => 'no_matching_payment_reference',
                    'event_id' => $eventId,
                ]);
                return response()->json(['message' => 'No matching payment reference'], 200);
            }

            if ($result === 'no_pending') {
                $this->markWebhookEvent($eventRowId, 'completed');
                return response()->json(['message' => 'No pending bookings'], 200);
            }

            if ($result === 'cancelled_no_pending') {
                $this->markWebhookEvent($eventRowId, 'completed');
                Log::warning('PayMongo payment.paid received for a cancelled booking', [
                    'reason' => 'booking_already_cancelled',
                    'event_id' => $eventId,
                    'payment_reference_id' => PaymentReference::query()
                        ->where('payment_intent_id', $intentId)
                        ->value('id'),
                ]);
                return response()->json(['message' => 'Booking already cancelled'], 200);
            }

            if ($result === 'cancelled_allocation_mismatch') {
                $this->markWebhookEvent($eventRowId, 'completed', 'Cancelled booking cash allocation mismatch');
                Log::warning('PayMongo payment.paid ignored: cancelled booking cash allocation mismatch', [
                    'reason' => 'cancelled_booking_allocation_mismatch',
                    'event_id' => $eventId,
                    'payment_reference_id' => PaymentReference::query()
                        ->where('payment_intent_id', $intentId)
                        ->value('id'),
                ]);
                return response()->json(['message' => 'Ignored'], 200);
            }

            if ($result === 'cancelled_with_pending') {
                Log::warning('PayMongo payment.paid received for a cancelled booking', [
                    'reason' => 'booking_already_cancelled',
                    'event_id' => $eventId,
                    'payment_reference_id' => PaymentReference::query()
                        ->where('payment_intent_id', $intentId)
                        ->value('id'),
                ]);
                $result = 'success';
            }

            if ($result === 'amount_mismatch') {
                $this->markWebhookEvent($eventRowId, 'completed', 'Amount/currency mismatch');
                Log::warning('PayMongo webhook payment.paid ignored: amount or currency mismatch', [
                    'reason' => 'amount_or_currency_mismatch',
                    'event_id' => $eventId,
                ]);
                return response()->json(['message' => 'Ignored'], 200);
            }

            $this->markWebhookEvent($eventRowId, 'completed');
            return response()->json(['message' => 'OK'], 200);

        } catch (\Throwable $e) {
            $this->markWebhookEvent($eventRowId, 'failed', $e->getMessage());
            Log::error('PayMongo webhook processing failed', [
                'event_id' => $eventId,
                'intent_id' => $intentId ?? null,
                'error' => $e->getMessage(),
            ]);
            throw $e;
        }
    }

    private function processCardPurchasePayment(
        PaymentReference $paymentReference,
        int|float|string $paidAmount,
        mixed $paidCurrency,
        bool $hasMetadata,
        mixed $metadataPurchaseId,
    ): ?string {
        $purchase = CardPurchase::query()
            ->where('payment_reference_id', $paymentReference->id)
            ->lockForUpdate()
            ->first();

        $metadataIdIsValid = $hasMetadata
            && (is_int($metadataPurchaseId) || (is_string($metadataPurchaseId) && ctype_digit($metadataPurchaseId)));
        if ($hasMetadata && ! $metadataIdIsValid) {
            if ($purchase?->status === 'pending') {
                $purchase->update(['status' => 'needs_review']);
            }

            return 'card_reference_mismatch';
        }

        if (! $purchase && ! $hasMetadata) {
            return null;
        }

        if (! $purchase && $metadataIdIsValid) {
            $candidate = CardPurchase::query()
                ->whereKey((int) $metadataPurchaseId)
                ->lockForUpdate()
                ->first();
            if ($candidate?->status === 'pending') {
                $candidate->update(['status' => 'needs_review']);
            }

            return 'card_reference_mismatch';
        }

        if (! $purchase || (int) $purchase->payment_reference_id !== (int) $paymentReference->id) {
            return 'card_reference_mismatch';
        }

        if (
            $hasMetadata
            && (string) $purchase->id !== (string) $metadataPurchaseId
        ) {
            if ($purchase->status === 'pending') {
                $purchase->update(['status' => 'needs_review']);
            }

            return 'card_reference_mismatch';
        }

        $expectedReferenceAmount = (int) round((float) $paymentReference->amount * 100);
        $expectedPurchaseAmount = (int) round((float) $purchase->amount_due * 100);
        if (
            (int) $paidAmount !== $expectedReferenceAmount
            || (int) $paidAmount !== $expectedPurchaseAmount
            || $paidCurrency !== 'PHP'
        ) {
            if ($purchase->status === 'pending') {
                $purchase->update(['status' => 'needs_review']);
            }

            return 'card_amount_mismatch';
        }

        if ($purchase->status === 'paid') {
            return 'card_already_processed';
        }

        $isExpired = $purchase->status === 'expired'
            || $purchase->status === 'cancelled'
            || ($purchase->status === 'pending'
                && (! $purchase->expires_at || ! $purchase->expires_at->isFuture()));

        if ($isExpired) {
            if ($purchase->status === 'pending') {
                $purchase->update(['status' => 'expired']);
            }
            app(CreditService::class)->releasePaymentHold(
                $paymentReference,
                CreditReason::CardPurchaseExpiry,
            );
            if (
                (int) $paymentReference->cash_due > 0
                && $paymentReference->late_payment_processed_at === null
            ) {
                $this->recoverLatePayment(
                    $paymentReference,
                    new EloquentCollection(),
                    (int) $paymentReference->cash_due,
                    false,
                    false,
                    (int) $purchase->user_id,
                );
            }

            return 'card_late_payment';
        }

        if ($purchase->status !== 'pending') {
            return 'card_already_processed';
        }

        if ($purchase->membership_id !== null) {
            $purchase->update(['status' => 'needs_review']);

            return 'card_term_review';
        }

        $creditHold = null;
        if ((int) $purchase->credits_applied > 0) {
            $creditHold = CreditPaymentHold::query()
                ->whereKey($purchase->credit_hold_id)
                ->where('payment_reference_id', $paymentReference->id)
                ->lockForUpdate()
                ->first();

            if (! $creditHold || $creditHold->status !== 'held') {
                $purchase->update(['status' => 'needs_review']);

                return 'card_credit_hold_review';
            }
        }

        $paidAt = \Carbon\CarbonImmutable::now('Asia/Manila');
        try {
            $expiryDate = MembershipTerm::expiry(
                $purchase->expiry_date?->toDateString(),
                (int) $purchase->duration_days,
                $paidAt->startOfDay(),
            )->toDateString();
        } catch (ValidationException) {
            $purchase->update(['status' => 'needs_review']);

            return 'card_term_review';
        }

        $purchase->update([
            'status' => 'paid',
            'paid_at' => $paidAt,
        ]);
        $paymentReference->update([
            'confirmed_at' => $paidAt,
            'cash_paid' => (int) $paymentReference->cash_due,
            'credit_status' => (int) $purchase->credits_applied > 0 ? 'paid' : 'none',
        ]);
        if ($creditHold) {
            $creditHold->update([
                'status' => 'paid',
                'released_at' => null,
            ]);
        }

        $membership = Membership::query()->create([
            'user_id' => $purchase->user_id,
            'membership_plan_id' => $purchase->membership_plan_id,
            'start_date' => $paidAt->toDateString(),
            'expiry_date' => $expiryDate,
            'status' => 'active',
        ]);
        $purchase->update(['membership_id' => $membership->id]);

        return 'card_paid';
    }

    private function recoverLatePayment(
        PaymentReference $paymentReference,
        EloquentCollection $cancelledBookings,
        int $refundAmount,
        bool $forCancelledBooking,
        bool $confirmReference = false,
        ?int $beneficiaryUserId = null,
    ): void {
        $cancelledBooking = $cancelledBookings->first();
        $refundUserId = $paymentReference->matched_credit_user_id
            ?: $cancelledBooking?->user_id
            ?: $beneficiaryUserId;
        $creditType = $refundUserId ? 'reserved' : 'manual_refund';

        if ($refundUserId) {
            $wallet = \App\Models\CreditWallet::query()
                ->where('user_id', $refundUserId)
                ->lockForUpdate()
                ->firstOrCreate([
                    'user_id' => $refundUserId,
                ], [
                    'given_balance' => 0,
                    'reserved_balance' => 0,
                ]);
            $wallet->reserved_balance += $refundAmount;
            $wallet->save();
            \App\Models\CreditTransaction::create([
                'user_id' => $refundUserId,
                'type' => \App\Enums\CreditType::Reserved->value,
                'direction' => \App\Enums\CreditDirection::Credit->value,
                'amount' => $refundAmount,
                'reason' => 'late_cash_reserved',
                'note' => null,
                'booking_id' => null,
                'created_by' => $refundUserId,
                'balance_after' => (int) $wallet->reserved_balance,
                'created_at' => now(),
                'payment_reference_id' => $paymentReference->id,
                'late_payment_key' => 'late-payment:'.$paymentReference->id,
            ]);
        } else {
            \App\Models\ManualCreditRefund::firstOrCreate(
                ['payment_reference_id' => $paymentReference->id],
                ['cash_amount' => $refundAmount]
            );
        }

        $referenceUpdate = [
            'late_payment_processed_at' => now(),
            'cash_paid' => $confirmReference
                ? (int) $paymentReference->cash_due
                : $refundAmount,
            'credit_status' => 'late_reserved',
        ];
        if ($confirmReference) {
            $referenceUpdate['confirmed_at'] = now();
        }
        $paymentReference->update($referenceUpdate);

        if ($forCancelledBooking && $cancelledBooking) {
            \App\Support\ActivityLogger::log(
                'payment.late_cancelled_booking',
                $creditType === 'reserved'
                    ? "Late payment on cancelled booking #{$cancelledBooking->id}: ₱{$refundAmount} converted to reserved credit."
                    : "Late payment on cancelled booking #{$cancelledBooking->id}: ₱{$refundAmount} recorded for manual refund.",
                actor: null,
                subject: $cancelledBooking,
                properties: [
                    'booking_id' => (int) $cancelledBooking->id,
                    'booking_ids' => $cancelledBookings->pluck('id')->map(fn ($id) => (int) $id)->all(),
                    'payment_reference_id' => (int) $paymentReference->id,
                    'amount' => $refundAmount,
                    'credit_type' => $creditType,
                    'payment_confirmed_amount' => (int) $paymentReference->cash_due,
                ],
            );
        } else {
            \App\Support\ActivityLogger::log(
                'payment.late_after_release',
                $refundUserId
                    ? "Late QR cash of ₱{$refundAmount} was converted to Reserved Credit."
                    : "Late QR cash of ₱{$refundAmount} needs manual refund handling.",
                actor: null,
                subject: $paymentReference,
                properties: [
                    'payment_reference_id' => $paymentReference->id,
                    'cash_amount' => $refundAmount,
                    'matched_user_id' => $refundUserId,
                ]
            );
        }
    }

    /**
     * Claim a webhook event for processing in payment_webhook_events.
     *
     * Returns the row id to process, or null if the event was already
     * fully completed (caller should just ack and stop).
     *
     * If a row exists but isn't 'completed' (a prior attempt died
     * mid-flight), it's re-claimed for processing — safe because
     * everything downstream is itself idempotent (guarded pending->paid
     * update, amount check).
     */
    private function claimWebhookEvent(string $provider, string $eventId, ?string $eventType, string $payload): ?int
    {
        return DB::transaction(function () use ($provider, $eventId, $eventType, $payload) {
            $existing = DB::table('payment_webhook_events')
                ->where('provider', $provider)
                ->where('event_id', $eventId)
                ->lockForUpdate()
                ->first();

            if ($existing) {
                if ($existing->status === 'completed') {
                    return null;
                }

                DB::table('payment_webhook_events')
                    ->where('id', $existing->id)
                    ->update(['status' => 'processing', 'updated_at' => now()]);

                return $existing->id;
            }

            return DB::table('payment_webhook_events')->insertGetId([
                'provider' => $provider,
                'event_id' => $eventId,
                'event_type' => $eventType,
                'status' => 'processing',
                'payload' => $payload,
                'created_at' => now(),
                'updated_at' => now(),
            ]);
        });
    }

    private function markWebhookEvent(int $rowId, string $status, ?string $error = null): void
    {
        DB::table('payment_webhook_events')
            ->where('id', $rowId)
            ->update([
                'status' => $status,
                'error' => $error,
                'updated_at' => now(),
            ]);
    }

    /**
     * Undo an in-progress claim (see createQr()) after a failed PayMongo
     * call, but only if it's still our claim — if another request or the
     * webhook has since moved the PaymentReference on, leave it alone.
     */
    private function releaseClaim(PaymentReference $paymentReference, string $claimToken): void
    {
        PaymentReference::where('id', $paymentReference->id)
            ->where('payment_intent_id', $claimToken)
            ->update(['payment_intent_id' => null]);
    }

    private function handleExpired(array $event)
    {
        $intentId = $event['data']['attributes']['data']['id'] ?? null;

        if (! $intentId) {
            return response()->json(['message' => 'OK'], 200);
        }

        $cancelled = 0;

        DB::transaction(function () use ($intentId, &$cancelled) {
            $paymentReference = PaymentReference::where('payment_intent_id', $intentId)
                ->lockForUpdate()
                ->first();

            if (! $paymentReference) {
                return;
            }

            $purchase = CardPurchase::query()
                ->where('payment_reference_id', $paymentReference->id)
                ->lockForUpdate()
                ->first();

            if ($purchase) {
                if ($purchase->status === 'pending' && $paymentReference->confirmed_at === null) {
                    app(CreditService::class)->releasePaymentHold(
                        $paymentReference,
                        CreditReason::CardPurchaseExpiry,
                    );
                    $purchase->update(['status' => 'expired']);
                }

                Log::info('PayMongo QR Ph expired — checked Card purchase status', [
                    'payment_reference_id' => $paymentReference->id,
                    'intent_id' => $intentId,
                    'card_purchase_id' => $purchase->id,
                    'card_purchase_status' => $purchase->fresh()->status,
                ]);

                return;
            }

            $siblings = Booking::where('payment_reference_id', $paymentReference->id)
                ->where('status', 'pending')
                ->lockForUpdate()
                ->get();

            if ($siblings->isNotEmpty()) {
                app(\App\Services\CreditService::class)->releasePaymentHold($paymentReference);
                app(CouponRedemptionService::class)->releaseForUnpaidPayment($paymentReference);
            }

            foreach ($siblings as $sibling) {
                $sibling->update(['status' => 'cancelled']);
                $sibling->slots()->update(['is_active' => false]);
                $cancelled++;
            }

            Log::info('PayMongo QR Ph expired — cancelled pending bookings', [
                'payment_reference_id' => $paymentReference->id,
                'intent_id' => $intentId,
                'cancelled_count' => $cancelled,
            ]);
        });

        return response()->json(['message' => 'OK'], 200);
    }

    private function verifySignature(string $payload, string $signatureHeader): bool
    {
        $webhookSecret = config('services.paymongo.webhook_secret');

        parse_str(str_replace(',', '&', $signatureHeader), $parts);
        $timestamp = $parts['t'] ?? null;

        // 'li' carries the signature in Live Mode, 'te' in Test Mode. In
        // Test Mode, 'li' is present in the header but set to an empty
        // string — a bare `??` fallback treats "" as present and never
        // falls through to 'te', so the comparison always fails. Must use
        // !empty() here, not ??.
        $signature = !empty($parts['li']) ? $parts['li'] : ($parts['te'] ?? null);

        if (!$timestamp || !$signature || !$webhookSecret) {
            return false;
        }

        // Reject stale signed payloads. A valid-but-old signature could
        // otherwise be replayed indefinitely by anyone who ever captured
        // one (e.g. from logs, a proxy, or a compromised intermediary).
        $skewSeconds = abs(time() - (int) $timestamp);
        if ($skewSeconds > 300) {
            Log::warning('PayMongo webhook signature rejected: timestamp outside allowed window', [
                'skew_seconds' => $skewSeconds,
            ]);
            return false;
        }

        $signedPayload = "{$timestamp}.{$payload}";
        $expectedSignature = hash_hmac('sha256', $signedPayload, $webhookSecret);

        return hash_equals($expectedSignature, $signature);
    }
}