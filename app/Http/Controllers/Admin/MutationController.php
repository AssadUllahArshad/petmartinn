<?php

namespace App\Http\Controllers\Admin;

use App\Domain\Admin\RecordService;
use App\Http\Controllers\Controller;
use Illuminate\Database\QueryException;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\ValidationException;

class MutationController extends Controller
{
    public function store(Request $request, RecordService $records, string $resource, ?string $id = null): JsonResponse
    {
        abort_if(strlen($request->getContent()) > 1000000, 413);
        try {
            $payload = json_decode($request->getContent(), false, 512, JSON_THROW_ON_ERROR);
            abort_unless(is_object($payload), 400, 'Expected a record object.');
            $record = $records->save($resource, $id, (array) $payload);

            return response()->json(['ok' => true, 'id' => $record->getKey(), 'expectedUpdatedAt' => $record->getRawOriginal('updatedAt')]);
        } catch (\JsonException) {
            return response()->json(['error' => 'Invalid JSON request'], 400);
        } catch (ValidationException $exception) {
            return response()->json(['error' => $exception->getMessage(), 'errors' => $exception->errors()], isset($exception->errors()['allowMissingAffiliateLinks']) ? 409 : 400);
        } catch (QueryException $exception) {
            return response()->json(['error' => $exception->getCode() === '23505' ? 'A record with this unique field already exists.' : 'The record could not be saved. Check its relationships.'], 400);
        }
    }

    public function destroy(string $resource, string $id, RecordService $records): JsonResponse
    {
        try {
            $records->delete($resource, $id);

            return response()->json(['ok' => true]);
        } catch (QueryException) {
            return response()->json(['error' => 'This record is referenced by other records. Remove those relationships first.'], 400);
        }
    }
}
