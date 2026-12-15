<?php // phpcs:ignore PSR1.Files.SideEffects.FoundWithSymbols

/**
 * Loads the plugin once cardanopress-governance.php has checked the PHP version.
 *
 * @package ThemePlate
 * @since   2.0.0
 */

// Accessed directly
if (! defined('ABSPATH')) {
    exit;
}

use PBWebDev\CardanoPress\Governance\Application;
use PBWebDev\CardanoPress\Governance\Installer;

// Load the main plugin class
require_once plugin_dir_path(CP_GOVERNANCE_FILE) . 'dependencies/vendor/autoload_packages.php';
// phpcs:ignore Generic.Files.LineLength.TooLong
require_once plugin_dir_path(CP_GOVERNANCE_FILE) . 'dependencies/vendor/woocommerce/action-scheduler/action-scheduler.php';

function cpGovernance(): Application
{
    static $application;

    if (null === $application) {
        $application = new Application(CP_GOVERNANCE_FILE);
    }

    return $application;
}

// Instantiate
cpGovernance()->setupHooks();
(new Installer(cpGovernance()))->setupHooks();
