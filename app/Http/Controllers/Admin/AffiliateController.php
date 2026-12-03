<?php

namespace App\Http\Controllers\Admin;

use App\Domain\Affiliate\AffiliateService;
use App\Http\Controllers\Controller;
use Illuminate\Database\QueryException;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Gate;
use Illuminate\Validation\ValidationException;

class AffiliateController extends Controller
{
    public function index(AffiliateService $service): JsonResponse
    {
        return response()->json($service->rows(), 200, ['Cache-Control' => 'private, no-store']);
    }

    public function save(Request $request, string $productId, AffiliateService $service): JsonResponse
    {
        return $this->write($request, fn ($data) => $service->save($productId, $data));
    }

    public function verify(Request $request, string $productId, AffiliateService $service): JsonResponse
    {
        return $this->write($request, fn ($data) => $service->verify($productId, $data));
    }

    public function bulk(Request $request, AffiliateService $service): JsonResponse
    {
        return $this->write($request, function ($data) use ($service) {
            $saved = $service->import($data['rows'] ?? []);

            return ['saved' => count($saved)];
        }, 300000);
    }

    private function write(Request $request, callable $action, int $limit = 16000): JsonResponse
    {
        Gate::authorize('owner');
        abort_if(strlen($request->getContent()) > $limit, 413);
        try {
            $result = $action($request->json()->all());

            return response()->json(['ok' => true, ...$result], 200, ['Cache-Control' => 'private, no-store']);
        } catch (ValidationException $e) {
            return response()->json(['error' => $e->getMessage(), 'errors' => $e->errors()], 400);
        } catch (\InvalidArgumentException $e) {
            return response()->json(['error' => $e->getMessage()], 400);
        } catch (QueryException) {
            return response()->json(['error' => 'That ASIN is already assigned or the product could not be saved.'], 400);
        }
    }
}
