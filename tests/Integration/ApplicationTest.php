<?php

/**
 * @package ThemePlate
 */

namespace Tests\Integration;

use PBWebDev\CardanoPress\Governance\Application;
use Tests\LoadDependencies;

/**
 * The profile is cached in a method static that outlives a test, so each test runs in its own process.
 */
class ApplicationTest extends \WP_UnitTestCase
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

    /**
     * A plugin may sign the user in once the profile has been read.
     *
     * @runInSeparateProcess
     * @preserveGlobalState disabled
     */
    public function test_user_profile_follows_a_later_sign_in(): void
    {
        $userId = self::factory()->user->create();
        $application = new Application(CP_GOVERNANCE_FILE);

        wp_set_current_user(0);
        $this->assertSame(0, $application->userProfile()->getData('ID'));

        wp_set_current_user($userId);
        $this->assertSame($userId, $application->userProfile()->getData('ID'));
        $this->assertSame($application->userProfile(), $application->userProfile());
    }

    /**
     * WordPress or another plugin may sign the user out once the profile has been read.
     *
     * @runInSeparateProcess
     * @preserveGlobalState disabled
     */
    public function test_user_profile_follows_a_later_sign_out(): void
    {
        $userId = self::factory()->user->create();
        $application = new Application(CP_GOVERNANCE_FILE);

        wp_set_current_user($userId);
        $this->assertSame($userId, $application->userProfile()->getData('ID'));

        wp_set_current_user(0);
        $this->assertSame(0, $application->userProfile()->getData('ID'));
    }
}
