<?php

namespace Tests\Feature;

use PHPUnit\Framework\TestCase;

/**
 * Built files carry a fingerprint of their content in their name, so a browser may keep them for a year. The deploy
 * places the rule beside them; every file there must have a fingerprint, or a change to it would not reach visitors.
 */
class BrowserKeepsBuildFilesTest extends TestCase
{
    private function root(): string
    {
        return dirname(__DIR__, 2);
    }

    public function test_the_deploy_places_the_rule_beside_the_built_files(): void
    {
        $this->assertStringContainsString('Header set Cache-Control "public, max-age=31536000, immutable"', (string) file_get_contents($this->root().'/tools/web/build-assets.htaccess'));
        $this->assertStringContainsString('cp tools/web/build-assets.htaccess public/build/assets/.htaccess', (string) file_get_contents($this->root().'/.github/workflows/deploy.yml'));
    }

    public function test_every_built_file_has_a_fingerprint(): void
    {
        $files = glob($this->root().'/public/build/assets/*') ?: [];

        $this->assertNotEmpty($files);
        foreach ($files as $file) {
            $this->assertMatchesRegularExpression('/-[A-Za-z0-9_-]{8}\.\w+$/', basename($file));
        }
    }
}
