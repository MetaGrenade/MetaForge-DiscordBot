<?php

namespace MetaForge\Discord\Services;

class DiscordStaffAccessService
{
    public function __construct(
        private readonly DiscordMemberLookupService $members,
    ) {}

    /**
     * @param  list<string>  $memberRoleIds  Discord role snowflakes on the guild member
     */
    public function canAccessSupportTools(string $discordUserId, array $memberRoleIds): bool
    {
        $staffRoleIds = $this->names('discord.support_staff_discord_role_ids');

        if ($staffRoleIds !== [] && array_intersect($staffRoleIds, $memberRoleIds) !== []) {
            return true;
        }

        $user = $this->members->findUserByDiscordId($discordUserId);
        if ($user === null) {
            return false;
        }

        $permissions = $this->names('discord.support_staff_permissions');

        // The app's own permission decides. Roles are only for a host that names no permission.
        if ($permissions !== []) {
            if (! method_exists($user, 'can')) {
                return false;
            }

            foreach ($permissions as $permission) {
                if ($user->can($permission)) {
                    return true;
                }
            }

            return false;
        }

        $roles = $this->names('discord.support_staff_spatie_roles');

        return $roles !== [] && method_exists($user, 'hasAnyRole') && $user->hasAnyRole($roles);
    }

    /**
     * @return list<string>
     */
    private function names(string $key): array
    {
        return array_values(array_filter(array_map(strval(...), (array) config($key, []))));
    }
}
