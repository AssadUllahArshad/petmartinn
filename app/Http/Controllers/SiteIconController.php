<?php

namespace App\Http\Controllers;

use App\Domain\Media\SiteIcon;
use Illuminate\Http\Response;

class SiteIconController extends Controller
{
    public function __invoke(string $file, SiteIcon $icons): Response
    {
        $asset = $icons->asset($file);

        return response($asset['bytes'], 200, ['Content-Type' => $asset['mime'], 'Cache-Control' => 'public, max-age=3600', 'ETag' => '"'.hash('sha256', $asset['bytes']).'"']);
    }
}
