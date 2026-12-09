<?php

namespace App\Family;

use App\Models\User;
use Illuminate\Database\Query\Builder;
use Illuminate\Support\Arr;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\Validator;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;

final class People
{
    public static function require(string $id, bool $archivedAllowed = false, bool $lock = false): object
    {
        $q = DB::table('persons')->where('id', $id);
        if ($lock) {
            $q->lockForUpdate();
        }
        $person = $q->first();
        abort_if(! $person || ($person->archived_at !== null && ! $archivedAllowed), 404);

        return $person;
    }

    public static function actor(int $id, string $ability): User
    {
        $user = User::query()->lockForUpdate()->find($id);
        abort_unless($user && Gate::forUser($user)->allows($ability), 403);

        return $user;
    }

    public static function attributes(array $payload): array
    {
        $data = Validator::make($payload, [
            'full_name' => ['required', 'string', 'max:200'],
            'alternate_name' => ['nullable', 'string', 'max:200'],
            'gender' => ['nullable', 'in:male,female,unknown,unspecified,other'],
            'life_status' => ['nullable', 'in:living,deceased,unknown'],
            'birthplace' => ['nullable', 'string', 'max:240'],
            'biography' => ['nullable', 'string', 'max:5000'],
        ])->validate();
        $data['full_name'] = trim($data['full_name']);
        if ($data['full_name'] === '') {
            throw ValidationException::withMessages(['full_name' => 'Enter the member’s full name.']);
        }
        $status = $data['life_status'] ?? 'unknown';
        $birth = LifeDate::input($payload['birth'] ?? null, 'birth');
        $death = LifeDate::input($payload['death'] ?? null, 'death');
        if ($death['precision'] !== 'unknown' && $status !== 'deceased') {
            throw ValidationException::withMessages(['life_status' => 'Choose Deceased or explicitly clear the death date.']);
        }
        if (LifeDate::cannotPrecede($birth, $death)) {
            throw ValidationException::withMessages(['death' => 'The death date cannot precede the birth date.']);
        }

        return [
            'full_name' => $data['full_name'], 'alternate_name' => $data['alternate_name'] ?? null,
            'gender' => $data['gender'] ?? 'unknown', 'life_status' => $status,
            'birthplace' => $data['birthplace'] ?? null, 'biography' => $data['biography'] ?? null,
            ...LifeDate::columns($birth, 'birth'), ...LifeDate::columns($death, 'death'),
        ];
    }

    public static function insert(array $attrs, int $actor): string
    {
        $id = (string) Str::ulid();
        DB::table('persons')->insert([...$attrs, 'id' => $id, 'created_by' => $actor, 'updated_by' => $actor, 'created_at' => now(), 'updated_at' => now()]);
        Audit::write($actor, 'member.created', 'person', $id, [$id]);

        return $id;
    }

    public static function create(array $payload, int $actor): string
    {
        $attrs = self::attributes($payload);

        return DB::transaction(function () use ($attrs, $actor, $payload) {
            self::actor($actor, 'family-edit');
            $id = self::insert($attrs, $actor);
            if (! empty($payload['photo_id'])) {
                Photos::attachLocked($id, $payload['photo_id'], $actor, false);
            }

            return $id;
        }, 3);
    }

    public static function update(string $id, array $payload, int $actor): void
    {
        DB::transaction(function () use ($id, $payload, $actor) {
            self::actor($actor, 'family-edit');
            $old = self::require($id, false, true);
            if ((int) $old->lock_version !== (int) $payload['lock_version']) {
                throw ValidationException::withMessages(['lock_version' => 'Another editor changed this member. Review the latest profile before saving your draft.'])->status(409);
            }
            if ($old->death_precision !== 'unknown' && ($payload['life_status'] ?? $old->life_status) !== 'deceased' && ! Arr::has($payload, 'death.precision')) {
                throw ValidationException::withMessages(['death' => 'Explicitly clear the existing death date before changing life status.']);
            }
            $current = array_intersect_key((array) $old, array_flip(['full_name', 'alternate_name', 'gender', 'life_status', 'birthplace', 'biography']));
            $current['birth'] = LifeDate::from($old, 'birth');
            $current['death'] = LifeDate::from($old, 'death');
            $attrs = self::attributes(array_replace($current, $payload));
            $changed = array_keys(array_filter($attrs, fn ($value, $key) => $value != $old->{$key}, ARRAY_FILTER_USE_BOTH));
            DB::table('persons')->where('id', $id)->update([...$attrs, 'lock_version' => (int) $old->lock_version + 1, 'updated_by' => $actor, 'updated_at' => now()]);
            if (! empty($payload['photo_id'])) {
                Photos::attachLocked($id, $payload['photo_id'], $actor, false);
            }
            Audit::write($actor, 'member.updated', 'person', $id, [$id], ['fields' => $changed]);
        }, 3);
    }

    public static function summary(object $row, bool $maskArchive = true): array
    {
        $placeholder = $maskArchive && $row->archived_at !== null;
        $emptyDate = ['year' => null, 'month' => null, 'day' => null, 'precision' => 'unknown', 'qualifier' => 'exact'];

        return [
            'id' => $row->id, 'fullName' => $placeholder ? 'Archived Member' : $row->full_name,
            'alternateName' => $placeholder ? null : $row->alternate_name,
            'gender' => $placeholder ? 'unknown' : $row->gender,
            'lifeStatus' => $placeholder ? 'unknown' : $row->life_status,
            'birth' => $placeholder ? $emptyDate : LifeDate::from($row, 'birth'),
            'death' => $placeholder ? $emptyDate : LifeDate::from($row, 'death'),
            'birthplace' => $placeholder ? null : $row->birthplace,
            'biography' => $placeholder ? null : $row->biography,
            'photoUrl' => $placeholder || ! $row->profile_media_id ? null : route('media.show', $row->profile_media_id, false),
            'profileMediaId' => $placeholder ? null : $row->profile_media_id,
            'lockVersion' => $placeholder ? null : (int) $row->lock_version, 'archived' => $row->archived_at !== null,
            'archivedPlaceholder' => $placeholder,
        ];
    }

    public static function card(object $row): array
    {
        return Arr::except(self::summary($row), ['biography', 'birthplace', 'alternateName', 'profileMediaId']);
    }

    public static function search(string $q, bool $archived = false): Builder
    {
        $query = DB::table('persons');
        $archived ? $query->whereNotNull('archived_at') : $query->whereNull('archived_at');
        if ($q !== '') {
            $pattern = '%'.strtr($q, ['!' => '!!', '%' => '!%', '_' => '!_']).'%';
            $query->where(fn ($where) => $where
                ->whereRaw("full_name LIKE ? ESCAPE '!'", [$pattern])
                ->orWhereRaw("alternate_name LIKE ? ESCAPE '!'", [$pattern]));
        }

        return $query->orderBy('full_name')->orderBy('id');
    }

    public static function withParentNames(Collection $persons): array
    {
        $parents = DB::table('parent_child_relationships as rel')->join('persons as p', 'rel.parent_id', '=', 'p.id')
            ->whereIn('rel.child_id', $persons->pluck('id'))->whereNull('p.archived_at')
            ->get(['rel.child_id', 'rel.parent_role', 'p.full_name'])->groupBy('child_id');

        return $persons->map(fn ($p) => [...self::card($p), 'parentNames' => $parents->get($p->id, collect())->pluck('full_name')->all()])->values()->all();
    }
}
