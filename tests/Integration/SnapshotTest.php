<?php

/**
 * @package ThemePlate
 */

namespace Tests\Integration;

use ActionScheduler;
use ActionScheduler_LoggerSchema;
use ActionScheduler_Store;
use ActionScheduler_StoreSchema;
use PBWebDev\CardanoPress\Governance\Application;
use PBWebDev\CardanoPress\Governance\Profile;
use PBWebDev\CardanoPress\Governance\ProposalFields;
use PBWebDev\CardanoPress\Governance\Snapshot;
use Tests\LoadDependencies;
use WP_UnitTestCase;

class SnapshotTest extends WP_UnitTestCase
{
    use LoadDependencies;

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

    public function test_a_lost_snapshot_reads_unscheduled_on_the_edit_screen(): void
    {
        $proposalPostId = $this->createLostSnapshot();
        $this->bootWithoutCore();

        global $pagenow;
        $pagenow = 'post.php';
        $_REQUEST['post'] = $proposalPostId;
        set_current_screen('post');

        try {
            $label = (new ProposalFields())->getSchedule()['default'];
        } finally {
            unset($_REQUEST['post']);
            set_current_screen('front');
        }

        $this->assertSame('Snapshot: <b>Unscheduled</b>', $label);
    }

    public function test_saving_a_lost_snapshot_with_a_new_time_schedules_it_again(): void
    {
        $proposalPostId = $this->createLostSnapshot();
        $this->bootWithoutCore();
        $snapshotAt = (int) (ceil(time() / MINUTE_IN_SECONDS) * MINUTE_IN_SECONDS) + HOUR_IN_SECONDS;

        update_post_meta($proposalPostId, 'proposal_snapshot', [
            'date' => gmdate('Y-m-d', $snapshotAt),
            'time' => gmdate('H:i', $snapshotAt),
        ]);
        wp_update_post(['ID' => $proposalPostId]);

        $this->assertTrue(Snapshot::isScheduled($proposalPostId));
        $this->assertSame(
            $snapshotAt,
            as_next_scheduled_action(Snapshot::HOOK . 'wallets', compact('proposalPostId'), Snapshot::GROUP)
        );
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
