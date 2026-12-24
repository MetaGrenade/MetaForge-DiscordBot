<?php

namespace MetaForge\Discord\Http\Controllers\Admin;

use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Routing\Controller;
use Illuminate\Validation\Rule;
use Illuminate\Validation\Rules\NotIn;
use Illuminate\Validation\Rules\Unique;
use MetaForge\Discord\Models\DiscordRoleMapping;
use MetaForge\Discord\Support\DiscordGuildResolver;
use MetaForge\Discord\Support\DiscordSnowflake;

class RoleMappingController extends Controller
{
    public function index(): JsonResponse
    {
        $mappings = DiscordRoleMapping::query()
            ->orderBy('spatie_role_name')
            ->get();

        return response()->json(['data' => $mappings]);
    }

    public function store(Request $request): JsonResponse
    {
        $data = $request->validate([
            'spatie_role_name' => ['required', 'string', 'max:191', $this->unused('spatie_role_name')],
            'discord_role_id' => ['required', 'string', DiscordSnowflake::RULE, $this->notEveryone(), $this->unused('discord_role_id')],
            'sync_to_discord' => ['sometimes', 'boolean'],
            'sync_from_discord' => ['sometimes', 'boolean'],
        ]);

        $mapping = DiscordRoleMapping::query()->create([
            'spatie_role_name' => $data['spatie_role_name'],
            'discord_role_id' => $data['discord_role_id'],
            'sync_to_discord' => $data['sync_to_discord'] ?? true,
            'sync_from_discord' => $data['sync_from_discord'] ?? false,
        ]);

        return response()->json(['data' => $mapping], 201);
    }

    public function update(Request $request, DiscordRoleMapping $roleMapping): JsonResponse
    {
        $data = $request->validate([
            'spatie_role_name' => ['sometimes', 'string', 'max:191', $this->unused('spatie_role_name', $roleMapping)],
            'discord_role_id' => [
                'sometimes', 'string', DiscordSnowflake::RULE, $this->notEveryone(), $this->unused('discord_role_id', $roleMapping),
            ],
            'sync_to_discord' => ['sometimes', 'boolean'],
            'sync_from_discord' => ['sometimes', 'boolean'],
        ]);

        $roleMapping->fill($data)->save();

        return response()->json(['data' => $roleMapping->fresh()]);
    }

    public function destroy(DiscordRoleMapping $roleMapping): JsonResponse
    {
        $roleMapping->delete();

        return response()->json(null, 204);
    }

    private function unused(string $column, ?DiscordRoleMapping $except = null): Unique
    {
        $rule = Rule::unique(DiscordRoleMapping::class, $column);

        return $except === null ? $rule : $rule->ignore($except);
    }

    /**
     * A guild's own id is also the id of its @everyone role. Synced from Discord, that would give the site role to every linked member.
     */
    private function notEveryone(): NotIn
    {
        return Rule::notIn(array_filter([app(DiscordGuildResolver::class)->primaryGuildId()]));
    }
}
