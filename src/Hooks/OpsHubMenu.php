<?php

declare(strict_types=1);

namespace LibreNMS\Plugins\OpsHub\Hooks;

use App\Models\User;
use LibreNMS\Plugins\OpsHub\OpsHubServiceProvider;

final class OpsHubMenu extends \App\Plugins\Hooks\MenuEntryHook
{
    public string $view = 'hooks.menu';

    public function authorize(User $user): bool
    {
        return OpsHubServiceProvider::isEnabled() && auth()->user() !== null;
    }

    /** @return array<string, mixed> */
    public function data(): array
    {
        return [];
    }
}
