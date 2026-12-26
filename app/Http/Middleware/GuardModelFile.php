<?php

namespace App\Http\Middleware;

use App\Domain\Files\DownloadGate;
use App\Models\DesignerModel;
use App\Models\ModelFile;
use App\Support\Track;
use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * Stands before every address that hands out the geometry of a model file (the STL, a slicer project, anything
 * derived from it). A designer's file is given only when the designer allowed the download; otherwise only the
 * designer and the farm's operators get it. A generated model is given only to a signed-in visitor (DownloadGate).
 * Everybody else's files (uploads, tool models) pass as before.
 *
 * A download that goes through is counted (events: download) with the card or the file as its subject.
 */
class GuardModelFile
{
    public function handle(Request $request, Closure $next, string $counts = ''): Response
    {
        $file = $request->route('modelFile');
        $card = null;
        if ($file instanceof ModelFile && $file->origin === 'portfolio') {
            $card = DesignerModel::where('model_file_id', $file->id)->first();
            $user = $request->user();
            $trusted = $user && ($user->id === $file->owner_user_id || $user->isAdmin());
            if (! $trusted && ! ($card && $card->download_allowed && $card->getAttribute('visible'))) {
                abort(403, 'This file is not offered for download.');
            }
        }
        // a generated model goes only to a signed-in visitor (DownloadGate): the page sends a guest to the registration
        // and brings them back to the model afterwards
        $download = $counts === 'project' || ($counts === 'stl' && $request->boolean('download'));
        // ("part": a piece of an edited model, gated like the whole but not counted)
        if (($download || $counts === 'part') && $file instanceof ModelFile && DownloadGate::refused($file, $request->user())) {
            Track::event('failed', $file, ['step' => 'download', 'code' => 401, 'kind' => $counts === 'project' ? '3mf' : 'stl']);
            if ($request->expectsJson()) {
                abort(401, __('download.account.note'));
            }
            $referer = (string) $request->headers->get('referer');
            $request->session()->put('url.intended', $referer !== '' && parse_url($referer, PHP_URL_HOST) === $request->getHost() ? $referer : url('/'));

            return redirect()->route('register')->with('status', __('download.account.note'));
        }
        $response = $next($request);

        // "project" always is a download; the plain STL only when the link says so (the 3D preview fetches it too)
        if ($file instanceof ModelFile && $download) {
            $meta = array_filter(['kind' => $counts === 'project' ? '3mf' : 'stl', 'tool' => $file->origin === 'tool' ? $file->kind() : null, 'printer' => $request->query('printer')]);
            // a download that did not go through (the project could not be made, the file is not ready) counts as a failure
            $response->isSuccessful()
                ? Track::event('download', $card ?? $file, $meta)
                : Track::event('failed', $card ?? $file, ['step' => 'download', 'code' => $response->getStatusCode()] + $meta);
        }

        return $response;
    }
}
