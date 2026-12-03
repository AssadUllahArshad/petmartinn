<?php

namespace App\Http\Controllers\Admin;

use App\Domain\Amazon\CatalogService;
use App\Exceptions\AmazonApiException;
use App\Http\Controllers\Controller;
use Illuminate\Database\QueryException;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Support\Facades\Validator;
use Illuminate\Validation\ValidationException;

class AmazonController extends Controller
{
    public function __invoke(Request $request, string $action, CatalogService $service): JsonResponse
    {
        $origin = parse_url(config('app.url'));
        $expected = ($origin['scheme'] ?? 'http').'://'.($origin['host'] ?? 'localhost').(isset($origin['port']) ? ':'.$origin['port'] : '');
        abort_unless($request->header('Origin') === $expected, 403, 'Invalid request origin');
        abort_unless(in_array($action, ['search', 'import', 'exclude', 'sync', 'rules', 'unexclude'], true), 404);
        abort_if(strlen($request->getContent()) > 40000, 413);
        try {
            $input = json_decode($request->getContent(), true, 512, JSON_THROW_ON_ERROR);
            if (! is_array($input)) {
                throw new \JsonException;
            }
        } catch (\JsonException) {
            return response()->json(['error' => 'Invalid JSON body'], 400);
        }
        $key = 'amazon:admin:'.($action === 'search' ? 'search:' : 'write:').auth()->id();
        if (! RateLimiter::attempt($key, $action === 'search' ? 6 : 40, fn () => true, 60)) {
            $service->log('rate_limit', 'WARN', 'Admin Amazon request limit reached', auth()->id());

            return response()->json(['error' => 'Too many requests. Try again shortly.'], 429);
        }
        try {
            $result = match ($action) {
                'search' => $service->search($input),'import' => $service->import($input),'exclude' => $service->exclude($input),'rules' => $service->saveRule($input),'sync' => $service->sync(Validator::make($input, ['ids' => 'required|array|min:1|max:10', 'ids.*' => 'required|string|max:200'])->validate()['ids']),'unexclude' => $service->unexclude(Validator::make($input, ['id' => 'required|string|max:200'])->validate()['id'])
            };

            return response()->json($result, 200, ['Cache-Control' => 'no-store']);
        } catch (ValidationException $e) {
            return response()->json(['error' => $e->getMessage(), 'errors' => $e->errors()], 400);
        } catch (AmazonApiException $e) {
            $service->log($e->reason === 'RATE_LIMIT' ? 'rate_limit' : 'api_error', 'ERROR', $e->getMessage(), auth()->id());

            return response()->json(['error' => $e->getMessage()], $e->httpStatus);
        } catch (QueryException|\InvalidArgumentException) {
            $service->log('api_error', 'ERROR', 'Amazon operation could not be completed.', auth()->id());

            return response()->json(['error' => 'Amazon operation could not be completed. Check logs and retry.'], 400);
        }
    }
}
