<?php

/**
 * @package ThemePlate
 * @since   0.1.0
 */

namespace PBWebDev\CardanoPress\Governance;

use CardanoPress\Foundation\AbstractInstaller;
use CardanoPress\Traits\HasSettingsLink;

class Installer extends AbstractInstaller
{
    use HasSettingsLink;

    public const DATA_PREFIX = 'cp_governance_';

    protected function initialize(): void
    {
        $this->setSettingsLinkUrl(admin_url('edit.php?post_type=proposal&page=' . Admin::OPTION_KEY));
    }

    public function setupHooks(): void
    {
        parent::setupHooks();

        add_action('admin_notices', [$this, 'noticeNeedingCorePlugin']);
        add_action('admin_notices', [$this, 'noticeNeedingAugmentTypes']);
        add_action('admin_notices', [$this, 'noticeNeedingGlobalPolicy']);
        add_action('admin_notices', [$this, 'noticeNeedingUpdatedCore']);
        add_filter('plugin_action_links_' . $this->pluginBaseName, [$this, 'mergeSettingsLink']);
    }

    public function noticeNeedingUpdatedCore(): void
    {
        $version = '1.13.0';

        if (
            ! $this->application->isReady() || version_compare(cardanoPress()->getData('Version'), $version, '>=')
        ) {
            return;
        }

        $plugin  = sprintf(
            '<a href="%1$s" target="_blank">%2$s</a>',
            'https://wordpress.org/plugins/cardanopress',
            __('core plugin', 'cardanopress-governance')
        );
        $message = sprintf(
            __('%1$s requires the %2$s version %3$s for the voting fee feature.', 'cardanopress-governance'),
            '<strong>' . $this->application->getData('Name') . '</strong>',
            $plugin,
            '<strong>' . $version . '</strong>'
        );

        ?>
        <div class="notice notice-info">
            <p><?php echo wp_kses($message, [
                'a' => [
                    'href' => [],
                    'target' => [],
                ],
                'strong' => [],
            ]); ?></p>
        </div>
        <?php
    }

    public function noticeNeedingGlobalPolicy(): void
    {
        if (! method_exists($this->application, 'option') || $this->application->option('global_policy')) {
            return;
        }

        $message = sprintf(
            '<strong>%1$s</strong> requires a fallback / global config for proposals. %2$s',
            $this->application->getData('Name'),
            $this->getSettingsLink(__('Please set here', 'cardanopress-governance'), '_blank')
        );

        ?>
        <div class="notice notice-info">
            <p><?php echo wp_kses($message, [
                'a' => [
                    'href' => [],
                    'target' => [],
                ],
                'strong' => [],
            ]); ?></p>
        </div>
        <?php
    }

    public function noticeNeedingAugmentTypes(): void
    {
        if (class_exists('AugmentTypes', false)) {
            return;
        }

        $plugin  = sprintf(
            '<a href="%1$s" target="_blank">Augment Types</a>',
            'https://wordpress.org/plugins/augment-types'
        );
        $message = sprintf(
            '<strong>%1$s</strong> requires the %2$s plugin for marking past proposals.',
            $this->application->getData('Name'),
            $plugin
        );

        ?>
        <div class="notice notice-info">
            <p><?php echo wp_kses($message, [
                'a' => [
                    'href' => [],
                    'target' => [],
                ],
                'strong' => [],
            ]); ?></p>
        </div>
        <?php
    }
}
