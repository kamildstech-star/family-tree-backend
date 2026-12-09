<?php

namespace App\Http\Controllers;

use App\Family\Branches;
use Illuminate\Http\Request;
use Illuminate\Pagination\LengthAwarePaginator;
use Illuminate\Support\Facades\DB;
use Inertia\Inertia;

final class FamilyController extends Controller
{
    public function directory()
    {
        return Inertia::render('Directory', ['elders' => Branches::elders()]);
    }

    public function dashboard(Request $r)
    {
        $active = DB::table('persons')->whereNull('archived_at');

        return Inertia::render('Dashboard', [
            'counts' => ['members' => (clone $active)->count(),
                'featuredElders' => DB::table('featured_elders')->where('is_enabled', true)->count(),
                'incompleteProfiles' => (clone $active)->where(fn ($q) => $q->where('birth_precision', 'unknown')->orWhere('life_status', 'unknown'))->count()],
            'recentActivity' => $r->user()->can('family-admin') ? AdminController::auditQuery()->limit(8)->get()->map([AdminController::class, 'eventSummary']) : [],
        ]);
    }

    private function options(Request $r, string $person): array
    {
        $max = (int) config('family.tree_max_depth');
        $input = $r->validate([
            'scope' => ['nullable', 'in:ancestors,descendants'], 'depth' => ['nullable', 'integer', "between:1,$max"],
            'view' => ['nullable', 'in:tree,grid,list'], 'include_partners' => ['nullable', 'boolean'],
            'page' => ['nullable', 'integer', 'min:1', 'max:1000'],
        ]);
        $depth = $input['depth'] ?? DB::table('featured_elders')->where('person_id', $person)->where('is_enabled', true)->value('default_depth')
            ?? DB::table('family_settings')->where('id', 1)->value('default_tree_depth') ?? 3;

        return [$input['scope'] ?? 'descendants', min($max, (int) $depth), (bool) ($input['include_partners'] ?? true), $input['view'] ?? 'tree', (int) ($input['page'] ?? 1)];
    }

    public function tree(Request $r, string $person)
    {
        [$scope, $depth, $context, $view] = $this->options($r, $person);
        $branch = Branches::query($person, $scope, $depth, $context, $r->user()->can('family-edit'));

        return Inertia::render('Tree', ['branch' => $branch, 'view' => $view, 'maxDepth' => config('family.tree_max_depth'), 'includePartners' => $context]);
    }

    public function branch(Request $r, string $person)
    {
        [$scope, $depth, $context] = $this->options($r, $person);

        return response()->json(Branches::query($person, $scope, $depth, $context, $r->user()->can('family-edit')));
    }

    public function members(Request $r, string $person)
    {
        [$scope, $depth, $context, , $page] = $this->options($r, $person);
        $branch = Branches::query($person, $scope, $depth, $context, $r->user()->can('family-edit'));
        $data = new LengthAwarePaginator(
            array_slice($branch['persons'], ($page - 1) * 40, 40), count($branch['persons']), 40, $page,
            ['path' => $r->url(), 'query' => $r->query()],
        );
        unset($branch['persons'], $branch['parentRelationships'], $branch['partnerships']);

        return response()->json(['branch' => $branch, 'members' => $data]);
    }
}
