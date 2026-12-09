<?php

namespace App\Http\Controllers;

use App\Family\Graph;
use App\Family\People;
use App\Family\Photos;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;
use Inertia\Inertia;

final class MembersController extends Controller
{
    public function index(Request $r)
    {
        $input = $r->validate(['q' => ['nullable', 'string', 'max:100'], 'archived' => ['nullable', 'boolean']]);
        $archived = (bool) ($input['archived'] ?? false);
        abort_if($archived && ! $r->user()->can('family-admin'), 403);
        $q = trim($input['q'] ?? '');

        return Inertia::render('Members/Index', [
            'members' => People::search($q, $archived)->paginate(24)->withQueryString()
                ->through(fn ($p) => $archived ? People::summary($p, false) : People::card($p)),
            'filters' => ['q' => $q, 'archived' => $archived],
        ]);
    }

    public function search(Request $r)
    {
        $q = trim($r->validate(['q' => ['nullable', 'string', 'max:100']])['q'] ?? '');
        $rows = $q !== '' ? People::search($q)->limit(20)->get() : collect();

        return response()->json(['members' => People::withParentNames($rows)]);
    }

    private function detailsPayload(Request $r, string $person): array
    {
        $admin = $r->user()->can('family-admin');
        $origin = People::require($person, $admin);
        $parentEdges = DB::table('parent_child_relationships')->where('child_id', $person)->orderBy('parent_role')->get();
        $childEdges = DB::table('parent_child_relationships')->where('parent_id', $person)->orderBy('child_id')->paginate(40, ['*'], 'children_page');
        $partnerEdges = DB::table('partnerships')->where(fn ($q) => $q->where('person_a_id', $person)->orWhere('person_b_id', $person))
            ->orderBy('id')->paginate(40, ['*'], 'partners_page');
        $other = fn ($edge) => $edge->person_a_id === $person ? $edge->person_b_id : $edge->person_a_id;
        $ids = array_values(array_unique($parentEdges->pluck('parent_id')->merge($childEdges->pluck('child_id'))
            ->merge($partnerEdges->getCollection()->map($other))->all()));
        $rows = DB::table('persons')->whereIn('id', $ids)->get()->keyBy('id');
        $known = fn ($id) => People::card($rows[$id]);
        $edgeSummary = fn ($edge, $id) => ['id' => $edge->id, 'role' => $edge->parent_role, 'lineageKind' => $edge->lineage_kind, 'lockVersion' => (int) $edge->lock_version,
            'sourceNote' => ($origin->archived_at || $rows[$id]->archived_at) ? null : $edge->source_note, 'person' => $known($id)];

        return [
            'person' => People::summary($origin, ! $admin),
            'parents' => $parentEdges->map(fn ($edge) => $edgeSummary($edge, $edge->parent_id))->all(),
            'children' => $childEdges->getCollection()->map(fn ($edge) => $edgeSummary($edge, $edge->child_id))->all(),
            'partners' => $partnerEdges->getCollection()->map(fn ($edge) => [
                'id' => $edge->id, 'status' => $edge->status, 'lockVersion' => (int) $edge->lock_version, 'person' => $known($other($edge)),
                'notes' => ($origin->archived_at || $rows[$other($edge)]->archived_at) ? null : $edge->notes,
                'startDate' => $edge->start_date ? json_decode($edge->start_date, true) : null,
                'endDate' => $edge->end_date ? json_decode($edge->end_date, true) : null,
            ])->all(),
            'relatedPagination' => ['children' => ['page' => $childEdges->currentPage(), 'lastPage' => $childEdges->lastPage(), 'total' => $childEdges->total()],
                'partners' => ['page' => $partnerEdges->currentPage(), 'lastPage' => $partnerEdges->lastPage(), 'total' => $partnerEdges->total()]],
            'photos' => DB::table('media')->where('person_id', $person)->where('status', 'ready')->latest()->limit(50)->get()->map([Photos::class, 'summary']),
        ];
    }

    public function show(Request $r, string $person)
    {
        return Inertia::render('Members/Show', $this->detailsPayload($r, $person));
    }

    public function details(Request $r, string $person)
    {
        return response()->json($this->detailsPayload($r, $person));
    }

    public function create()
    {
        return Inertia::render('Members/Form', ['person' => null]);
    }

    public function edit(string $person)
    {
        return Inertia::render('Members/Form', ['person' => People::summary(People::require($person))]);
    }

    public function store(Request $r)
    {
        $extra = $r->validate(['photo_id' => ['nullable', 'ulid']]);
        $id = People::create([...$r->only(['full_name', 'alternate_name', 'gender', 'life_status', 'birthplace', 'biography', 'birth', 'death']), ...$extra], $r->user()->id);

        return redirect()->route('members.show', $id)->with('success', 'Member added.');
    }

    public function update(Request $r, string $person)
    {
        $extra = $r->validate(['photo_id' => ['nullable', 'ulid'], 'lock_version' => ['required', 'integer', 'min:1']]);
        People::update($person, [...$r->only(['full_name', 'alternate_name', 'gender', 'life_status', 'birthplace', 'biography', 'birth', 'death']), ...$extra], $r->user()->id);

        return redirect()->route('members.show', $person)->with('success', 'Changes saved.');
    }

    public function relative(Request $r, string $person)
    {
        $input = $r->validate([
            'kind' => ['required', Rule::in(['father', 'mother', 'grandfather', 'child', 'spouse', 'sibling'])],
            'existing_person_id' => ['nullable', 'ulid'], 'person' => ['nullable', 'array:full_name,alternate_name,gender,life_status,birth,death,birthplace,biography'],
            'lineage_side' => ['nullable', 'in:father,mother'], 'parent_role' => ['nullable', 'in:father,mother'],
            'other_parent_id' => ['nullable', 'ulid'], 'shared_parent_ids' => ['nullable', 'array', 'max:2'],
            'shared_parent_ids.*' => ['ulid', 'distinct'], 'unlinked' => ['nullable', 'boolean'],
            'lineage_kind' => ['nullable', 'in:unspecified,biological,adoptive'],
        ]);
        $linked = Graph::relative($person, $input, $r->user()->id);

        return back()->with('success', $linked ? 'Relationship saved.' : 'Member saved as a separate profile. No sibling relationship was linked.');
    }

    public function archive(Request $r, string $person)
    {
        $input = $r->validate(['reason' => ['required', 'string', 'max:240'], 'lock_version' => ['required', 'integer', 'min:1']]);
        Graph::archive($person, $r->user()->id, true, (int) $input['lock_version'], trim($input['reason']));

        return redirect()->route('members.show', $person)->with('success', 'Member archived. Family links have been retained.');
    }

    public function restore(Request $r, string $person)
    {
        $input = $r->validate(['lock_version' => ['required', 'integer', 'min:1']]);
        Graph::archive($person, $r->user()->id, false, (int) $input['lock_version']);

        return redirect()->route('members.show', $person)->with('success', 'Member restored. Any previously featured listing remains disabled.');
    }
}
