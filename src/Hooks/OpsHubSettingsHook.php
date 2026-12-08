<?php

declare(strict_types=1);

namespace LibreNMS\Plugins\OpsHub\Hooks;

use App\Models\User;
use LibreNMS\Plugins\OpsHub\Services\AccessGuard;
use LibreNMS\Plugins\OpsHub\Services\SettingsStore;

final class OpsHubSettingsHook extends \App\Plugins\Hooks\SettingsHook
{
    public string $view = 'hooks.settings-panel';

    public function authorize(User $user): bool
    {
        return AccessGuard::isAdmin($user);
    }

    /** @return array<string, mixed> */
    public function data(array $settings = []): array
    {
        return [
            'settings' => SettingsStore::all(true),
            'embedded' => true,
        ];
    }
}
