<?php

namespace App\Console\Commands;

use App\Models\User;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Validator;

class CreateShowcaseOwner extends Command
{
    protected $signature = 'showcase:owner {--reset-password : Change the password for the existing owner}';

    protected $description = 'Create the single owner account or reset its password';

    public function handle(): int
    {
        $owner = User::query()->where('is_owner', true)->first();
        $reset = $this->option('reset-password');

        if ($owner && ! $reset) {
            $this->components->info('The owner account already exists. Run showcase:owner --reset-password to change its password.');

            return self::SUCCESS;
        }

        if (! $owner && $reset) {
            $this->components->error('Create the owner account before resetting its password.');

            return self::FAILURE;
        }

        $email = $owner?->email ?? strtolower(trim((string) $this->ask('Owner email')));
        $password = $this->secret('Password (at least 12 characters)');
        $validator = Validator::make([
            'email' => $email,
            'password' => $password,
            'password_confirmation' => $this->secret('Confirm password'),
        ], [
            'email' => ['required', 'email', 'max:255'],
            'password' => ['required', 'string', 'min:12', 'max:72', 'confirmed'],
        ]);

        if ($validator->fails()) {
            $this->components->error($validator->errors()->first());

            return self::FAILURE;
        }

        $saved = DB::transaction(function () use ($owner, $email, $password): bool {
            DB::table('showcase_settings')->where('id', 1)->lockForUpdate()->first();

            if ($owner) {
                $owner->forceFill(['password' => $password, 'remember_token' => null])->save();

                return true;
            }

            if (User::query()->where('is_owner', true)->orWhere('email', $email)->exists()) {
                return false;
            }

            (new User)->forceFill([
                'name' => 'William Galas',
                'email' => $email,
                'password' => $password,
                'is_owner' => true,
            ])->save();

            return true;
        });

        if (! $saved) {
            $this->components->error('An owner account exists or the email address is already in use.');

            return self::FAILURE;
        }

        $this->components->info('Owner access is ready at /admin.');

        return self::SUCCESS;
    }
}
