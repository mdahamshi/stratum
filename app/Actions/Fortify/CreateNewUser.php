<?php

namespace App\Actions\Fortify;

use App\Concerns\PasswordValidationRules;
use App\Concerns\ProfileValidationRules;
use App\Models\User;
use App\Models\UserSshKey;
use App\Services\SshKeyGenerator;
use Illuminate\Support\Facades\Validator;
use Laravel\Fortify\Contracts\CreatesNewUsers;

class CreateNewUser implements CreatesNewUsers
{
    use PasswordValidationRules, ProfileValidationRules;

    public function __construct(
        protected SshKeyGenerator $keyGenerator,
    ) {}

    /**
     * Validate and create a newly registered user.
     *
     * @param  array<string, string>  $input
     */
    public function create(array $input): User
    {
        Validator::make($input, [
            ...$this->profileRules(),
            'password' => $this->passwordRules(),
        ])->validate();

        $user = User::create([
            'name' => $input['name'],
            'email' => $input['email'],
            'password' => $input['password'],
        ]);

        $this->generateDefaultKey($user);

        return $user;
    }

    /**
     * Give every new user a `default` keypair so the Add Server form can
     * auto-select it without asking. Regenerating/revoking the default later is
     * handled from the SSH Keys management surface.
     */
    protected function generateDefaultKey(User $user): void
    {
        $generated = $this->keyGenerator->generate();

        UserSshKey::create([
            'user_id' => $user->id,
            'label' => 'default',
            'public_key' => $generated['public_key'],
            'private_key' => $generated['private_key'],
            'key_fingerprint' => $generated['key_fingerprint'],
            'is_active' => true,
        ]);
    }
}
