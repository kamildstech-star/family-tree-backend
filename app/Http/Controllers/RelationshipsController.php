<?php

namespace App\Http\Controllers;

use App\Family\Audit;
use App\Family\Graph;
use App\Family\LifeDate;
use App\Family\People;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

final class RelationshipsController extends Controller
{
    public function setParent(Request $r, ?string $relationship = null)
    {
        $input = $r->validate([
            'parent_id' => ['required', 'ulid'], 'child_id' => [$relationship ? 'nullable' : 'required', 'ulid'],
            'parent_role' => ['required', 'in:father,mother'], 'lineage_kind' => ['nullable', 'in:unspecified,biological,adoptive'],
            'source_note' => ['nullable', 'string', 'max:500'],
        ]);
        $actor = $r->user()->id;
        Graph::mutate($actor, function () use ($input, $relationship, $actor) {
            $child = $input['child_id'] ?? null;
            if ($relationship) {
                $old = DB::table('parent_child_relationships')->where('id', $relationship)->first();
                abort_unless($old, 404);
                if ($child && $child !== $old->child_id) {
                    Graph::fail('The child of an existing parent link cannot be changed.');
                }
                $child = $old->child_id;
            }
            Graph::parentLocked($input['parent_id'], $child, $input['parent_role'], $actor, $relationship, $input['lineage_kind'] ?? 'unspecified', $input['source_note'] ?? null);
        });

        return back()->with('success', $relationship ? 'Parent link updated.' : 'Parent linked.');
    }

    public function removeParent(Request $r, string $relationship)
    {
        $actor = $r->user()->id;
        Graph::mutate($actor, function () use ($relationship, $actor, $r) {
            $edge = DB::table('parent_child_relationships')->where('id', $relationship)->first();
            abort_unless($edge, 404);
            People::require($edge->child_id, $r->user()->can('family-admin'));
            People::require($edge->parent_id, $r->user()->can('family-admin'));
            DB::table('parent_child_relationships')->where('id', $relationship)->delete();
            Audit::write($actor, 'parent.unlinked', 'parent', $relationship, [$edge->parent_id, $edge->child_id]);
        });

        return back()->with('success', 'Parent link removed. Both member profiles have been retained.');
    }

    public function setPartnership(Request $r, ?string $partnership = null)
    {
        $input = $r->validate([
            'person_a_id' => [$partnership ? 'prohibited' : 'required', 'ulid'],
            'person_b_id' => [$partnership ? 'prohibited' : 'required', 'ulid'],
            'status' => ['nullable', 'in:unknown,married,partners,separated,divorced,widowed'],
            'notes' => ['nullable', 'string', 'max:5000'],
        ]);
        $dates = [];
        foreach (['start_date', 'end_date'] as $key) {
            if ($r->has($key)) {
                $dates[$key] = LifeDate::input($r->input($key), $key);
            }
        }
        $attrs = [...array_intersect_key($input, array_flip(['status', 'notes'])), ...array_map(fn ($value) => json_encode($value, JSON_THROW_ON_ERROR), $dates)];
        $attrs['status'] = $attrs['status'] ?? 'unknown';
        $actor = $r->user()->id;
        Graph::mutate($actor, function () use ($input, $partnership, $attrs, $dates, $actor) {
            if ($partnership) {
                $old = DB::table('partnerships')->where('id', $partnership)->first();
                abort_unless($old, 404);
                People::require($old->person_a_id);
                People::require($old->person_b_id);
                $start = $dates['start_date'] ?? ($old->start_date === null ? null : json_decode($old->start_date, true));
                $end = $dates['end_date'] ?? ($old->end_date === null ? null : json_decode($old->end_date, true));
                if ($start && $end && LifeDate::cannotPrecede($start, $end)) {
                    Graph::fail('The end date cannot precede the start date.', 'end_date');
                }
                DB::table('partnerships')->where('id', $partnership)->update([...$attrs, 'updated_by' => $actor, 'updated_at' => now()]);
                Audit::write($actor, 'partnership.updated', 'partnership', $partnership, [$old->person_a_id, $old->person_b_id]);

                return;
            }
            if (isset($dates['start_date'], $dates['end_date']) && LifeDate::cannotPrecede($dates['start_date'], $dates['end_date'])) {
                Graph::fail('The end date cannot precede the start date.', 'end_date');
            }
            Graph::partnershipLocked($input['person_a_id'], $input['person_b_id'], $actor, $attrs);
        });

        return back()->with('success', 'Partnership saved. Child parentage was not changed.');
    }

    public function removePartnership(Request $r, string $partnership)
    {
        $actor = $r->user()->id;
        Graph::mutate($actor, function () use ($partnership, $actor) {
            $row = DB::table('partnerships')->where('id', $partnership)->first();
            abort_unless($row, 404);
            People::require($row->person_a_id);
            People::require($row->person_b_id);
            DB::table('partnerships')->where('id', $partnership)->delete();
            Audit::write($actor, 'partnership.unlinked', 'partnership', $partnership, [$row->person_a_id, $row->person_b_id]);
        });

        return back()->with('success', 'Partnership removed. Child parentage was not changed.');
    }
}
