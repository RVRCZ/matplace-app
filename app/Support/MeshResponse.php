<?php

namespace App\Support;

use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\BinaryFileResponse;

/**
 * A mesh handed to the viewer: kept by the browser, and asked for again (`If-None-Match`) answered 304 without the megabytes
 * as long as it is the same file (its path, size and time). An address that carries its version (`?v=`) is not asked again
 * for a week.
 */
final class MeshResponse
{
    /** @param  array<string, string>  $headers */
    public static function make(Request $request, string $path, array $headers = [], int $maxAge = 3600): BinaryFileResponse
    {
        $maxAge = $request->query('v') !== null ? 7 * 86400 : $maxAge;
        $response = response()->file($path, $headers + [
            'Content-Type' => 'model/stl', 'Cache-Control' => 'private, max-age='.$maxAge,
            // how much the page has to come to say how far it is: the compressed answer has no length of its own
            'X-Mesh-Bytes' => (string) filesize($path),
        ]);
        $response->setPrivate();   // a file response calls itself public by default: a customer's model stays in their own browser
        $response->setEtag(md5($path.'|'.filesize($path).'|'.filemtime($path).'|'.implode('|', $headers)));
        $response->isNotModified($request);

        return $response;
    }

    /** What changes in an address when the file behind it does. */
    public static function version(?string $path): string
    {
        return $path !== null && is_file($path) ? substr(md5($path.'|'.filesize($path).'|'.filemtime($path)), 0, 10) : '0';
    }
}
