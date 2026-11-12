<?php

namespace App\Http\Controllers;

use App\Models\Site;
use App\Services\Screenshots\SiteScreenshotService;
use Illuminate\Support\Facades\Storage;
use Symfony\Component\HttpFoundation\Response;

/**
 * Serves a site's cached homepage screenshot to signed-in users only.
 * Screenshots are kept off the public disk so the fleet's client list is
 * not enumerable at /storage/screenshots/{id}.jpg.
 */
class SiteScreenshotController extends Controller
{
    public function show(Site $site, SiteScreenshotService $screenshots): Response
    {
        $path = $screenshots->storedPath($site);
        abort_if($path === null, 404);

        return Storage::disk(SiteScreenshotService::DISK)->response($path, null, [
            'Content-Type' => 'image/jpeg',
            'Cache-Control' => 'private, max-age=86400',
        ]);
    }
}
