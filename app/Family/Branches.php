<?php

namespace App\Family;

use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;

final class Branches
{
    public static function query(string $root, string $scope, int $depth, bool $includePartners, bool $canEdit): array
    {
        // InnoDB consistent read: all queries for one branch use the same snapshot.
        return DB::transaction(function () use ($root, $scope, $depth, $includePartners, $canEdit) {
            $origin = People::require($root, true);
            $revision = (int) DB::table('family_graph_state')->where('id', 1)->value('revision');
            $cap = (int) config('family.tree_person_cap');
            $renderCap = (int) config('family.tree_render_cap');
            $people = [$root => true];
            $front = [$root];
            $cut = false;
            $from = $scope === 'ancestors' ? 'child_id' : 'parent_id';
            $into = $scope === 'ancestors' ? 'parent_id' : 'child_id';
            for ($level = 1; $level <= $depth && $front !== []; $level++) {
                $edges = DB::table('parent_child_relationships')->whereIn($from, $front)
                    ->orderBy($from)->orderBy($into)->limit($cap * 3 + 1)->get([$into]);
                $cut = $cut || $edges->count() > $cap * 3;
                $next = [];
                foreach ($edges as $edge) {
                    $id = $edge->{$into};
                    if (isset($people[$id])) {
                        continue;
                    }
                    if (count($people) >= $cap) {
                        $cut = true;
                        break;
                    }
                    $people[$id] = true;
                    $next[] = $id;
                }
                $front = $next;
            }
            $branch = array_keys($people);
            $context = [];
            if ($includePartners) {
                $partners = DB::table('partnerships')->where(fn ($q) => $q->whereIn('person_a_id', $branch)->orWhereIn('person_b_id', $branch))
                    ->orderBy('person_a_id')->orderBy('person_b_id')->limit($cap * 3 + 1)->get(['person_a_id', 'person_b_id']);
                $coParents = $scope === 'descendants'
                    ? DB::table('parent_child_relationships')->whereIn('child_id', array_values(array_diff($branch, [$root])))
                        ->whereNotIn('parent_id', $branch)->orderBy('parent_id')->limit($cap + 1)->pluck('parent_id')->all()
                    : [];
                $candidate = array_merge($coParents, $partners->flatMap(fn ($p) => [$p->person_a_id, $p->person_b_id])->all());
                $cut = $cut || $partners->count() > $cap * 3;
                foreach ($candidate as $id) {
                    if (isset($people[$id])) {
                        continue;
                    }
                    if (count($people) >= $cap) {
                        $cut = true;
                        break;
                    }
                    $people[$id] = true;
                    $context[] = $id;
                }
            }
            $ids = array_keys($people);
            $rows = DB::table('persons')->whereIn('id', $ids)->get()->keyBy('id');
            $ordered = collect($ids)->map(fn ($id) => $rows->get($id))->filter();
            $parentEdges = DB::table('parent_child_relationships')->whereIn('child_id', $ids)->whereIn('parent_id', $ids)
                ->orderBy('child_id')->orderBy('parent_role')->get()
                ->map(fn ($edge) => ['id' => $edge->id, 'parentId' => $edge->parent_id, 'childId' => $edge->child_id,
                    'parentRole' => $edge->parent_role, 'lineageKind' => $edge->lineage_kind])->all();
            $spouseEdges = $includePartners ? DB::table('partnerships')->whereIn('person_a_id', $ids)->whereIn('person_b_id', $ids)
                ->orderBy('person_a_id')->orderBy('person_b_id')->limit($renderCap + 1)->get()
                ->map(fn ($edge) => ['id' => $edge->id, 'personAId' => $edge->person_a_id, 'personBId' => $edge->person_b_id, 'status' => $edge->status])->all() : [];
            if (count($spouseEdges) > $renderCap) {
                $spouseEdges = array_slice($spouseEdges, 0, $renderCap);
                $cut = true;
            }
            $estimate = self::pathBudget($root, $depth, $renderCap, $parentEdges, $spouseEdges, $scope);
            $archived = $ordered->filter(fn ($row) => $row->archived_at !== null)->pluck('id')->values()->all();
            $beyond = $front === [] ? [] : DB::table('parent_child_relationships')->whereIn($from, $front)
                ->whereNotIn($into, $ids)->select($from)->distinct()->orderBy($from)->limit($cap)->pluck($from)
                ->map(fn ($person) => ['personId' => $person, 'hasMore' => true])->all();

            return [
                'rootPersonId' => $root, 'scope' => $scope, 'depth' => $depth, 'graphRevision' => $revision,
                'persons' => $ordered->map(fn ($row) => People::card($row))->values()->all(),
                'branchPersonIds' => $branch, 'contextPersonIds' => $context, 'archivedPlaceholderIds' => $archived,
                'parentRelationships' => $parentEdges, 'partnerships' => $spouseEdges,
                'counts' => ['uniqueReturnedPeople' => $ordered->count(), 'returnedBranchPeople' => count($branch),
                    'returnedContextPeople' => count($context), 'returnedArchivedPlaceholders' => count($archived)],
                'limits' => ['truncated' => $cut || $estimate > $renderCap,
                    'reason' => $estimate > $renderCap ? 'RENDER_LIMIT' : ($cut ? 'BRANCH_LIMIT_REACHED' : null),
                    'configuredPersonCap' => $cap, 'configuredRenderInstanceCap' => $renderCap,
                    'estimatedRenderInstances' => $estimate],
                'expansion' => $beyond,
                'capabilities' => ['canAddMember' => $canEdit, 'canEditRelationships' => $canEdit && $origin->archived_at === null],
            ];
        });
    }

    private static function pathBudget(string $root, int $depth, int $cap, array $parentEdges, array $spouseEdges, string $scope): int
    {
        $steps = [];
        $spouseCounts = [];
        foreach ($spouseEdges as $edge) {
            foreach ([$edge['personAId'], $edge['personBId']] as $id) {
                $spouseCounts[$id] = 1 + ($spouseCounts[$id] ?? 0);
            }
        }
        foreach ($parentEdges as $edge) {
            $from = $scope === 'ancestors' ? $edge['childId'] : $edge['parentId'];
            $to = $scope === 'ancestors' ? $edge['parentId'] : $edge['childId'];
            $steps[$from][] = $to;
        }
        $front = [$root => 1];
        $estimate = 0;
        for ($level = 0; $level <= $depth && $front !== []; $level++) {
            $next = [];
            foreach ($front as $id => $instances) {
                $estimate += $instances * (1 + ($spouseCounts[$id] ?? 0));
                if ($estimate > $cap) {
                    return $cap + 1;
                }
                foreach ($steps[$id] ?? [] as $to) {
                    $next[$to] = min($cap + 1, $instances + ($next[$to] ?? 0));
                }
            }
            $front = $next;
        }

        return $estimate;
    }

    public static function elders(bool $admin = false): Collection
    {
        $entries = DB::table('featured_elders')->when(! $admin, fn ($q) => $q->where('is_enabled', true))
            ->orderBy('sort_order')->orderBy('id')->limit($admin ? 201 : 200)->get();
        $people = DB::table('persons')->whereIn('id', $entries->pluck('person_id'))->get()->keyBy('id');

        return $entries->filter(fn ($e) => $people->has($e->person_id) && ($admin || $people[$e->person_id]->archived_at === null))
            ->map(fn ($e) => ['id' => $e->id, 'title' => $e->title, 'sortOrder' => (int) $e->sort_order,
                'isEnabled' => (bool) $e->is_enabled, 'defaultDepth' => (int) $e->default_depth,
                'person' => People::card($people[$e->person_id])])->values();
    }
}
