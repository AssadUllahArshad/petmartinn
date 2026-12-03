<?php

namespace App\Http\Controllers\Admin;

use App\Domain\Media\MediaService;
use App\Http\Controllers\Controller;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

class MediaController extends Controller
{
    public function store(Request $request, MediaService $media): JsonResponse
    {
        $request->validate(['file' => 'required|file|max:5120', 'alt' => 'nullable|string|max:500']);

        return response()->json($media->upload($request->file('file'), (string) $request->input('alt', '')));
    }

    public function update(Request $request, MediaService $media): JsonResponse
    {
        $data = $request->validate(['id' => 'required|string', 'alt' => 'present|string|max:1000', 'title' => 'present|string|max:1000', 'caption' => 'present|string|max:1000']);

        return response()->json($media->update($data['id'], $data));
    }

    public function destroy(Request $request, MediaService $media): JsonResponse
    {
        $data = $request->validate(['id' => 'required|string']);
        $media->delete($data['id']);

        return response()->json(['ok' => true]);
    }
}
