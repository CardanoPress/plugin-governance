<?php

/**
 * @package ThemePlate
 */

namespace Tests\Integration;

use PBWebDev\CardanoPress\Governance\Application;
use PBWebDev\CardanoPress\Governance\ProposalCPT;
use PBWebDev\CardanoPress\Governance\Templates;
use Tests\LoadDependencies;
use WP_UnitTestCase;

class TemplatesTest extends WP_UnitTestCase
{
    use LoadDependencies;

    public const THEME_TEMPLATE = '/themes/active/index.php';

    protected Templates $templates;

    protected function setUp(): void
    {
        parent::setUp();
        $this->loadDependencies();

        if (! defined('CP_GOVERNANCE_FILE')) {
            define('CP_GOVERNANCE_FILE', dirname(__DIR__, 2) . '/cardanopress-governance.php');
        }

        (new ProposalCPT(null))->register();

        $this->templates = new Templates(dirname(__DIR__, 2) . '/templates');
    }

    /** @return array<string, array{0: string, 1: string}> */
    public function for_proposal_pages(): array
    {
        return [
            'single proposal' => ['single', 'single-proposal.php'],
            'proposal archive' => ['archive', 'archive-proposal.php'],
        ];
    }

    protected function visit(string $page): void
    {
        if ('single' === $page) {
            $postId = self::factory()->post->create([
                'post_type' => 'proposal',
                'post_status' => 'publish',
            ]);

            $this->go_to((string) get_permalink($postId));
        } else {
            $this->go_to((string) get_post_type_archive_link('proposal'));
        }
    }

    /** @dataProvider for_proposal_pages */
    public function test_keeps_the_theme_template_while_core_is_not_running(string $page): void
    {
        $application = new Application(CP_GOVERNANCE_FILE);
        $this->assertFalse($application->isReady());

        $this->visit($page);

        $this->assertSame(self::THEME_TEMPLATE, $this->templates->loadCustomTemplate(self::THEME_TEMPLATE));
    }

    /** @dataProvider for_proposal_pages */
    public function test_loads_the_plugin_template_while_core_is_running(string $page, string $file): void
    {
        new class (CP_GOVERNANCE_FILE) extends Application {
            public function isReady(): bool
            {
                return true;
            }
        };

        $this->visit($page);

        $this->assertSame(
            dirname(__DIR__, 2) . '/templates/' . $file,
            $this->templates->loadCustomTemplate(self::THEME_TEMPLATE)
        );
    }
}
