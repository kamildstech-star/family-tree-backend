<?php

namespace App\Console\Commands;

use App\Family\Audit;
use App\Models\User;
use App\Rules\PasswordBytes;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Validator;
use Illuminate\Support\Str;

final class FamilyAdmin extends Command
{
    protected $signature = 'family:admin {--name=} {--email=} {--password-stdin : Read one password from standard input for an isolated automation}';

    protected $description = 'Create the first active family administrator from a private terminal';

    public function handle(): int
    {
        $name = $this->option('name') ?? $this->ask('Full name');
        $email = Str::lower((string) ($this->option('email') ?? $this->ask('Email')));
        $pass = $this->option('password-stdin') ? rtrim((string) fgets(STDIN), "\r\n") : $this->secret('Password (at least 12 characters)');
        if (! $this->option('password-stdin') && $pass !== $this->secret('Confirm password')) {
            $this->error('Passwords do not match.');

            return self::FAILURE;
        }
        $valid = Validator::make(compact('name', 'email', 'pass'), [
            'name' => ['required', 'string', 'max:200'], 'email' => ['required', 'email', 'max:254'],
            'pass' => ['required', 'string', 'min:12', new PasswordBytes],
        ]);
        if ($valid->fails()) {
            foreach ($valid->errors()->all() as $message) {
                $this->error($message);
            }

            return self::FAILURE;
        }
        $hash = Hash::make($pass);
        $created = DB::transaction(function () use ($name, $email, $hash) {
            DB::table('family_settings')->where('id', 1)->lockForUpdate()->firstOrFail();
            if (User::where('is_active', true)->where('role', 'admin')->exists() || User::where('email', $email)->exists()) {
                return false;
            }
            $user = new User;
            $user->forceFill(['name' => $name, 'email' => $email, 'password' => $hash, 'role' => 'admin', 'is_active' => true])->save();
            Audit::write($user->id, 'account.bootstrapped', 'user', (string) $user->id, [], ['role' => 'admin']);

            return true;
        });
        $created ? $this->info('First administrator created.') : $this->error('An active administrator or an account with that email already exists. No account was changed.');

        return $created ? self::SUCCESS : self::FAILURE;
    }
}
