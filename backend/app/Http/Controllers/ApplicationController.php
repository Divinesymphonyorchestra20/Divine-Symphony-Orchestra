<?php

namespace App\Http\Controllers;

use App\Http\Controllers\Concerns\ReadsJson;
use App\Support\ApiException;
use App\Support\Audit;
use App\Support\RateLimit;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;

/** Orchestra expression-of-interest form (public) and its review list (admin). */
class ApplicationController extends Controller
{
    use ReadsJson;

    private const STATUSES = ['submitted', 'reviewing', 'contacted', 'closed'];
    private const REQUIRED = [
        'fullName' => 160, 'email' => 254, 'telephone' => 40, 'location' => 160, 'instrument' => 160,
        'experienceLevel' => 80, 'performanceExperience' => 4000, 'availability' => 2000, 'motivation' => 3000,
    ];
    private const OPTIONAL = ['otherInstruments' => 300, 'training' => 3000, 'portfolioUrl' => 1000];
    private const INVALID = 'Please check the required fields and consent before submitting.';

    public function submit(Request $request): JsonResponse
    {
        $ip = (string) $request->ip();
        try {
            $body = $this->jsonObject($request, 20_000);
        } catch (ApiException $error) {
            return response()->json(['error' => $error->status === 413 ? 'The submitted form is too large.' : 'Please complete the form and try again.'], $error->status === 413 ? 413 : 400);
        }
        // Honeypot: bots fill the hidden "website" field. Report success and store nothing.
        if (is_string($body['website'] ?? null) && trim($body['website']) !== '') {
            return response()->json(['ok' => true], 201);
        }
        if ($wait = RateLimit::hit('public_form_ip', $ip)) {
            return RateLimit::response('We have received several submissions from your connection. Please try again later or contact DSO directly.', $wait);
        }

        $clean = fn ($v) => trim(preg_replace('/[\x00-\x08\x0B\x0C\x0E-\x1F\x7F]/u', '', (string) $v) ?? '');
        $values = [];
        foreach (self::REQUIRED as $key => $max) {
            $value = is_string($body[$key] ?? null) ? $clean($body[$key]) : '';
            if ($value === '' || mb_strlen($value) > $max) {
                return response()->json(['error' => self::INVALID], 400);
            }
            $values[$key] = $value;
        }
        foreach (self::OPTIONAL as $key => $max) {
            if (array_key_exists($key, $body) && $body[$key] !== null && ! is_string($body[$key])) {
                return response()->json(['error' => self::INVALID], 400);
            }
            $values[$key] = $clean($body[$key] ?? '');
            if (mb_strlen($values[$key]) > $max) {
                return response()->json(['error' => self::INVALID], 400);
            }
        }
        if (($body['consent'] ?? null) !== true) {
            return response()->json(['error' => self::INVALID], 400);
        }
        $email = strtolower($values['email']);
        if (! filter_var($email, FILTER_VALIDATE_EMAIL)) {
            return response()->json(['error' => 'Please enter a valid email address.'], 400);
        }
        if ($values['portfolioUrl'] !== '') {
            $url = parse_url($values['portfolioUrl']);
            if (! is_array($url) || ! in_array(strtolower($url['scheme'] ?? ''), ['http', 'https'], true) || empty($url['host']) || isset($url['user']) || isset($url['pass'])) {
                return response()->json(['error' => 'Please enter a valid portfolio or CV link.'], 400);
            }
        }

        $payload = ['email' => $email, 'consent' => true, 'submittedAt' => now()->toIso8601ZuluString('millisecond')] + $values;
        $payload['email'] = $email;
        try {
            DB::transaction(function () use ($payload, $ip) {
                $id = (string) Str::uuid();
                DB::table('content_entries')->insert([
                    'id' => $id, 'content_type' => 'orchestra_application', 'slug' => $id,
                    'title' => mb_substr('Orchestra interest: '.$payload['fullName'], 0, 240), 'status' => 'submitted',
                    'payload' => json_encode($payload, JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR), 'created_at' => now(), 'updated_at' => now(),
                ]);
                Audit::record('orchestra_application.submitted', 'orchestra_application', $id, [
                    'instrument' => $payload['instrument'], 'experienceLevel' => $payload['experienceLevel'], 'ip' => Audit::fingerprint($ip),
                ]);
            });
        } catch (\Throwable $error) {
            Log::error('Orchestra expression-of-interest submission failed', ['error' => $error::class]);

            return response()->json(['error' => 'We could not save your submission just now. Please try again later or contact DSO directly.'], 503);
        }

        return response()->json(['ok' => true], 201, ['Cache-Control' => 'no-store']);
    }

    public function index(Request $request): JsonResponse
    {
        $this->requirePermission($request, 'content.read_drafts');
        $rows = DB::table('content_entries')->where('content_type', 'orchestra_application')
            ->orderByDesc('created_at')->limit(500)->get(['id', 'title', 'status', 'payload', 'created_at', 'updated_at']);

        return response()->json(['applications' => $rows->map(fn ($r) => [
            'id' => $r->id, 'title' => $r->title, 'status' => $r->status, 'payload' => json_decode($r->payload, true),
            'created_at' => (string) $r->created_at, 'updated_at' => (string) $r->updated_at,
        ])]);
    }

    public function updateStatus(Request $request): JsonResponse
    {
        $identity = $this->requirePermission($request, 'content.edit');
        $body = $this->jsonObject($request, 2_000);
        if (! Str::isUuid((string) ($body['id'] ?? '')) || ! in_array($body['status'] ?? null, self::STATUSES, true)) {
            throw new ApiException('Choose a valid application and status.');
        }
        $found = DB::transaction(function () use ($body, $identity) {
            $updated = DB::table('content_entries')->where('id', $body['id'])->where('content_type', 'orchestra_application')
                ->update(['status' => $body['status'], 'updated_at' => now(), 'updated_by' => $identity->id]);
            if (! $updated && ! DB::table('content_entries')->where('id', $body['id'])->where('content_type', 'orchestra_application')->exists()) {
                return false;
            }
            Audit::record('orchestra_application.status_updated', 'orchestra_application', $body['id'], ['status' => $body['status']], $identity->id);

            return true;
        });

        return $found ? response()->json(['ok' => true]) : response()->json(['error' => 'That application could not be found.'], 404);
    }
}
