<?php

/**
 * @package ThemePlate
 */

namespace Tests\Integration;

use ActionScheduler;
use ActionScheduler_LoggerSchema;
use ActionScheduler_QueueCleaner;
use ActionScheduler_Store;
use ActionScheduler_StoreSchema;
use PBWebDev\CardanoPress\Governance\Application;
use PBWebDev\CardanoPress\Governance\Calculator;
use PBWebDev\CardanoPress\Governance\Profile;
use PBWebDev\CardanoPress\Governance\Proposal;
use PBWebDev\CardanoPress\Governance\ProposalFields;
use PBWebDev\CardanoPress\Governance\ProposalWarnings;
use PBWebDev\CardanoPress\Governance\Snapshot;
use Tests\LoadDependencies;
use WP_UnitTestCase;

class SnapshotTest extends WP_UnitTestCase
{
    use LoadDependencies;

    protected const POLICY = 'policy1';
    // phpcs:ignore Generic.Files.LineLength.TooLong
    protected const PAST = 'This snapshot time has already passed. Choose a future time to schedule a snapshot. Without a snapshot, voting power can change as holdings change.';
    protected const INCOMPLETE = 'Enter both a snapshot date and a time.';

    protected function setUp(): void
    {
        parent::setUp();
        $this->loadDependencies();

        require_once getcwd() . '/dependencies/vendor/woocommerce/action-scheduler/action-scheduler.php';

        // An earlier test case may have created the queue tables as temporary ones that are gone by now
        (new ActionScheduler_StoreSchema())->register_tables(true);
        (new ActionScheduler_LoggerSchema())->register_tables(true);

        if (! defined('CP_GOVERNANCE_FILE')) {
            define('CP_GOVERNANCE_FILE', dirname(__DIR__, 2) . '/cardanopress-governance.php');
        }
    }

    /** Boots the plugin as its main file does, with core not running. */
    protected function bootWithoutCore(): void
    {
        $application = new Application(CP_GOVERNANCE_FILE);
        $this->assertFalse($application->isReady());

        $application->setupHooks();
    }

    /** Boots the plugin as its main file does, with a stand-in for an active core that then loads. */
    protected function bootWithCore(): void
    {
        $application = new class (CP_GOVERNANCE_FILE) extends Application {
            public function isReady(): bool
            {
                return true;
            }
        };

        $application->setupHooks();
        do_action('cardanopress_loaded');
    }

    /** Drops the hooks an earlier boot registered, as a new request starts without them. */
    protected function startNewRequest(): void
    {
        remove_all_actions(Snapshot::HOOK . 'wallets');
        remove_all_actions(Snapshot::HOOK . 'wallet');
        remove_all_actions('cardanopress_loaded');
    }

    protected function createProposal(string $status = 'publish'): int
    {
        return self::factory()->post->create([
            'post_type' => 'proposal',
            'post_status' => $status,
        ]);
    }

    protected function createConnectedUser(): int
    {
        $userId = self::factory()->user->create();
        $user = get_user_by('id', $userId);
        $this->assertInstanceOf(\WP_User::class, $user);

        $profile = new Profile($user);
        $profile->saveNetwork('mainnet');
        $profile->saveWallet('addr1wallet' . $userId);
        $profile->saveStake('stake1user' . $userId);

        return $userId;
    }

    protected function runAction(int $actionId): void
    {
        ActionScheduler::runner()->process_action($actionId);
    }

    protected function statusOf(int $actionId): string
    {
        return ActionScheduler::store()->get_status($actionId);
    }

    /**
     * @param array<string, int> $args
     * @return int[]
     */
    protected function pendingActions(string $hook, array $args): array
    {
        return array_map('intval', as_get_scheduled_actions([
            'hook' => Snapshot::HOOK . $hook,
            'args' => $args,
            'group' => Snapshot::GROUP,
            'status' => ActionScheduler_Store::STATUS_PENDING,
            'per_page' => -1,
        ], 'ids'));
    }

    public function test_a_snapshot_due_while_core_is_not_running_waits_an_hour_for_it(): void
    {
        $this->bootWithoutCore();
        $this->createConnectedUser();
        $proposalPostId = $this->createProposal();
        $actionId = Snapshot::schedule(time() - MINUTE_IN_SECONDS, $proposalPostId);

        $before = time();
        $this->runAction($actionId);
        $after = time();

        $this->assertSame(ActionScheduler_Store::STATUS_COMPLETE, $this->statusOf($actionId));

        $retries = $this->pendingActions('wallets', compact('proposalPostId'));
        $this->assertCount(1, $retries);

        $retryAt = as_next_scheduled_action(Snapshot::HOOK . 'wallets', compact('proposalPostId'), Snapshot::GROUP);
        $this->assertGreaterThanOrEqual($before + HOUR_IN_SECONDS, $retryAt);
        $this->assertLessThanOrEqual($after + HOUR_IN_SECONDS, $retryAt);

        $this->assertSame([], as_get_scheduled_actions(['hook' => Snapshot::HOOK . 'wallet'], 'ids'));
        $this->assertTrue(Snapshot::isScheduled($proposalPostId));
    }

    public function test_a_wallet_scan_due_while_core_is_not_running_waits_an_hour_for_it(): void
    {
        $this->bootWithoutCore();
        $userId = $this->createConnectedUser();
        $proposalPostId = $this->createProposal();
        $args = compact('proposalPostId', 'userId');
        $actionId = as_enqueue_async_action(Snapshot::HOOK . 'wallet', $args, Snapshot::GROUP);

        $before = time();
        $this->runAction($actionId);
        $after = time();

        $this->assertSame(ActionScheduler_Store::STATUS_COMPLETE, $this->statusOf($actionId));
        $this->assertCount(1, $this->pendingActions('wallet', $args));

        $retryAt = as_next_scheduled_action(Snapshot::HOOK . 'wallet', $args, Snapshot::GROUP);
        $this->assertGreaterThanOrEqual($before + HOUR_IN_SECONDS, $retryAt);
        $this->assertLessThanOrEqual($after + HOUR_IN_SECONDS, $retryAt);

        $this->assertSame('', get_post_meta($proposalPostId, '_proposal_snapshot_' . $userId, true));
    }

    public function test_a_waiting_snapshot_runs_once_when_core_is_back(): void
    {
        $this->bootWithoutCore();
        $firstUserId = $this->createConnectedUser();
        $secondUserId = $this->createConnectedUser();
        self::factory()->user->create();
        $proposalPostId = $this->createProposal();
        $this->runAction(Snapshot::schedule(time() - MINUTE_IN_SECONDS, $proposalPostId));
        [$retryId] = $this->pendingActions('wallets', compact('proposalPostId'));

        $this->startNewRequest();
        $this->bootWithCore();
        $this->runAction($retryId);

        $this->assertSame(ActionScheduler_Store::STATUS_COMPLETE, $this->statusOf($retryId));
        $this->assertSame([], $this->pendingActions('wallets', compact('proposalPostId')));
        $this->assertWalletScansQueued($proposalPostId, [$firstUserId, $secondUserId]);
    }

    public function test_a_snapshot_due_while_core_is_running_queues_each_connected_wallet_once(): void
    {
        $this->bootWithCore();
        $firstUserId = $this->createConnectedUser();
        $secondUserId = $this->createConnectedUser();
        self::factory()->user->create();
        $proposalPostId = $this->createProposal();
        $actionId = Snapshot::schedule(time() - MINUTE_IN_SECONDS, $proposalPostId);

        $this->runAction($actionId);

        $this->assertSame(ActionScheduler_Store::STATUS_COMPLETE, $this->statusOf($actionId));
        $this->assertSame([], $this->pendingActions('wallets', compact('proposalPostId')));
        $this->assertWalletScansQueued($proposalPostId, [$firstUserId, $secondUserId]);
    }

    /** @return array<string, array{0: string, 1: string}> */
    public function for_closed_proposals(): array
    {
        return [
            'snapshot, voting closed' => ['wallets', 'archive'],
            'snapshot, proposal deleted' => ['wallets', 'deleted'],
            'wallet scan, voting closed' => ['wallet', 'archive'],
            'wallet scan, proposal deleted' => ['wallet', 'deleted'],
        ];
    }

    protected function closeProposal(int $proposalPostId, string $state): void
    {
        if ('deleted' === $state) {
            wp_delete_post($proposalPostId, true);
        } else {
            wp_update_post(['ID' => $proposalPostId, 'post_status' => $state]);
        }
    }

    /** @dataProvider for_closed_proposals */
    public function test_a_waiting_scan_is_dropped_once_the_proposal_has_closed(string $hook, string $state): void
    {
        $this->bootWithoutCore();
        $userId = $this->createConnectedUser();
        $proposalPostId = $this->createProposal();
        $args = 'wallets' === $hook ? compact('proposalPostId') : compact('proposalPostId', 'userId');
        $dueAt = time() - MINUTE_IN_SECONDS;
        $this->runAction(as_schedule_single_action($dueAt, Snapshot::HOOK . $hook, $args, Snapshot::GROUP));
        [$retryId] = $this->pendingActions($hook, $args);

        $this->closeProposal($proposalPostId, $state);
        $this->runAction($retryId);

        $this->assertSame(ActionScheduler_Store::STATUS_COMPLETE, $this->statusOf($retryId));
        $this->assertSame([], $this->pendingActions($hook, $args));
        $this->assertSame([], $this->pendingActions('wallet', compact('proposalPostId', 'userId')));
    }

    /** A trashed proposal can be restored, and its snapshot with it. */
    public function test_a_waiting_snapshot_of_a_trashed_proposal_keeps_waiting(): void
    {
        $this->bootWithoutCore();
        $this->createConnectedUser();
        $proposalPostId = $this->createProposal();
        $this->runAction(Snapshot::schedule(time() - MINUTE_IN_SECONDS, $proposalPostId));
        [$retryId] = $this->pendingActions('wallets', compact('proposalPostId'));

        wp_trash_post($proposalPostId);
        $this->runAction($retryId);

        $this->assertSame(ActionScheduler_Store::STATUS_COMPLETE, $this->statusOf($retryId));
        $this->assertCount(1, $this->pendingActions('wallets', compact('proposalPostId')));
    }

    public function test_a_waiting_snapshot_that_core_returns_for_after_voting_has_closed_is_dropped(): void
    {
        $this->bootWithoutCore();
        $this->createConnectedUser();
        $proposalPostId = $this->createProposal();
        $this->runAction(Snapshot::schedule(time() - MINUTE_IN_SECONDS, $proposalPostId));
        [$retryId] = $this->pendingActions('wallets', compact('proposalPostId'));

        $this->closeProposal($proposalPostId, 'archive');
        $this->startNewRequest();
        $this->bootWithCore();
        $this->runAction($retryId);

        $this->assertSame(ActionScheduler_Store::STATUS_COMPLETE, $this->statusOf($retryId));
        $this->assertWalletScansQueued($proposalPostId, []);
    }

    /** A snapshot that fell due while an earlier release had no callbacks for it, as on sites already affected. */
    protected function createLostSnapshot(): int
    {
        $proposalPostId = $this->createProposal();
        $actionId = Snapshot::schedule(time() - MINUTE_IN_SECONDS, $proposalPostId);

        $this->runAction($actionId);
        $this->assertSame(ActionScheduler_Store::STATUS_FAILED, $this->statusOf($actionId));

        return $proposalPostId;
    }

    protected function editScreenLabel(int $proposalPostId): string
    {
        global $pagenow;
        $pagenow = 'post.php';
        $_REQUEST['post'] = $proposalPostId;
        set_current_screen('post');

        try {
            return (new ProposalFields())->getSchedule()['default'];
        } finally {
            unset($_REQUEST['post']);
            set_current_screen('front');
        }
    }

    protected function saveWithSnapshotAt(int $proposalPostId, int $snapshotAt): void
    {
        update_post_meta($proposalPostId, 'proposal_snapshot', [
            'date' => gmdate('Y-m-d', $snapshotAt),
            'time' => gmdate('H:i', $snapshotAt),
        ]);
        wp_update_post(['ID' => $proposalPostId]);
    }

    public function test_a_lost_snapshot_reads_unscheduled_on_the_edit_screen(): void
    {
        $proposalPostId = $this->createLostSnapshot();
        $this->bootWithoutCore();

        $this->assertSame('Snapshot: <b>Unscheduled</b>', $this->editScreenLabel($proposalPostId));
    }

    public function test_saving_a_lost_snapshot_with_a_new_time_schedules_it_again(): void
    {
        $proposalPostId = $this->createLostSnapshot();
        $this->bootWithoutCore();
        $snapshotAt = (int) (ceil(time() / MINUTE_IN_SECONDS) * MINUTE_IN_SECONDS) + HOUR_IN_SECONDS;

        $this->saveWithSnapshotAt($proposalPostId, $snapshotAt);

        $this->assertTrue(Snapshot::isScheduled($proposalPostId));
        $this->assertSame(
            $snapshotAt,
            as_next_scheduled_action(Snapshot::HOOK . 'wallets', compact('proposalPostId'), Snapshot::GROUP)
        );
    }

    /** The warning for a snapshot time this far from now, entered in the time of a site 5.5 hours ahead of GMT. */
    protected function warningForTimeIn(int $seconds, int $proposalPostId): string
    {
        update_option('gmt_offset', '5.5');
        $siteTime = time() + 19800 + $seconds;

        return ProposalWarnings::snapshotWarning($proposalPostId, gmdate('Y-m-d', $siteTime), gmdate('H:i', $siteTime));
    }

    public function test_a_snapshot_time_is_past_or_future_by_the_time_of_the_site(): void
    {
        $proposalPostId = $this->createProposal('draft');

        $this->assertSame(self::PAST, $this->warningForTimeIn(-HOUR_IN_SECONDS, $proposalPostId));
        $this->assertSame('', $this->warningForTimeIn(HOUR_IN_SECONDS, $proposalPostId));
    }

    public function test_an_incomplete_snapshot_time_warns(): void
    {
        $proposalPostId = $this->createProposal('draft');

        foreach ([['', ''], ['2099-01-01', ''], ['', '10:00'], ['soon', '10:00']] as [$date, $time]) {
            $this->assertSame(self::INCOMPLETE, ProposalWarnings::snapshotWarning($proposalPostId, $date, $time));
        }
    }

    public function test_a_closed_proposal_has_no_snapshot_warning(): void
    {
        $proposalPostId = $this->createProposal('archive');

        $this->assertSame('', $this->warningForTimeIn(-HOUR_IN_SECONDS, $proposalPostId));
        $this->assertSame('', ProposalWarnings::snapshotWarning($proposalPostId, '', ''));
    }

    public function test_a_scheduled_snapshot_has_no_warning(): void
    {
        $proposalPostId = $this->createProposal();
        Snapshot::schedule(time() + HOUR_IN_SECONDS, $proposalPostId);

        $this->assertSame('', $this->warningForTimeIn(-HOUR_IN_SECONDS, $proposalPostId));
        $this->assertSame('', ProposalWarnings::snapshotWarning($proposalPostId, '', ''));
    }

    /** @dataProvider for_taken_snapshots */
    public function test_a_taken_snapshot_has_no_warning(string $kind): void
    {
        $proposalPostId = $this->createTakenSnapshot($kind);

        $this->assertSame('', $this->warningForTimeIn(-HOUR_IN_SECONDS, $proposalPostId));
        $this->assertSame('', ProposalWarnings::snapshotWarning($proposalPostId, '', ''));
    }

    public function test_a_lost_snapshot_still_warns(): void
    {
        $proposalPostId = $this->createLostSnapshot();

        $this->assertSame(self::PAST, $this->warningForTimeIn(-HOUR_IN_SECONDS, $proposalPostId));
    }

    protected function createTokenProposal(): int
    {
        $proposalPostId = $this->createProposal();

        update_post_meta($proposalPostId, 'proposal_policy', self::POLICY);

        return $proposalPostId;
    }

    /** Completes each queued wallet scan, recording the holdings a scan would have read. */
    protected function completeWalletScans(int $proposalPostId, int $quantity): void
    {
        foreach ($this->pendingWalletScans($proposalPostId) as $actionId => $args) {
            $this->recordWallet($proposalPostId, $args['userId'], $quantity);
            ActionScheduler::store()->mark_complete($actionId);
        }
    }

    protected function recordWallet(int $proposalPostId, int $userId, int $quantity): void
    {
        update_post_meta($proposalPostId, '_proposal_snapshot_' . $userId, [
            ['unit' => 'lovelace', 'quantity' => '0'],
            ['unit' => self::POLICY . 'token', 'quantity' => (string) $quantity],
        ]);
    }

    protected function holdNow(int $userId, int $quantity): void
    {
        $user = get_user_by('id', $userId);
        $this->assertInstanceOf(\WP_User::class, $user);

        (new Profile($user))->saveAssets([
            ['asset' => self::POLICY . 'token', '_quantity' => $quantity],
        ]);
    }

    /** Ages finished actions past Action Scheduler's default retention and runs its cleaner, as a month on a site does. */
    protected function deleteTaskHistory(int $proposalPostId): void
    {
        global $wpdb;

        $age = 31 * DAY_IN_SECONDS + HOUR_IN_SECONDS;
        $wpdb->query($wpdb->prepare(
            "UPDATE {$wpdb->actionscheduler_actions}
            SET last_attempt_gmt = last_attempt_gmt - INTERVAL %d SECOND,
                last_attempt_local = last_attempt_local - INTERVAL %d SECOND
            WHERE status IN ('complete', 'canceled', 'failed')",
            $age,
            $age
        ));

        (new ActionScheduler_QueueCleaner())->delete_old_actions();

        $this->assertSame(0, Snapshot::wasScheduled($proposalPostId));
    }

    protected function tokenPower(int $proposalPostId, int $userId): int
    {
        $user = get_user_by('id', $userId);
        $this->assertInstanceOf(\WP_User::class, $user);

        return (new Calculator(new Proposal($proposalPostId), new Profile($user)))->getTokenPower();
    }

    public function test_voting_power_comes_from_a_snapshot_whose_task_history_was_deleted(): void
    {
        $this->bootWithCore();
        $userId = $this->createConnectedUser();
        $proposalPostId = $this->createTokenProposal();
        $this->runAction(Snapshot::schedule(time() - MINUTE_IN_SECONDS, $proposalPostId));
        $this->completeWalletScans($proposalPostId, 1000);
        $this->holdNow($userId, 50);

        $this->deleteTaskHistory($proposalPostId);

        $this->assertSame(1000, $this->tokenPower($proposalPostId, $userId));
    }

    /** A snapshot taken by an earlier release, which recorded wallets only, and whose task history is gone. */
    protected function createEarlierSnapshot(int $userId): int
    {
        $proposalPostId = $this->createTokenProposal();
        $this->recordWallet($proposalPostId, $userId, 1000);
        $this->assertSame(0, Snapshot::wasScheduled($proposalPostId));

        return $proposalPostId;
    }

    public function test_voting_power_comes_from_a_snapshot_taken_by_an_earlier_release(): void
    {
        $this->bootWithCore();
        $userId = $this->createConnectedUser();
        $proposalPostId = $this->createEarlierSnapshot($userId);
        $this->holdNow($userId, 50);

        $this->assertSame(1000, $this->tokenPower($proposalPostId, $userId));
    }

    public function test_voting_power_on_an_upcoming_proposal_comes_from_current_holdings(): void
    {
        $this->bootWithCore();
        $userId = $this->createConnectedUser();
        $postDate = gmdate('Y-m-d H:i:s', time() + DAY_IN_SECONDS);
        $proposalPostId = self::factory()->post->create([
            'post_type' => 'proposal',
            'post_status' => 'future',
            'post_date' => $postDate,
            'post_date_gmt' => $postDate,
        ]);
        update_post_meta($proposalPostId, 'proposal_policy', self::POLICY);
        $this->recordWallet($proposalPostId, $userId, 1000);
        $this->holdNow($userId, 50);
        $this->assertSame('future', get_post_status($proposalPostId));

        $this->assertSame(50, $this->tokenPower($proposalPostId, $userId));
    }

    /** @return array<string, array{0: string}> */
    public function for_taken_snapshots(): array
    {
        return [
            'snapshot with a recorded wallet' => ['wallet'],
            'snapshot with no connected wallet' => ['empty'],
            'snapshot taken by an earlier release' => ['earlier'],
        ];
    }

    /** A snapshot that ran, then had its task history deleted. */
    protected function createTakenSnapshot(string $kind): int
    {
        $this->bootWithCore();

        if ('earlier' === $kind) {
            return $this->createEarlierSnapshot($this->createConnectedUser());
        }

        if ('wallet' === $kind) {
            $this->createConnectedUser();
        }

        $proposalPostId = $this->createTokenProposal();
        $this->runAction(Snapshot::schedule(time() - MINUTE_IN_SECONDS, $proposalPostId));
        $this->completeWalletScans($proposalPostId, 1000);
        $this->deleteTaskHistory($proposalPostId);

        return $proposalPostId;
    }

    /** @dataProvider for_taken_snapshots */
    public function test_a_taken_snapshot_reads_completed_on_the_edit_screen(string $kind): void
    {
        $proposalPostId = $this->createTakenSnapshot($kind);

        $this->assertSame('Snapshot: <b>Completed</b>', $this->editScreenLabel($proposalPostId));
    }

    /** @dataProvider for_taken_snapshots */
    public function test_saving_a_taken_snapshot_with_a_new_time_schedules_nothing(string $kind): void
    {
        $proposalPostId = $this->createTakenSnapshot($kind);

        $this->saveWithSnapshotAt($proposalPostId, time() + HOUR_IN_SECONDS);

        $this->assertFalse(Snapshot::isScheduled($proposalPostId));
    }

    /**
     * An earlier release scheduled a second snapshot on a re-save once the task history was gone.
     *
     * @dataProvider for_taken_snapshots
     */
    public function test_a_second_snapshot_of_a_taken_proposal_scans_no_wallets(string $kind): void
    {
        $proposalPostId = $this->createTakenSnapshot($kind);
        $this->createConnectedUser();
        $actionId = Snapshot::schedule(time() - MINUTE_IN_SECONDS, $proposalPostId);

        $this->runAction($actionId);

        $this->assertSame(ActionScheduler_Store::STATUS_COMPLETE, $this->statusOf($actionId));
        $this->assertWalletScansQueued($proposalPostId, []);
    }

    public function test_a_wallet_scan_of_a_snapshot_in_progress_still_waits_for_core(): void
    {
        $this->bootWithCore();
        $userId = $this->createConnectedUser();
        $proposalPostId = $this->createTokenProposal();
        $this->runAction(Snapshot::schedule(time() - MINUTE_IN_SECONDS, $proposalPostId));
        [$scanId] = array_keys($this->pendingWalletScans($proposalPostId));

        $this->startNewRequest();
        $this->bootWithoutCore();
        $this->runAction($scanId);

        $this->assertSame(ActionScheduler_Store::STATUS_COMPLETE, $this->statusOf($scanId));
        $this->assertWalletScansQueued($proposalPostId, [$userId]);
    }

    /** A snapshot that waited for core and was dropped once voting closed never ran. */
    public function test_a_dropped_snapshot_reads_unscheduled_once_its_task_history_is_deleted(): void
    {
        $this->bootWithoutCore();
        $this->createConnectedUser();
        $proposalPostId = $this->createTokenProposal();
        $this->runAction(Snapshot::schedule(time() - MINUTE_IN_SECONDS, $proposalPostId));
        [$retryId] = $this->pendingActions('wallets', compact('proposalPostId'));
        $this->closeProposal($proposalPostId, 'archive');
        $this->runAction($retryId);

        $this->deleteTaskHistory($proposalPostId);

        $this->assertSame('Snapshot: <b>Unscheduled</b>', $this->editScreenLabel($proposalPostId));
    }

    /** @return array<int, array<string, int>> */
    protected function pendingWalletScans(int $proposalPostId): array
    {
        $queued = as_get_scheduled_actions([
            'hook' => Snapshot::HOOK . 'wallet',
            'group' => Snapshot::GROUP,
            'status' => ActionScheduler_Store::STATUS_PENDING,
            'per_page' => -1,
        ]);

        return array_filter(array_map(static function ($action) {
            return $action->get_args();
        }, $queued), static function ($args) use ($proposalPostId) {
            return $proposalPostId === $args['proposalPostId'];
        });
    }

    /** @param int[] $userIds */
    protected function assertWalletScansQueued(int $proposalPostId, array $userIds): void
    {
        $queued = as_get_scheduled_actions([
            'hook' => Snapshot::HOOK . 'wallet',
            'group' => Snapshot::GROUP,
            'status' => ActionScheduler_Store::STATUS_PENDING,
            'per_page' => -1,
        ]);
        $queued = array_map(static function ($action) {
            return $action->get_args();
        }, array_values($queued));

        $expected = array_map(static function ($userId) use ($proposalPostId) {
            return compact('proposalPostId', 'userId');
        }, $userIds);

        $this->assertEqualsCanonicalizing($expected, $queued);
    }
}
