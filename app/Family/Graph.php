<?php

namespace App\Family;

use Closure;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;

final class Graph
{
    public static function mutate(int $actor, Closure $work, string $ability = 'family-edit'): mixed
    {
        if (DB::transactionLevel() !== 0) {
            throw new \LogicException('Graph mutations require a top-level transaction to guarantee a fresh snapshot.');
        }

        return DB::transaction(function () use ($actor, $work, $ability) {
            // The sentinel locking read comes before the repeatable-read snapshot.
            // Graph writers must not be called from another graph transaction.
            abort_unless(DB::table('family_graph_state')->where('id', 1)->lockForUpdate()->first(), 503);
            People::actor($actor, $ability);
            $result = $work();
            DB::table('family_graph_state')->where('id', 1)->increment('revision', 1, ['updated_at' => now()]);

            return $result;
        }, 3);
    }

    public static function fail(string $message, string $field = 'relationship'): never
    {
        throw ValidationException::withMessages([$field => $message]);
    }

    /** Call from inside the serialized graph mutation, never from preflight validation. */
    public static function versionedLinkLocked(string $table, string $id, int $expectedVersion, ?Closure $authorize = null): object
    {
        $link = DB::table($table)->where('id', $id)->lockForUpdate()->first();
        abort_unless($link, 404);
        $authorize?->__invoke($link);
        if ((int) $link->lock_version !== $expectedVersion) {
            throw ValidationException::withMessages([
                'lock_version' => 'This relationship changed. Reload the profile and review the current relationship before saving or removing it.',
            ])->status(409);
        }

        return $link;
    }

    private static function person(string $id): object
    {
        $person = DB::table('persons')->where('id', $id)->first();
        if (! $person || $person->archived_at !== null) {
            self::fail('Select a family member who is not archived.');
        }

        return $person;
    }

    private static function wouldCycle(string $parent, string $child, ?string $skip): bool
    {
        $front = [$child];
        $seen = [$child => true];
        while ($front !== []) {
            $next = [];
            foreach (array_chunk($front, 200) as $batch) {
                $edges = DB::table('parent_child_relationships')->whereIn('parent_id', $batch)
                    ->when($skip, fn ($q) => $q->where('id', '<>', $skip))->orderBy('child_id')->limit(25001)->pluck('child_id');
                foreach ($edges as $id) {
                    if ($id === $parent) {
                        return true;
                    }
                    if (! isset($seen[$id])) {
                        $seen[$id] = true;
                        $next[] = $id;
                        if (count($seen) > 25000) {
                            self::fail('This relationship cannot be checked safely in the current family graph.');
                        }
                    }
                }
                if ($edges->count() >= 25001) {
                    self::fail('This relationship cannot be checked safely in the current family graph.');
                }
            }
            $front = $next;
        }

        return false;
    }

    public static function parentLocked(string $parent, string $child, string $role, int $actor, string $kind = 'unspecified', ?string $note = null): string
    {
        return self::writeParentLocked($parent, $child, $role, $actor, $kind, $note);
    }

    public static function replaceParentLocked(string $id, int $expectedVersion, string $parent, ?string $child, string $role, int $actor, string $kind = 'unspecified', ?string $note = null): string
    {
        $existing = self::versionedLinkLocked('parent_child_relationships', $id, $expectedVersion);
        if ($child !== null && $child !== $existing->child_id) {
            self::fail('The child of an existing parent link cannot be changed.');
        }

        return self::writeParentLocked($parent, $existing->child_id, $role, $actor, $kind, $note, $existing);
    }

    private static function writeParentLocked(string $parent, string $child, string $role, int $actor, string $kind, ?string $note, ?object $existing = null): string
    {
        if ($parent === $child) {
            self::fail('A member cannot be their own parent.');
        }
        self::person($parent);
        self::person($child);
        $replace = $existing?->id;
        $links = DB::table('parent_child_relationships')->where('child_id', $child)
            ->when($replace, fn ($q) => $q->where('id', '<>', $replace))->get();
        if ($links->contains('parent_id', $parent)) {
            self::fail('These members are already connected as parent and child.');
        }
        if ($links->contains('parent_role', $role)) {
            self::fail('This member already has a '.($role === 'father' ? 'father' : 'mother').'. Use Replace Parent to change the link.');
        }
        if (self::wouldCycle($parent, $child, $replace)) {
            self::fail('This connection would create an ancestry cycle.');
        }
        $values = ['parent_id' => $parent, 'child_id' => $child, 'parent_role' => $role, 'lineage_kind' => $kind, 'source_note' => $note, 'updated_by' => $actor, 'updated_at' => now()];
        $id = $replace ?? (string) Str::ulid();
        if ($existing) {
            DB::table('parent_child_relationships')->where('id', $id)->update([
                ...$values, 'lock_version' => (int) $existing->lock_version + 1,
            ]);
        } else {
            DB::table('parent_child_relationships')->insert([...$values, 'id' => $id, 'created_by' => $actor, 'created_at' => now()]);
        }
        Audit::write($actor, $existing ? 'parent.replaced' : 'parent.linked', 'parent', $id, [$parent, $child], ['role' => $role, 'kind' => $kind]);

        return $id;
    }

    public static function partnershipLocked(string $one, string $two, int $actor, array $attrs = []): string
    {
        if ($one === $two) {
            self::fail('A member cannot be their own spouse or partner.');
        }
        self::person($one);
        self::person($two);
        $pair = [$one, $two];
        sort($pair, SORT_STRING);
        if (DB::table('partnerships')->where('person_a_id', $pair[0])->where('person_b_id', $pair[1])->exists()) {
            self::fail('These members are already connected as spouses or partners.');
        }
        $id = (string) Str::ulid();
        DB::table('partnerships')->insert([
            'id' => $id, 'person_a_id' => $pair[0], 'person_b_id' => $pair[1], ...$attrs,
            'created_by' => $actor, 'updated_by' => $actor, 'created_at' => now(), 'updated_at' => now(),
        ]);
        Audit::write($actor, 'partnership.linked', 'partnership', $id, $pair);

        return $id;
    }

    public static function relative(string $source, array $data, int $actor): bool
    {
        $new = isset($data['person']) ? People::attributes($data['person']) : null;

        return self::mutate($actor, function () use ($source, $new, $data, $actor) {
            self::person($source);
            $kind = $data['kind'];
            $rel = $data['existing_person_id'] ?? null;
            if (($new === null) === ($rel === null)) {
                self::fail('Choose one existing member or create one new member.');
            }
            if ($rel === $source) {
                self::fail('Choose a different family member.');
            }
            if ($rel !== null) {
                self::person($rel);
            }
            $intermediary = null;
            if ($kind === 'grandfather') {
                $side = $data['lineage_side'] ?? null;
                if ($side === null) {
                    self::fail('Choose Father’s Father or Mother’s Father.', 'lineage_side');
                }
                $intermediary = DB::table('parent_child_relationships')->where('child_id', $source)->where('parent_role', $side)->value('parent_id');
                if (! $intermediary) {
                    self::fail('Add or link the intermediary '.($side === 'father' ? 'father' : 'mother').' first. You can save an unlinked member separately.');
                }
            }
            $siblingParents = [];
            if ($kind === 'sibling') {
                $allParents = DB::table('parent_child_relationships')->where('child_id', $source)->get();
                $wanted = $data['shared_parent_ids'] ?? [];
                if ($allParents->isEmpty() && ($data['unlinked'] ?? false) && $new !== null && $wanted === []) {
                    People::insert($new, $actor);

                    return false;
                }
                if ($wanted === []) {
                    self::fail('Choose a known shared parent. Without one, you can save a new unlinked profile only.');
                }
                foreach ($wanted as $id) {
                    $edge = $allParents->firstWhere('parent_id', $id);
                    if (! $edge) {
                        self::fail('A selected parent is not linked to this member.');
                    }
                    $siblingParents[] = $edge;
                }
            }
            $rel ??= People::insert($new, $actor);
            $lineage = $data['lineage_kind'] ?? 'unspecified';
            match ($kind) {
                'father', 'mother' => self::parentLocked($rel, $source, $kind, $actor, kind: $lineage),
                'grandfather' => self::parentLocked($rel, $intermediary, 'father', $actor, kind: $lineage),
                'child' => self::linkChild($source, $rel, $data, $actor, $lineage),
                'sibling' => self::linkSibling($rel, $siblingParents, $actor, $lineage),
                'spouse' => self::partnershipLocked($source, $rel, $actor),
            };

            return true;
        });
    }

    private static function linkChild(string $parent, string $child, array $data, int $actor, string $lineage): void
    {
        $role = $data['parent_role'] ?? null;
        if ($role === null) {
            self::fail('Choose whether this member will be the child’s father or mother.', 'parent_role');
        }
        self::parentLocked($parent, $child, $role, $actor, kind: $lineage);
        if (! empty($data['other_parent_id'])) {
            self::parentLocked($data['other_parent_id'], $child, $role === 'father' ? 'mother' : 'father', $actor, kind: $lineage);
        }
    }

    private static function linkSibling(string $sibling, array $parents, int $actor, string $lineage): void
    {
        foreach ($parents as $edge) {
            if (! DB::table('parent_child_relationships')->where('child_id', $sibling)->where('parent_id', $edge->parent_id)->where('parent_role', $edge->parent_role)->exists()) {
                self::parentLocked($edge->parent_id, $sibling, $edge->parent_role, $actor, kind: $lineage);
            }
        }
    }

    public static function archive(string $id, int $actor, bool $archived, int $version, ?string $reason = null): void
    {
        self::mutate($actor, function () use ($id, $actor, $archived, $version, $reason) {
            $person = People::require($id, true, true);
            if ((int) $person->lock_version !== $version) {
                self::fail('This member changed. Reload before changing their archive state.', 'lock_version');
            }
            if (($person->archived_at !== null) === $archived) {
                self::fail('This member is already in the requested state.');
            }
            DB::table('persons')->where('id', $id)->update([
                'archived_at' => $archived ? now() : null, 'archived_by' => $archived ? $actor : null,
                'archive_reason' => $archived ? $reason : null, 'lock_version' => $version + 1,
                'updated_by' => $actor, 'updated_at' => now(),
            ]);
            if ($archived) {
                DB::table('featured_elders')->where('person_id', $id)->update(['is_enabled' => false, 'updated_at' => now()]);
            }
            Audit::write($actor, $archived ? 'member.archived' : 'member.restored', 'person', $id, [$id]);
        }, 'family-admin');
    }
}
