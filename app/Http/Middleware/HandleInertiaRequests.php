<?php

namespace App\Http\Middleware;

use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Inertia\Inertia;
use Inertia\Middleware;

final class HandleInertiaRequests extends Middleware
{
    protected $rootView = 'app';

    public function share(Request $request): array
    {
        Inertia::encryptHistory();
        $user = $request->user();
        $family = $user ? DB::table('family_settings')->where('id', 1)->first(['display_name', 'description', 'display_timezone']) : null;

        return [
            ...parent::share($request),
            'auth' => ['user' => $user ? $user->only(['id', 'name', 'email', 'role']) : null],
            'capabilities' => ['canEdit' => $user?->can('family-edit') ?? false, 'canAdmin' => $user?->can('family-admin') ?? false],
            'flash' => ['success' => fn () => $request->session()->get('success')],
            'familyName' => $family?->display_name ?? 'Family Tree',
            'family' => $family === null ? null : ['displayName' => $family->display_name, 'description' => $family->description, 'displayTimezone' => $family->display_timezone],
        ];
    }
}
