<?php

namespace App\Http\Controllers;

use App\Models\AuditLog;
use App\Models\CallDevice;
use App\Models\CallPairCode;
use App\Models\Company;
use App\Models\User;
use App\Services\CallLog;
use App\Services\CallTags;
use App\Support\CallConsent;
use App\Support\Tenant;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Support\Str;
use Illuminate\Validation\Rule;

/** What the phone app talks to. docs/CALL_TRACKER.md describes each address. */
class DeviceController extends Controller
{
    /** How many numbers one phone may check in a day. Enough for real calls, far too few to try out numbers. */
    private const CHECKS_PER_DAY = 1000;

    private function device(Request $request): CallDevice
    {
        return $request->attributes->get('device');
    }

    public function pair(Request $request): JsonResponse
    {
        $data = $this->input($request, ['code' => 'required|string|max:20', 'name' => 'required|string|max:80', 'app_version' => 'nullable|string|max:20',
            'consent' => 'accepted', 'consent_version' => ['required', 'integer', Rule::in(array_keys(CallConsent::TEXTS))]]);
        $code = strtoupper(preg_replace('/[^a-z0-9]/i', '', $data['code']));
        $token = Str::random(64);
        $device = DB::transaction(function () use ($code, $data, $token) {
            $pair = CallPairCode::withoutGlobalScopes()->where('code_hash', hash('sha256', $code))->where('expires_at', '>', now())->lockForUpdate()->first();
            $user = $pair ? User::whereKey($pair->user_id)->where(['company_id' => $pair->company_id, 'active' => true])->first() : null;
            if (! $user) {
                return null;
            }
            app(Tenant::class)->set(Company::findOrFail($pair->company_id));
            auth()->setUser($user);
            CallPairCode::whereKey($pair->id)->delete();
            $device = CallDevice::create(['user_id' => $user->id, 'name' => $data['name'], 'app_version' => $data['app_version'] ?? null, 'token_hash' => hash('sha256', $token),
                'consent_version' => $data['consent_version'], 'consent_at' => now(), 'counts_from' => now(), 'last_seen_at' => now()]);
            AuditLog::record('paired a phone', $device, null, "{$device->name}, agreed to text {$device->consent_version}");

            return $device->setRelation('user', $user);
        });
        if (! $device) {
            return response()->json(['message' => 'This code is wrong or too old. Make a new one in Packo.'], 422);
        }

        return response()->json(['token' => $token, ...$this->about($device)], 201);
    }

    private function about(CallDevice $device): array
    {
        return ['person' => $device->user->name, 'company' => app(Tenant::class)->company()->name, 'paused' => (bool) $device->paused_at, 'counts_from' => $device->counts_from->getTimestampMs(),
            'consent_version' => $device->consent_version, 'key' => ['n' => CallTags::key()->modulus, 'e' => '010001']];
    }

    public function show(Request $request): JsonResponse
    {
        return response()->json($this->about($this->device($request)));
    }

    public function pause(Request $request): JsonResponse
    {
        $paused = $this->input($request, ['paused' => 'required|boolean'])['paused'];
        $device = $this->device($request);
        if ($paused !== (bool) $device->paused_at) {
            // Calls made during the pause are never sent, not even afterwards.
            $device->update($paused ? ['paused_at' => now()] : ['paused_at' => null, 'counts_from' => now()]);
        }

        return response()->json($this->about($device));
    }

    public function unpair(Request $request): Response
    {
        $device = $this->device($request);
        $device->update(['removed_at' => now(), 'removed_by' => $device->user_id]);
        AuditLog::record('unpaired a phone', $device);

        return response()->noContent();
    }

    /** Signs values that hide the numbers. Packo cannot tell which numbers these are. */
    public function check(Request $request): JsonResponse
    {
        $values = $this->input($request, ['values' => 'required|array|min:1|max:50', 'values.*' => 'required|string|max:400'])['values'];
        $device = $this->device($request);
        $limit = "phone-checks:{$device->id}";
        if (RateLimiter::remaining($limit, self::CHECKS_PER_DAY) < count($values)) {
            return response()->json(['message' => 'This phone has checked too many numbers today.'], 429, ['Retry-After' => RateLimiter::availableIn($limit)]);
        }
        RateLimiter::increment($limit, 86400, count($values));
        $key = CallTags::key();
        $signed = array_map(fn ($v) => CallTags::sign((string) base64_decode($v, true), $key), $values);
        abort_if(in_array(null, $signed, true), 422, 'A value is not valid.');

        return response()->json(['values' => array_map(base64_encode(...), $signed)]);
    }

    /** The tags of all leads. Without Packo's key nobody can turn them back into numbers. */
    public function leads(Request $request): Response|JsonResponse
    {
        // A few at a time here, so the phone never waits long. The planned work in routes/schedule/calls.php does the rest.
        $complete = CallTags::sync(500);
        $tags = CallTags::packed();
        $etag = '"'.hash('sha256', $tags).'"';
        if ($complete && $request->header('If-None-Match') === $etag) {
            return response('', 304, ['ETag' => $etag]);
        }

        return response()->json(['complete' => $complete, 'tags' => base64_encode($tags)], 200, $complete ? ['ETag' => $etag] : []);
    }

    public function calls(Request $request): JsonResponse
    {
        $device = $this->device($request);
        abort_if((bool) $device->paused_at, 409, 'This phone is paused.');
        $calls = $this->input($request, ['calls' => 'required|array|min:1|max:50', 'calls.*.id' => 'required|string|regex:/^[0-9a-f]{32}$/', 'calls.*.tag' => 'required|string|regex:/^[0-9a-f]{32}$/',
            'calls.*.type' => ['required', Rule::in(['outgoing', 'incoming', 'missed'])], 'calls.*.started_at' => 'required|integer|between:1700000000000,4000000000000', 'calls.*.duration_sec' => 'required|integer|between:0,86400'])['calls'];

        return response()->json(['results' => (object) CallLog::fromPhone($device, $calls)]);
    }

    /** Problems are always answered as JSON here, because there is no page to go back to. */
    private function input(Request $request, array $rules): array
    {
        $check = validator($request->json()->all(), $rules);
        if ($check->fails()) {
            abort(response()->json(['message' => $check->errors()->first()], 422));
        }

        return $check->validated();
    }
}
