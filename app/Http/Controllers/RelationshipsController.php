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
            'lock_version' => [$relationship ? 'required' : 'prohibited', 'integer', 'min:1'],
        ]);
        $actor = $r->user()->id;
        Graph::mutate($actor, function () use ($input, $relationship, $actor) {
            $kind = $input['lineage_kind'] ?? 'unspecified';
            $note = $input['source_note'] ?? null;
            if ($relationship) {
                Graph::replaceParentLocked($relationship, (int) $input['lock_version'], $input['parent_id'], $input['child_id'] ?? null, $input['parent_role'], $actor, $kind, $note);

                return;
            }
            Graph::parentLocked($input['parent_id'], $input['child_id'], $input['parent_role'], $actor, $kind, $note);
        });

        return back()->with('success', $relationship ? 'Parent link updated.' : 'Parent linked.');
    }

    public function removeParent(Request $r, string $relationship)
    {
        $version = (int) $r->validate(['lock_version' => ['required', 'integer', 'min:1']])['lock_version'];
        $actor = $r->user()->id;
        Graph::mutate($actor, function () use ($relationship, $version, $actor, $r) {
            $edge = Graph::versionedLinkLocked('parent_child_relationships', $relationship, $version, function (object $link) use ($r) {
                People::require($link->child_id, $r->user()->can('family-admin'));
                People::require($link->parent_id, $r->user()->can('family-admin'));
            });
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
            'lock_version' => [$partnership ? 'required' : 'prohibited', 'integer', 'min:1'],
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
                $old = $this->activePartnershipLocked($partnership, (int) $input['lock_version']);
                $start = $dates['start_date'] ?? ($old->start_date === null ? null : json_decode($old->start_date, true));
                $end = $dates['end_date'] ?? ($old->end_date === null ? null : json_decode($old->end_date, true));
                if ($start && $end && LifeDate::cannotPrecede($start, $end)) {
                    Graph::fail('The end date cannot precede the start date.', 'end_date');
                }
                DB::table('partnerships')->where('id', $partnership)->update([
                    ...$attrs, 'lock_version' => (int) $old->lock_version + 1, 'updated_by' => $actor, 'updated_at' => now(),
                ]);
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
        $version = (int) $r->validate(['lock_version' => ['required', 'integer', 'min:1']])['lock_version'];
        $actor = $r->user()->id;
        Graph::mutate($actor, function () use ($partnership, $version, $actor) {
            $row = $this->activePartnershipLocked($partnership, $version);
            DB::table('partnerships')->where('id', $partnership)->delete();
            Audit::write($actor, 'partnership.unlinked', 'partnership', $partnership, [$row->person_a_id, $row->person_b_id]);
        });

        return back()->with('success', 'Partnership removed. Child parentage was not changed.');
    }

    private function activePartnershipLocked(string $id, int $version): object
    {
        return Graph::versionedLinkLocked('partnerships', $id, $version, function (object $link) {
            People::require($link->person_a_id);
            People::require($link->person_b_id);
        });
    }
}
