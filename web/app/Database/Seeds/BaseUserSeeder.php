<?php

namespace App\Database\Seeds;

use App\Models\UserModel;
use CodeIgniter\Database\Seeder;
use CodeIgniter\Shield\Models\UserIdentityModel;

/**
 * Shared logic for seeding Shield users with a given group.
 *
 * Override the protected properties in a concrete seeder to define the
 * group, environment variable names, and fallback credentials.
 */
abstract class BaseUserSeeder extends Seeder
{
    protected string $group           = 'user';
    protected string $emailEnv        = 'ADMIN_EMAIL';
    protected string $passwordEnv     = 'ADMIN_PASSWORD';
    protected string $usernameEnv     = 'ADMIN_USERNAME';
    protected string $emailDefault    = '';
    protected string $passwordDefault = '';
    protected string $usernameDefault = '';

    public function run(): void
    {
        $username = (string) env($this->usernameEnv, $this->usernameDefault);
        $email    = (string) env($this->emailEnv, $this->emailDefault);
        $password = (string) env($this->passwordEnv, $this->passwordDefault);
        $forcePasswordReset = filter_var(
            env('SEED_FORCE_PASSWORD_RESET', getenv('SEED_FORCE_PASSWORD_RESET') ?: false),
            FILTER_VALIDATE_BOOLEAN
        );

        if ($username === '' || $email === '' || $password === '') {
            echo "  Skipping group '{$this->group}': required credential env var(s) not set.\n";

            return;
        }

        /** @var UserModel $users */
        $users = model(UserModel::class);

        // If the username already exists, ensure group/activation without overwriting password
        // unless SEED_FORCE_PASSWORD_RESET=true is explicitly set.
        $existing = $users->where('username', $username)->first();
        if ($existing !== null) {
            $existing->addGroup($this->group);
            $existing->activate();

            if ($forcePasswordReset) {
                $existing->email    = $email;
                $existing->password = $password;
                $users->skipValidation(true)->save($existing);

                $identityModel = model(UserIdentityModel::class);
                $identity      = $identityModel
                    ->where('user_id', $existing->id)
                    ->where('type', 'email_password')
                    ->first();

                if ($identity !== null) {
                    $identity->secret  = $email;
                    $identity->secret2 = service('passwords')->hash($password);
                    $identityModel->save($identity);
                } else {
                    $identityModel->insert([
                        'user_id' => $existing->id,
                        'type'    => 'email_password',
                        'secret'  => $email,
                        'secret2' => service('passwords')->hash($password),
                    ]);
                }
                echo "  User '{$username}' already exists — password reset (SEED_FORCE_PASSWORD_RESET=true) and group '{$this->group}' ensured.\n";
            } else {
                echo "  User '{$username}' already exists — group '{$this->group}' ensured (existing password preserved).\n";
            }

            return;
        }

        // If the email is already registered, ensure group/activation without overwriting password.
        $identityModel = model(UserIdentityModel::class);
        $identity      = $identityModel
            ->where('type', 'email_password')
            ->where('secret', $email)
            ->first();
        if ($identity !== null && !empty($identity->user_id)) {
            $emailUser = $users->findById($identity->user_id);
            if ($emailUser !== null) {
                $emailUser->addGroup($this->group);
                $emailUser->activate();
                if ($forcePasswordReset) {
                    $emailUser->password = $password;
                    $users->skipValidation(true)->save($emailUser);

                    $identity->secret2 = service('passwords')->hash($password);
                    $identityModel->save($identity);
                    echo "  User with email '{$email}' already exists — password reset (SEED_FORCE_PASSWORD_RESET=true) and group '{$this->group}' ensured.\n";
                } else {
                    echo "  User with email '{$email}' already exists — group '{$this->group}' ensured (existing password preserved).\n";
                }

                return;
            }
        }

        $user = $users->createNewUser([
            'username' => $username,
            'email'    => $email,
            'password' => $password,
            'active'   => true,
        ]);

        $users->save($user);

        // Re-fetch so the entity carries the generated ID.
        $user = $users->findById($users->getInsertID());

        $user->addGroup($this->group);
        $user->activate();

        echo "  User '{$username}' created with group '{$this->group}'.\n";
    }
}
