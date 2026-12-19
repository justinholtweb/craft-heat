<?php

declare(strict_types=1);

namespace JustinHoltWeb\Heat\Tests\Support;

use CraftCms\Cms\Edition;
use CraftCms\Cms\Support\Facades\Elements;
use CraftCms\Cms\Support\Facades\UserGroups;
use CraftCms\Cms\Support\Facades\UserPermissions;
use CraftCms\Cms\User\Elements\User;

trait CreatesUsers
{
    protected function admin(): User
    {
        $user = User::find()->admin()->one();
        expect($user)->toBeInstanceOf(User::class);

        return $user;
    }

    /**
     * An active, non-admin user with exactly these permissions (plus `accessCp`).
     *
     * @param  list<string>  $permissions
     */
    protected function userWith(array $permissions, string $username = 'editor'): User
    {
        $user = new User(['username' => $username, 'email' => $username.'@example.com', 'active' => true]);
        expect(Elements::saveElement($user))->toBeTrue();

        $permissions = ['accessCp', ...$permissions];

        // On Team every non-admin shares the Team group's permissions; per-user ones are Pro.
        if (Edition::get() === Edition::Team) {
            UserPermissions::saveGroupPermissions(UserGroups::getTeamGroup()->id, $permissions);
        } else {
            UserPermissions::saveUserPermissions($user->id, $permissions);
        }

        return User::find()->id($user->id)->status(null)->one();
    }
}
