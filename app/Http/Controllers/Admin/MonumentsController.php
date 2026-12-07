<?php

namespace App\Http\Controllers\Admin;

use App\Domain\Tools\MapMonuments;
use App\Http\Controllers\Controller;
use App\Models\FarmOrder;
use App\Models\ModelFile;
use App\Models\User;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\View\View;
use Symfony\Component\HttpFoundation\BinaryFileResponse;

/**
 * /admin/farm/monuments: the monuments of the maps' library (storage/app/maps/monuments/<Wikidata id>, MapMonuments).
 * Roman, 7 Dec 2026: "Generovat automaticky. V adminu nové památky mít jako schválené." A monument is generated without
 * asking and is approved as it is made; here it can be rejected ("Zamítnout": laid on no map and not generated again)
 * and let back ("Vrátit"). The status lives in the monument's meta.json, no table (docs/W.md section 23).
 */
class MonumentsController extends Controller
{
    /** the pictures of a monument's directory the page shows */
    public const FILES = ['photo.jpg' => 'image/jpeg', 'concept.png' => 'image/png'];

    public function index(): View
    {
        $rows = MapMonuments::library();
        // the map each was made for, its owner and its orders (meta.json made_for: the file of the map, the visitor)
        $fileIds = array_values(array_filter(array_map(fn ($r) => ($r['meta']['made_for']['subject_type'] ?? '') === 'model_file' ? (int) ($r['meta']['made_for']['subject_id'] ?? 0) : 0, $rows)));
        $files = $fileIds ? ModelFile::whereIn('id', $fileIds)->get()->keyBy('id') : collect();
        $orders = $fileIds ? FarmOrder::whereIn('model_file_id', $fileIds)->orderBy('id')->get(['id', 'token', 'number', 'model_file_id'])->groupBy('model_file_id') : collect();
        $userIds = array_values(array_filter(array_map(fn ($r) => (int) ($r['meta']['made_for']['user_id'] ?? 0), $rows)));
        $users = $userIds ? User::whereIn('id', $userIds)->get(['id', 'email'])->keyBy('id') : collect();

        return view('admin.farm.monuments', ['rows' => $rows, 'files' => $files, 'orders' => $orders, 'users' => $users]);
    }

    public function reject(Request $request, string $qid): RedirectResponse
    {
        MapMonuments::setStatus($this->known($qid), MapMonuments::REJECTED, $request->user()?->email);

        return back()->with('status', 'Památka '.$qid.' je zamítnutá: na mapy se nepokládá a znovu se negeneruje.');
    }

    public function restore(Request $request, string $qid): RedirectResponse
    {
        MapMonuments::setStatus($this->known($qid), MapMonuments::APPROVED, $request->user()?->email);

        return back()->with('status', 'Památka '.$qid.' je znovu schválená.');
    }

    /** The photograph the model was made after, or the picture drawn of it for the generator. */
    public function file(string $qid, string $name): BinaryFileResponse
    {
        $path = MapMonuments::root().'/'.$this->known($qid).'/'.$name;
        abort_unless(isset(self::FILES[$name]) && is_file($path), 404);

        return response()->file($path, ['Content-Type' => self::FILES[$name], 'Cache-Control' => 'private, max-age=86400']);
    }

    private function known(string $qid): string
    {
        abort_unless(preg_match('/^Q\d+$/', $qid) && MapMonuments::modelOf($qid) !== null, 404);

        return $qid;
    }
}
