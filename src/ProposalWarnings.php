<?php

/**
 * @package ThemePlate
 */

namespace PBWebDev\CardanoPress\Governance;

use CardanoPress\Interfaces\HookInterface;

/** Warns on the proposal edit screen, in either editor, about values that will not work. It never blocks saving. */
class ProposalWarnings implements HookInterface
{
    public const ACTION = 'cp-governance_proposal_warnings';

    protected const FIRST_IDENTIFIER = 1;
    protected const LAST_IDENTIFIER = 9999;

    public function setupHooks(): void
    {
        add_action('wp_ajax_' . self::ACTION, [$this, 'sendWarnings']);
        add_action('admin_footer-post.php', [$this, 'printScript']);
        add_action('admin_footer-post-new.php', [$this, 'printScript']);
    }

    /**
     * Takes no nonce, since one would expire on a screen left open and silence the warnings: this only reads,
     * and only for a user who can edit the proposal.
     */
    public function sendWarnings(): void
    {
        $postId = (int) ($_POST['postId'] ?? 0);

        if ('proposal' !== get_post_type($postId) || ! current_user_can('edit_post', $postId)) {
            wp_send_json_error(null, 403);
        }

        $value = static function (string $key): string {
            return sanitize_text_field(wp_unslash($_POST[$key] ?? ''));
        };

        wp_send_json_success([
            'identifier' => self::identifierWarning($postId, $value('identifier')),
            'snapshot' => self::snapshotWarning($postId, $value('date'), $value('time')),
        ]);
    }

    public function printScript(): void
    {
        $screen = get_current_screen();

        if (null === $screen || 'proposal' !== $screen->post_type) {
            return;
        }

        $request = [
            'action' => self::ACTION,
            'postId' => get_the_ID(),
        ];
        // Not the field's default, which every stored proposal without an identifier would then read as its own
        $prefill = 'add' === $screen->action ? self::nextIdentifier() : null;

        ?>
        <script id="cp-governance-proposal-warnings-js">
            jQuery(function ($) {
                const request = <?php echo wp_json_encode($request, JSON_HEX_TAG); ?>;
                const prefill = <?php echo wp_json_encode($prefill); ?>;
                const $identifier = $('#themeplate_proposal_id');
                const $date = $('#themeplate_proposal_snapshot_date');
                const $time = $('#themeplate_proposal_snapshot_time');
                const $areas = {
                    identifier: $('<div role="status">').appendTo($identifier.closest('.field-input')),
                    snapshot: $('<div role="status">').appendTo($time.closest('.type-group').children('.field-input')),
                };
                let pending = null;
                let timer = 0;

                const show = (warnings) => $.each($areas, (field, $area) => {
                    const message = warnings[field] || '';

                    if (message === $area.text()) {
                        return;
                    }

                    $area.empty();

                    if (message) {
                        $('<div class="notice notice-warning inline">').append($('<p>').text(message)).appendTo($area);
                    }
                });

                const check = () => {
                    if (pending) {
                        pending.abort();
                    }

                    pending = $.post(ajaxurl, {
                        ...request,
                        identifier: $identifier.val(),
                        date: $date.val(),
                        time: $time.val(),
                    }).done((response) => show(response.data)).fail((xhr, status) => {
                        // An unanswered check says nothing about the values on screen now
                        if ('abort' !== status) {
                            show({});
                        }
                    });
                };

                if (prefill && '' === $identifier.val()) {
                    $identifier.val(prefill);
                }

                // Listens through jQuery, since the date picker announces a picked date only there
                $identifier.add($date).add($time).on('input change', () => {
                    clearTimeout(timer);
                    timer = setTimeout(check, 300);
                });
                check();

                // The block editor saves without a reload, and a save can settle a warning or schedule the snapshot
                const editor = window.wp?.data?.select('core/edit-post');

                if (editor?.isSavingMetaBoxes) {
                    let wasSaving = false;

                    wp.data.subscribe(() => {
                        const isSaving = editor.isSavingMetaBoxes();

                        if (wasSaving && !isSaving) {
                            check();
                        }

                        wasSaving = isSaving;
                    });
                }
            });
        </script>
        <?php
    }

    /** The warning about an identifier entered for a proposal, or an empty string when it will work. */
    public static function identifierWarning(int $postId, string $value): string
    {
        $identifier = is_numeric($value) ? (int) $value : 0;

        // Compared as floats, so a value the field accepts, such as 7.0, counts as the number it is saved as
        if (! self::inRange($identifier) || (float) $value !== (float) $identifier) {
            return __('Enter a whole number from 1 to 9999 as the identifier.', 'cardanopress-governance');
        }

        if (in_array($identifier, self::assignedIdentifiers($postId), true)) {
            return sprintf(
                /* translators: %d: proposal identifier */
                __('Identifier %d is already used by another proposal. Reusing it can count votes against the wrong proposal or prevent someone from voting again. Choose an unused number.', 'cardanopress-governance'), // phpcs:ignore Generic.Files.LineLength.TooLong
                $identifier
            );
        }

        $saved = (new Proposal($postId))->getID();

        if ($identifier !== $saved && in_array($identifier, self::votedIdentifiers(), true)) {
            return sprintf(
                /* translators: %d: proposal identifier */
                __('Identifier %d already has recorded votes. Choose an unused number.', 'cardanopress-governance'),
                $identifier
            );
        }

        return '';
    }

    /**
     * The warning about a snapshot time entered for a proposal, or an empty string when it will work
     * or no longer matters.
     */
    public static function snapshotWarning(int $postId, string $date, string $time): string
    {
        if (
            'archive' === get_post_status($postId) ||
            Snapshot::isScheduled($postId) ||
            Snapshot::wasScheduled($postId) ||
            Snapshot::wasTaken($postId)
        ) {
            return '';
        }

        $dueAt = '' === $date || '' === $time ? null : Snapshot::dueAt($date . ' ' . $time);

        if (null === $dueAt) {
            return __('Enter both a snapshot date and a time.', 'cardanopress-governance');
        }

        if (time() > $dueAt) {
            return __('This snapshot time has already passed. Choose a future time to schedule a snapshot. Without a snapshot, voting power can change as holdings change.', 'cardanopress-governance'); // phpcs:ignore Generic.Files.LineLength.TooLong
        }

        return '';
    }

    /** One more than the highest identifier in use, or null when no higher one is left. */
    public static function nextIdentifier(): ?int
    {
        $used = array_filter(
            array_merge(self::assignedIdentifiers(), self::votedIdentifiers()),
            [self::class, 'inRange']
        );
        $next = $used ? max($used) + 1 : self::FIRST_IDENTIFIER;

        return self::inRange($next) ? $next : null;
    }

    protected static function inRange(int $identifier): bool
    {
        return self::FIRST_IDENTIFIER <= $identifier && $identifier <= self::LAST_IDENTIFIER;
    }

    /**
     * Read straight from the database, since a query for posts leaves out trashed proposals and any status
     * that is not registered.
     *
     * @return int[]
     */
    protected static function assignedIdentifiers(int $exceptPostId = 0): array
    {
        global $wpdb;

        $sql = "SELECT meta.meta_value FROM $wpdb->postmeta meta
            INNER JOIN $wpdb->posts posts ON posts.ID = meta.post_id
            WHERE posts.post_type = 'proposal' AND meta.meta_key = 'proposal_id' AND posts.ID <> %d";

        return array_map('intval', $wpdb->get_col($wpdb->prepare($sql, $exceptPostId)));
    }

    /** @return int[] */
    protected static function votedIdentifiers(): array
    {
        global $wpdb;

        $prefix = 'cp_governance_';
        $sql = "SELECT DISTINCT meta_key FROM $wpdb->usermeta WHERE meta_key LIKE %s";
        $keys = $wpdb->get_col($wpdb->prepare($sql, $wpdb->esc_like($prefix) . '%'));

        // Other user meta may share the prefix
        $keys = preg_grep('/^' . $prefix . '\d+$/D', $keys) ?: [];

        return array_map(static function (string $key) use ($prefix): int {
            return (int) substr($key, strlen($prefix));
        }, array_values($keys));
    }
}
