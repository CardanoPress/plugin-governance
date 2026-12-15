<?php

/**
 * @package ThemePlate
 */

namespace Tests\Integration;

use PBWebDev\CardanoPress\Governance\Application;
use PBWebDev\CardanoPress\Governance\Installer;
use Tests\LoadDependencies;
use WP_UnitTestCase;

class InstallerTest extends WP_UnitTestCase
{
    use LoadDependencies;

    protected function setUp(): void
    {
        parent::setUp();
        $this->loadDependencies();

        if (! defined('CP_GOVERNANCE_FILE')) {
            define('CP_GOVERNANCE_FILE', dirname(__DIR__, 2) . '/cardanopress-governance.php');
        }
    }

    /** An installer beside a running core plugin of the given version. */
    protected function installerWithCore(string $version): Installer
    {
        $GLOBALS['cardanoPressVersion'] = $version;

        require_once dirname(__DIR__) . '/Fixtures/core-stand-in.php';

        $application = new class (CP_GOVERNANCE_FILE) extends Application {
            public function isReady(): bool
            {
                return true;
            }
        };

        return new Installer($application);
    }

    protected function coreNotice(Installer $installer): string
    {
        ob_start();
        $installer->noticeNeedingUpdatedCore();

        return (string) ob_get_clean();
    }

    /** @return array<string, string[]> */
    public function for_older_core(): array
    {
        return [
            'the oldest supported core' => ['1.36.5'],
            'the last core before 2.0' => ['1.36.9'],
        ];
    }

    /**
     * @dataProvider for_older_core
     * @runInSeparateProcess
     * @preserveGlobalState disabled
     */
    public function test_core_notice_asks_for_core_2_0_on_every_admin_page(string $version): void
    {
        $installer = $this->installerWithCore($version);
        $installer->setupHooks();

        $this->assertSame(10, has_action('admin_notices', [$installer, 'noticeNeedingUpdatedCore']));

        $notice = $this->coreNotice($installer);

        $this->assertStringContainsString('notice-warning', $notice);
        $this->assertStringContainsString('version <strong>2.0.0</strong> or higher', $notice);
        $this->assertStringContainsString('choose a Chain Provider', $notice);
        $this->assertStringNotContainsString('is-dismissible', $notice);
    }

    /** @return array<string, string[]> */
    public function for_current_core(): array
    {
        return [
            'core 2.0.0' => ['2.0.0'],
            'a later core' => ['2.1.0'],
        ];
    }

    /**
     * @dataProvider for_current_core
     * @runInSeparateProcess
     * @preserveGlobalState disabled
     */
    public function test_core_notice_is_hidden_from_core_2_0(string $version): void
    {
        $this->assertSame('', $this->coreNotice($this->installerWithCore($version)));
    }

    public function test_core_notice_is_hidden_while_core_is_not_running(): void
    {
        $application = new Application(CP_GOVERNANCE_FILE);
        $this->assertFalse($application->isReady());

        $this->assertSame('', $this->coreNotice(new Installer($application)));
    }
}
