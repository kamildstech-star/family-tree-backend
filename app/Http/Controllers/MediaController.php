<?php

namespace App\Http\Controllers;

use App\Family\People;
use App\Family\Photos;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Inertia\Inertia;

final class MediaController extends Controller
{
    public function index(Request $r)
    {
        $person = $r->validate(['person_id' => ['nullable', 'ulid']])['person_id'] ?? null;
        $photos = DB::table('media as m')->join('persons as p', 'p.id', '=', 'm.person_id')
            ->whereNull('p.archived_at')->where('m.status', 'ready')
            ->when($person, fn ($q) => $q->where('m.person_id', $person))
            ->orderByDesc('m.created_at')->orderByDesc('m.id')
            ->paginate(24, ['m.*', 'p.full_name as person_name'])->withQueryString()
            ->through(fn ($m) => [...Photos::summary($m), 'personName' => $m->person_name]);

        return Inertia::render('Photos', ['photos' => $photos, 'filters' => ['person_id' => $person]]);
    }

    public function upload(Request $r)
    {
        $input = $r->validate(['photo' => ['required', 'file', 'max:10240', 'mimetypes:image/jpeg,image/png,image/webp']]);

        return response()->json(Photos::stage($input['photo'], $r->user()->id), 201);
    }

    public function show(Request $r, string $media)
    {
        $row = DB::table('media as m')->leftJoin('persons as p', 'p.id', '=', 'm.person_id')
            ->where('m.id', $media)->where('m.status', 'ready')->first(['m.*', 'p.archived_at']);
        abort_unless($row, 404);
        if ($row->person_id === null) {
            abort_unless($r->user()->can('family-edit') && (int) $row->uploaded_by === $r->user()->id, 404);
        } else {
            abort_if($row->archived_at !== null && ! $r->user()->can('family-admin'), 404);
        }
        $disk = Storage::disk($row->disk);
        abort_unless($disk->exists($row->thumbnail_key), 404);

        return $disk->response($row->thumbnail_key, 'profile-photo.webp', [
            'Content-Type' => 'image/webp', 'Cache-Control' => 'private, no-store',
        ]);
    }

    public function attach(Request $r, string $person)
    {
        $photo = $r->validate(['photo_id' => ['required', 'ulid']])['photo_id'];
        DB::transaction(function () use ($r, $person, $photo) {
            People::actor($r->user()->id, 'family-edit');
            People::require($person, false, true);
            Photos::attachLocked($person, $photo, $r->user()->id);
        }, 3);

        return back()->with('success', 'Profile photo saved.');
    }

    public function choose(Request $r, string $person)
    {
        $photo = $r->validate(['photo_id' => ['required', 'ulid']])['photo_id'];
        Photos::choose($person, $photo, $r->user()->id);

        return back()->with('success', 'Profile photo updated.');
    }

    public function remove(Request $r, string $media)
    {
        Photos::remove($media, $r->user()->id);

        return back()->with('success', 'Photo removed.');
    }
}
