<?php

namespace App\Actions;

use App\Models\AuditLog;
use App\Models\User;
use App\Support\Tenant;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Validator;
use Illuminate\Validation\Rules\Password;
use Laravel\Fortify\Contracts\ResetsUserPasswords;
use Laravel\Fortify\Contracts\UpdatesUserPasswords;

class PasswordActions implements ResetsUserPasswords, UpdatesUserPasswords
{
    private const RULES = ['required', 'string', 'confirmed'];

    public function reset(User $user, array $input): void
    {
        Validator::make($input, ['password' => [...self::RULES, Password::defaults()]])->validate();
        $this->store($user, $input['password'], 'password reset');
    }

    public function update(User $user, array $input): void
    {
        Validator::make($input, [
            'current_password' => ['required', 'string', 'current_password:web'],
            'password' => [...self::RULES, Password::defaults()],
        ])->validate();
        $this->store($user, $input['password'], 'password changed');
    }

    /** A new password signs the user out everywhere else. */
    private function store(User $user, string $password, string $action): void
    {
        $user->forceFill(['password' => $password])->saveQuietly();
        $current = request()->hasSession() ? request()->session()->getId() : null;
        if (config('session.driver') === 'database') {
            DB::table(config('session.table'))->where('user_id', $user->id)->where('id', '!=', $current)->delete();
        }
        app(Tenant::class)->set($user->company);
        AuditLog::record($action, $user);
    }
}
