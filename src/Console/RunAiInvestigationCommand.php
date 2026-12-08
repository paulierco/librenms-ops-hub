<?php

declare(strict_types=1);

namespace LibreNMS\Plugins\OpsHub\Console;

use Illuminate\Console\Command;
use LibreNMS\Plugins\OpsHub\Services\AiInvestigationBridgeService;

/**
 * Detached background runner for read-only AI investigations.
 * Eliminates Cloudflare (100s) and nginx/PHP-FPM (60s) 504 Gateway Timeouts
 * when local LLMs + MCP tool calls take longer than an HTTP request window.
 */
final class RunAiInvestigationCommand extends Command
{
    protected $signature = 'ops-hub:ai-investigate {id : Database ID in ops_hub_ai_investigations}';

    protected $description = 'Execute a queued read-only AI investigation in the background';

    public function handle(AiInvestigationBridgeService $aiBridge): int
    {
        $id = (int) $this->argument('id');
        if ($id <= 0) {
            $this->error('Invalid investigation ID.');

            return self::FAILURE;
        }

        $res = $aiBridge->executeQueuedInvestigation($id);
        if ($res === null) {
            $this->error("Investigation #{$id} not found.");

            return self::FAILURE;
        }

        $this->info("Investigation {$res['investigation_ref']} finished with status: {$res['status']}.");

        return self::SUCCESS;
    }
}
