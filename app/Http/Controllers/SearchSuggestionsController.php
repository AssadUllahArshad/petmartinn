<?php

namespace App\Http\Controllers;

use App\Domain\Frontend\SearchSuggestions;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

class SearchSuggestionsController extends Controller
{
    public function __invoke(Request $request, SearchSuggestions $suggestions): JsonResponse
    {
        return response()->json($suggestions->fromQuery($request->server('QUERY_STRING', '')), 200, ['Cache-Control' => 'no-store', 'X-Robots-Tag' => 'noindex']);
    }
}
