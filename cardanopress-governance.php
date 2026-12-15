<?php // phpcs:ignore PSR1.Files.SideEffects.FoundWithSymbols

/**
 * Plugin Name: CardanoPress - Governance
 * Plugin URI:  https://github.com/CardanoPress/plugin-governance
 * Author:      CardanoPress
 * Author URI:  https://cardanopress.io
 * Description: A CardanoPress extension for governance
 * Version:     1.11.5
 * License:     GPL-2.0-only
 * License URI: https://www.gnu.org/licenses/gpl-2.0.html
 *
 * Text Domain: cardanopress-governance
 *
 * Requires at least: 5.9
 * Requires PHP:      8.2
 *
 * Requires Plugins: cardanopress
 *
 * @package ThemePlate
 * @since   0.1.0
 */

// Accessed directly
if (! defined('ABSPATH')) {
    exit;
}

/* ==================================================
Global constants
================================================== */

if (! defined('CP_GOVERNANCE_FILE')) {
    define('CP_GOVERNANCE_FILE', __FILE__);
}

/*
 * The bundled framework needs PHP 8.2. Below it nothing else loads: a function declared at the top level
 * of this file would exist even after an early return.
 */
// @phpstan-ignore if.alwaysFalse (PHPStan analyses for PHP 8.2 and up, the versions this check lets through)
if (version_compare(PHP_VERSION, '8.2', '<')) {
    function cpGovernanceRequiresPhp(): void
    {
        if (! current_user_can(is_network_admin() ? 'manage_network_plugins' : 'activate_plugins')) {
            return;
        }

        printf(
            '<div class="notice notice-error"><p>%s</p></div>',
            esc_html(
                sprintf(
                    /* translators: 1: required PHP version, 2: current PHP version, 3: last version for older PHP */
                    __('CardanoPress - Governance 2.0 needs PHP %1$s or higher, and this site runs PHP %2$s. Governance stays inactive until PHP is updated, or reinstall Governance %3$s.', 'cardanopress-governance'), // phpcs:ignore Generic.Files.LineLength.TooLong
                    '8.2',
                    PHP_VERSION,
                    '1.11.5'
                )
            )
        );
    }

    /*
     * Another plugin's Action Scheduler would otherwise run a due snapshot with no callback and mark it
     * failed, and a failed snapshot is never taken again; this puts it back an hour later instead.
     */
    function cpGovernanceSnapshotWaits(int $proposalPostId, int $userId = 0): void
    {
        $hook = 'cp_governance_snapshot_wallet';
        $args = compact('proposalPostId', 'userId');

        if (0 === $userId) {
            $hook .= 's';
            $args = compact('proposalPostId');
        }

        as_schedule_single_action(time() + HOUR_IN_SECONDS, $hook, $args, 'cardanopress-governance');
    }

    add_action('admin_notices', 'cpGovernanceRequiresPhp');
    add_action('network_admin_notices', 'cpGovernanceRequiresPhp');
    add_action('cp_governance_snapshot_wallets', 'cpGovernanceSnapshotWaits');
    add_action('cp_governance_snapshot_wallet', 'cpGovernanceSnapshotWaits', 10, 2);

    return;
}

require_once __DIR__ . '/bootstrap.php';
