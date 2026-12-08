<?php

declare(strict_types=1);

namespace LibreNMS\Plugins\OpsHub\Tests;

use LibreNMS\Plugins\OpsHub\Services\AiInvestigationBridgeService;
use PHPUnit\Framework\TestCase;

final class AiInvestigationBridgeServiceTest extends TestCase
{
    public function testParsesAllNineStructuredSectionsAndSanitizesWriteCommands(): void
    {
        $rawReply = <<<'MD'
Here is the structured investigation result:

```json
{
  "confirmed_facts": [
    "Access-03 went unreachable at 09:05 UTC.",
    "Semaphore pushed VLAN template at 09:02 UTC."
  ],
  "possible_root_causes": [
    {"cause": "Misconfigured trunk VLAN pruning on Access-03 uplink", "likelihood": "high", "explanation": "Occurred 3 minutes after VLAN deployment and immediately after STP TCN."}
  ],
  "supporting_evidence": [
    {"source": "Semaphore", "detail": "VLAN configuration deployment completed at 09:02 UTC"},
    {"source": "Graylog", "detail": "STP topology change logged at 09:04 UTC"}
  ],
  "contradictory_evidence": [
    "Core-01 and Core-02 optical RX and PSU sensors remain nominal."
  ],
  "missing_information": [
    "Post-change running configuration diff from Access-03 console."
  ],
  "recommended_diagnostic_commands": [
    "show spanning-tree detail",
    "show interfaces trunk",
    "configure terminal",
    "shutdown",
    "reload"
  ],
  "suggested_resolution": [
    "Review VLAN trunk diff in Oxidized and roll back via approved Semaphore playbook."
  ],
  "confidence": {
    "level": "high",
    "pct": 84,
    "rationale": "Strong temporal alignment across Semaphore, Oxidized, and Graylog STP events."
  },
  "previous_similar_incidents": [
    {"incident_id": "INC-000012", "title": "Arad trunk VLAN mismatch", "similarity": "Same site & deployment pattern"}
  ]
}
```
MD;

        $context = [
            'site_name' => 'Arad',
            'confirmed_symptom' => '12 devices unreachable',
            'device_hostnames' => ['access-03', 'access-04'],
            'previous_similar_incidents' => [
                ['incident_id' => 'INC-000007', 'title' => 'Arad STP loop', 'occurred_at' => '2026-11-15', 'similarity' => 'Same site', 'resolution' => 'Resolved'],
            ],
        ];

        $report = AiInvestigationBridgeService::parseStructuredInvestigation($rawReply, $context, [
            ['tool' => 'nautobot_device_get'],
            ['tool' => 'graylog_search'],
        ]);

        // Governance must enforce read-only mode
        self::assertSame('read_only', $report['governance']['access_mode']);
        self::assertStringContainsString('Semaphore', $report['governance']['execution_policy']);

        // All 9 mandatory sections populated cleanly
        self::assertCount(2, $report['confirmed_facts']);
        self::assertCount(1, $report['possible_root_causes']);
        self::assertSame('high', $report['possible_root_causes'][0]['likelihood']);
        self::assertCount(2, $report['supporting_evidence']);
        self::assertCount(1, $report['contradictory_evidence']);
        self::assertCount(1, $report['missing_information']);

        // Config-mutating commands MUST be stripped from recommended diagnostic commands
        self::assertSame(['show spanning-tree detail', 'show interfaces trunk'], $report['recommended_diagnostic_commands']);

        self::assertCount(1, $report['suggested_resolution']);
        self::assertSame('high', $report['confidence']['level']);
        self::assertSame(84, $report['confidence']['pct']);

        // Historical Ops Hub incident + AI match merged cleanly
        self::assertCount(2, $report['previous_similar_incidents']);
        self::assertSame('INC-000007', $report['previous_similar_incidents'][0]['incident_id']);
        self::assertSame('INC-000012', $report['previous_similar_incidents'][1]['incident_id']);
    }

    public function testReadOnlyPromptIncludesGovernanceAndAllNineSchemaKeys(): void
    {
        $prompt = AiInvestigationBridgeService::buildReadOnlyPrompt([
            'site_name' => 'Bocsig',
            'title' => 'Core LAG degraded',
            'confirmed_symptom' => '1 of 2 members down on LAG 10',
            'device_hostnames' => ['core-01', 'access-01'],
        ]);

        self::assertStringContainsString('STRICT READ-ONLY', $prompt);
        self::assertStringContainsString('Semaphore', $prompt);
        foreach ([
            'confirmed_facts',
            'possible_root_causes',
            'supporting_evidence',
            'contradictory_evidence',
            'missing_information',
            'recommended_diagnostic_commands',
            'suggested_resolution',
            'confidence',
            'previous_similar_incidents',
        ] as $key) {
            self::assertStringContainsString('"'.$key.'"', $prompt);
        }
    }

    public function testSanitizeReadOnlyCommandsBlocksAllWritePatterns(): void
    {
        $safe = AiInvestigationBridgeService::sanitizeReadOnlyCommands([
            'show interfaces status',
            'show lldp neighbors detail',
            'conf t',
            'write memory',
            'no shutdown',
            'copy running-config startup-config',
            'ansible-playbook fix.yml',
            'show log last 50',
        ]);

        self::assertSame([
            'show interfaces status',
            'show lldp neighbors detail',
            'show log last 50',
        ], $safe);
    }
}
