<?php

namespace App\Http\Controllers\Admin;

use App\Domain\EvidenceIntake\IntakeService;
use App\Http\Controllers\Controller;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Validation\ValidationException;
use Symfony\Component\HttpKernel\Exception\HttpExceptionInterface;

class EvidenceIntakeController extends Controller
{
    public function review(Request $request, string $id, IntakeService $service): JsonResponse
    {
        Gate::authorize('editor');
        $parts = parse_url(config('app.url'));
        $origin = ($parts['scheme'] ?? 'http').'://'.($parts['host'] ?? 'localhost').(isset($parts['port']) ? ':'.$parts['port'] : '');
        abort_unless($request->header('Origin') === $origin, 403, 'Invalid request origin');
        abort_if(strlen($request->getContent()) > 64000, 413);
        abort_unless(RateLimiter::attempt('evidence-review:'.auth()->id(), 20, fn () => true, 60), 429);
        try {
            $object = json_decode($request->getContent(), false, 512, JSON_THROW_ON_ERROR);
            if (! $object instanceof \stdClass) {
                throw new \JsonException;
            }$input = (array) $object;
            if (isset($input['conflicts']) && is_array($input['conflicts'])) {
                $input['conflicts'] = array_map(fn ($c) => is_object($c) ? (array) $c : $c, $input['conflicts']);
            }
        } catch (\JsonException) {
            return response()->json(['error' => 'Invalid JSON body'], 400);
        }
        try {
            $result = $service->review($id, $input);

            return response()->json(['intake_id' => $id, 'verification_status' => $result['result']['record']['verification_status'], 'effect' => $result['effect'], 'publication_authorized' => false]);
        } catch (ValidationException $e) {
            return response()->json(['error' => $e->getMessage(), 'errors' => $e->errors()], 400);
        } catch (HttpExceptionInterface $e) {
            throw $e;
        } catch (\InvalidArgumentException|\RuntimeException|\JsonException) {
            return response()->json(['error' => 'Evidence review rejected. Check the receipt, current scope, reviewer role and private evidence integrity. No publication was authorized.'], 400);
        }
    }
}
