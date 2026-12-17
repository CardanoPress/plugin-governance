<?php

/**
 * @package ThemePlate
 */

namespace Tests\Integration;

use PBWebDev\CardanoPress\Governance\Application;
use Plugin_Upgrader;
use Tests\LoadDependencies;
use TGM_Plugin_Activation;
use Theme_Upgrader;
use WP_Ajax_Upgrader_Skin;
use WP_Error;
use WP_UnitTestCase;

/**
 * A plugin update whose new version needs a newer PHP is refused.
 */
class UpdatePhpRequirementTest extends WP_UnitTestCase
{
    use LoadDependencies;

    private const PLUGIN = 'sample-plugin/sample-plugin.php';

    public static function setUpBeforeClass(): void
    {
        parent::setUpBeforeClass();
        require_once ABSPATH . 'wp-admin/includes/class-wp-upgrader.php';
    }

    protected function setUp(): void
    {
        parent::setUp();
        $this->loadDependencies();

        if (! defined('CP_GOVERNANCE_FILE')) {
            define('CP_GOVERNANCE_FILE', dirname(__DIR__, 2) . '/cardanopress-governance.php');
        }

        (new Application(CP_GOVERNANCE_FILE))->setupHooks();
        // Stands in for the download, so an update that gets past the PHP check makes no request.
        add_filter('upgrader_pre_download', [$this, 'stopAtDownload'], 20);
        update_option('active_plugins', [self::PLUGIN]);
    }

    protected function tearDown(): void
    {
        delete_site_transient('update_plugins');
        parent::tearDown();
    }

    /**
     * @param false|mixed $reply
     * @return mixed
     */
    public function stopAtDownload($reply)
    {
        return false === $reply ? new WP_Error('download_reached', 'The download started.') : $reply;
    }

    public function test_update_needing_newer_php_is_refused_and_the_plugin_stays_active(): void
    {
        $this->pendingUpdate('99.0');

        $errors = $this->upgrade();

        $this->assertSame(['incompatible_php_required_version'], $errors->get_error_codes());
        $this->assertSame(
            'The PHP version on your server is ' . PHP_VERSION . ', however the new plugin version requires 99.0.',
            $errors->get_error_message()
        );
        $this->assertSame(0, did_filter('upgrader_pre_install'));
        $this->assertTrue(is_plugin_active(self::PLUGIN));
    }

    /**
     * @return array<string, array{?string}>
     */
    public function for_met_requirements(): array
    {
        return [
            'older PHP' => ['5.6'],
            'running PHP' => [PHP_VERSION],
            'empty' => [''],
            'absent' => [null],
        ];
    }

    /**
     * @dataProvider for_met_requirements
     */
    public function test_update_with_a_met_or_absent_requirement_goes_ahead(?string $requiresPhp): void
    {
        $this->pendingUpdate($requiresPhp);

        $this->assertSame(['download_reached'], $this->upgrade()->get_error_codes());
    }

    public function test_update_without_update_data_goes_ahead(): void
    {
        $upgrader = new Plugin_Upgrader(new WP_Ajax_Upgrader_Skin());

        $reply = apply_filters('upgrader_pre_download', false, 'package.zip', $upgrader, ['plugin' => self::PLUGIN]);

        $this->assertInstanceOf(WP_Error::class, $reply);
        $this->assertSame('download_reached', $reply->get_error_code());
    }

    public function test_an_earlier_reply_passes_through(): void
    {
        $this->pendingUpdate('99.0');
        $earlier = new WP_Error('incompatible_php_required_version', 'Refused by another guard.');
        $upgrader = new Plugin_Upgrader(new WP_Ajax_Upgrader_Skin());

        $reply = apply_filters('upgrader_pre_download', $earlier, 'package.zip', $upgrader, ['plugin' => self::PLUGIN]);

        $this->assertSame($earlier, $reply);
    }

    public function test_updates_other_than_plugins_go_ahead(): void
    {
        $this->pendingUpdate('99.0');
        $upgrader = new Theme_Upgrader(new WP_Ajax_Upgrader_Skin());

        $reply = apply_filters('upgrader_pre_download', false, 'package.zip', $upgrader, ['theme' => 'sample-theme']);

        $this->assertInstanceOf(WP_Error::class, $reply);
        $this->assertSame('download_reached', $reply->get_error_code());
    }

    /**
     * @return array<string, array{string, string, string[]}>
     */
    public function for_row_actions(): array
    {
        $both = ['update', 'activate'];

        return [
            'unmet' => ['tgmpa_plugin_action_links', '99.0', ['activate']],
            'met' => ['tgmpa_plugin_action_links', '5.6', $both],
            'network unmet' => ['tgmpa_network_admin_plugin_action_links', '99.0', ['activate']],
            'network met' => ['tgmpa_network_admin_plugin_action_links', '5.6', $both],
        ];
    }

    /**
     * @dataProvider for_row_actions
     * @param string[] $expected
     */
    public function test_install_plugins_row_offers_update_only_when_php_is_met(
        string $hook,
        string $requiresPhp,
        array $expected
    ): void {
        // TGMPA registers its plugins on admin screens only.
        do_action('tgmpa_register');
        $plugin = TGM_Plugin_Activation::get_instance()->plugins['cardanopress']['file_path'];
        $this->pendingUpdate($requiresPhp, $plugin);

        $links = apply_filters(
            $hook,
            [
                'update' => '<a href="#update">Update</a>',
                'activate' => '<a href="#activate">Activate</a>',
            ],
            'cardanopress',
            ['slug' => 'cardanopress'],
            'all'
        );

        $this->assertSame($expected, array_keys($links));
    }

    private function pendingUpdate(?string $requiresPhp, string $plugin = self::PLUGIN): void
    {
        $update = (object) [
            'plugin' => $plugin,
            'new_version' => '2.0.0',
            'package' => 'https://downloads.example.org/sample-plugin.2.0.0.zip',
        ];

        if (null !== $requiresPhp) {
            $update->requires_php = $requiresPhp;
        }

        $updates = new \stdClass();
        $updates->response = [$plugin => $update];

        set_site_transient('update_plugins', $updates);
    }

    /**
     * Runs WordPress's single-plugin update, the one the Install Plugins row link uses.
     */
    private function upgrade(): WP_Error
    {
        $skin = new WP_Ajax_Upgrader_Skin();
        $level = ob_get_level();

        (new Plugin_Upgrader($skin))->upgrade(self::PLUGIN);

        // On an error, the skin opens its header's buffer a second time and leaves it open.
        while (ob_get_level() > $level) {
            ob_end_clean();
        }

        return $skin->get_errors();
    }
}
