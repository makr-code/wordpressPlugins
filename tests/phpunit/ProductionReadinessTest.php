<?php

use PHPUnit\Framework\TestCase;

final class ProductionReadinessTest extends TestCase
{
    public function testExternalProductionGatesRemainOperatorOwned(): void
    {
        $root = dirname(__DIR__, 2);
        $documentation = file_get_contents($root . '/docs/PRODUCTION_READINESS.md');
        $preflight = file_get_contents($root . '/scripts/production-preflight.php');

        self::assertIsString($documentation);
        self::assertIsString($preflight);
        self::assertStringContainsString('als **Draft**', $documentation);
        self::assertStringContainsString('Betriebsverantwortung', $documentation);
        self::assertStringContainsString('Support und Order bleiben getrennte Plugins', $documentation);
        self::assertStringContainsString('GitHub Bridge ist ausschließlich die gemeinsame Infrastruktur', $documentation);

        $attestations = array(
            'THEMISDB_PRODUCTION_MAIL_VERIFIED',
            'THEMISDB_PRODUCTION_RESTORE_VERIFIED',
            'THEMISDB_PRODUCTION_E2E_VERIFIED',
            'THEMISDB_PRODUCTION_GITHUB_ROUNDTRIP_VERIFIED',
            'THEMISDB_PRODUCTION_RELEASE_APPROVED',
        );
        foreach ($attestations as $attestation) {
            self::assertStringContainsString($attestation, $documentation);
            self::assertStringContainsString($attestation, $preflight);
            self::assertDoesNotMatchRegularExpression(
                '/' . preg_quote($attestation, '/') . '\s*=\s*1/',
                $documentation
            );
        }
    }
}
