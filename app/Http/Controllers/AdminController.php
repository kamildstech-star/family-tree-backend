<?php

namespace App\Http\Controllers;

use App\Family\Audit;
use App\Family\Branches;
use App\Family\People;
use App\Models\User;
use App\Rules\PasswordBytes;
use Illuminate\Database\Query\Builder;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Str;
use Illuminate\Validation\Rule;
use Illuminate\Validation\Rules\Password;
use Illuminate\Validation\ValidationException;
use Inertia\Inertia;

final class AdminController extends Controller
{
    public function elders()
    {
        return Inertia::render('Admin/FeaturedElders', ['elders' => Branches::elders(true), 'maxDepth' => config('family.tree_max_depth')]);
    }

    public function feature(Request $r)
    {
        $max = config('family.tree_max_depth');
        $data = $r->validate([
            'person_id' => ['required', 'ulid'], 'title' => ['nullable', 'string', 'max:150'],
            'sort_order' => ['required', 'integer', 'between:0,999999'],
            'is_enabled' => ['required', 'boolean'], 'default_depth' => ['required', 'integer', "between:1,$max"],
        ]);
        $actor = $r->user()->id;
        DB::transaction(function () use ($data, $actor) {
            People::actor($actor, 'family-admin');
            People::require($data['person_id'], ! (bool) $data['is_enabled'], true);
            $current = DB::table('featured_elders')->where('person_id', $data['person_id'])->first();
            $values = [...$data, 'title' => $data['title'] ?? null, 'updated_at' => now()];
            if ($current) {
                DB::table('featured_elders')->where('id', $current->id)->update($values);
                $id = $current->id;
            } else {
                $id = (string) Str::ulid();
                DB::table('featured_elders')->insert([...$values, 'id' => $id, 'created_at' => now()]);
            }
            Audit::write($actor, 'elder.saved', 'featured_elder', $id, [$data['person_id']], ['enabled' => (bool) $data['is_enabled']]);
        }, 3);

        return back()->with('success', 'Featured elder saved.');
    }

    public function reorder(Request $r)
    {
        $ids = $r->validate(['ids' => ['required', 'list', 'max:200'], 'ids.*' => ['required', 'ulid', 'distinct']])['ids'];
        $actor = $r->user()->id;
        DB::transaction(function () use ($ids, $actor) {
            People::actor($actor, 'family-admin');
            $entries = DB::table('featured_elders')->whereIn('id', $ids)->orderBy('id')->lockForUpdate()->get()->keyBy('id');
            if ($entries->count() !== count($ids)) {
                throw ValidationException::withMessages(['ids' => 'One or more featured entries changed. Reload the directory and try again.']);
            }
            foreach ($ids as $position => $id) {
                DB::table('featured_elders')->where('id', $id)->update(['sort_order' => 10 * $position, 'updated_at' => now()]);
            }
            Audit::write($actor, 'elder.reordered', 'family', '1', $entries->pluck('person_id')->all(), ['count' => count($ids)]);
        }, 3);

        return back()->with('success', 'Featured elder order saved.');
    }

    public function users(Request $r)
    {
        $q = $r->validate(['q' => ['nullable', 'string', 'max:100']])['q'] ?? '';
        $pattern = '%'.strtr($q, ['!' => '!!', '%' => '!%', '_' => '!_']).'%';
        $users = User::query()->when($q !== '', fn ($query) => $query->where(fn ($where) => $where
            ->whereRaw("name LIKE ? ESCAPE '!'", [$pattern])->orWhereRaw("email LIKE ? ESCAPE '!'", [$pattern])))
            ->orderBy('name')->orderBy('id')->paginate(24, ['id', 'name', 'email', 'role', 'is_active'])->withQueryString()
            ->through(fn ($u) => [...$u->only(['id', 'name', 'email', 'role']), 'isActive' => $u->is_active]);

        return Inertia::render('Admin/Users', ['users' => $users, 'filters' => ['q' => $q]]);
    }

    public function createUser(Request $r)
    {
        if (is_string($r->input('email'))) {
            $r->merge(['email' => Str::lower($r->input('email'))]);
        }
        $data = $r->validate([
            'name' => ['required', 'string', 'max:200'], 'email' => ['required', 'email', 'max:254', Rule::unique('users')],
            'role' => ['required', 'in:admin,editor,viewer'],
            'password' => ['required', 'string', new PasswordBytes, 'confirmed', Password::min(12)],
        ]);
        $actor = $r->user()->id;
        $hash = Hash::make($data['password']);
        DB::transaction(function () use ($data, $hash, $actor) {
            DB::table('family_settings')->where('id', 1)->lockForUpdate()->firstOrFail();
            People::actor($actor, 'family-admin');
            if (User::where('email', $data['email'])->exists()) {
                throw ValidationException::withMessages(['email' => 'An account already uses that email address.']);
            }
            $user = new User;
            $user->forceFill(['name' => $data['name'], 'email' => $data['email'], 'role' => $data['role'], 'is_active' => true, 'password' => $hash])->save();
            Audit::write($actor, 'account.created', 'user', (string) $user->id, [], ['role' => $user->role]);
        }, 3);

        return back()->with('success', 'Account created. No invitation was sent.');
    }

    public function updateUser(Request $r, int $user)
    {
        $data = $r->validate(['role' => ['required', 'in:admin,editor,viewer'], 'is_active' => ['required', 'boolean']]);
        $actor = $r->user()->id;
        DB::transaction(function () use ($data, $actor, $user) {
            DB::table('family_settings')->where('id', 1)->lockForUpdate()->firstOrFail();
            People::actor($actor, 'family-admin');
            $target = User::query()->lockForUpdate()->findOrFail($user);
            if ($target->is_active && $target->role === 'admin' && (! $data['is_active'] || $data['role'] !== 'admin')
                && ! User::where('is_active', true)->where('role', 'admin')->where('id', '<>', $user)->exists()) {
                throw ValidationException::withMessages(['role' => 'Keep at least one active administrator.']);
            }
            $target->forceFill(['role' => $data['role'], 'is_active' => (bool) $data['is_active']]);
            if (! $target->is_active) {
                $target->setRememberToken(Str::random(60));
                DB::table(config('auth.passwords.users.table'))->where('email', $target->email)->delete();
                if (config('session.driver') === 'database') {
                    DB::table(config('session.table', 'sessions'))->where('user_id', $target->id)->delete();
                }
            }
            $target->save();
            Audit::write($actor, 'account.updated', 'user', (string) $user, [], ['role' => $target->role, 'active' => $target->is_active]);
        }, 3);

        return back()->with('success', 'Account permissions saved.');
    }

    public static function auditQuery(): Builder
    {
        return DB::table('audit_events as e')->leftJoin('users as u', 'u.id', '=', 'e.actor_id')
            ->select(['e.id', 'e.event_type', 'e.target_type', 'e.target_id', 'e.change_summary', 'e.created_at', 'u.name as actor_name'])
            ->orderByDesc('e.created_at')->orderByDesc('e.id');
    }

    public static function eventSummary(object $event): array
    {
        return [
            'id' => $event->id, 'eventType' => $event->event_type, 'targetType' => $event->target_type,
            'targetId' => $event->target_id, 'actorName' => $event->actor_name,
            'summary' => json_decode($event->change_summary), 'createdAt' => str_replace(' ', 'T', $event->created_at).'Z',
        ];
    }

    public function activity(Request $r)
    {
        $type = $r->validate(['event_type' => ['nullable', 'string', 'max:60']])['event_type'] ?? '';

        return Inertia::render('Admin/Activity', [
            'events' => self::auditQuery()->when($type !== '', fn ($q) => $q->where('e.event_type', $type))
                ->paginate(30)->withQueryString()->through([self::class, 'eventSummary']),
            'filters' => ['event_type' => $type],
            'eventTypes' => DB::table('audit_events')->select('event_type')->distinct()->orderBy('event_type')->pluck('event_type'),
        ]);
    }

    public function settings()
    {
        return Inertia::render('Admin/Settings', [
            'settings' => DB::table('family_settings')->where('id', 1)->first(['display_name', 'description', 'display_timezone', 'default_tree_depth']),
            'maxDepth' => config('family.tree_max_depth'),
        ]);
    }

    public function updateSettings(Request $r)
    {
        $max = config('family.tree_max_depth');
        $settings = $r->validate([
            'display_name' => ['required', 'string', 'max:120'], 'description' => ['nullable', 'string', 'max:2000'],
            'display_timezone' => ['required', 'timezone'], 'default_tree_depth' => ['required', 'integer', "between:1,$max"],
        ]);
        $actor = $r->user()->id;
        DB::transaction(function () use ($settings, $actor) {
            DB::table('family_settings')->where('id', 1)->lockForUpdate()->firstOrFail();
            People::actor($actor, 'family-admin');
            DB::table('family_settings')->where('id', 1)->update([...$settings, 'updated_at' => now()]);
            Audit::write($actor, 'settings.updated', 'family', '1', [], ['fields' => array_keys($settings)]);
        }, 3);

        return back()->with('success', 'Family settings saved.');
    }
}
