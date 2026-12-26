<?php

/**
 * @package ThemePlate
 * @since   0.1.0
 */

namespace PBWebDev\CardanoPress\Governance;

use ActionScheduler_Store;
use CardanoPress\Dependencies\Psr\Log\LoggerInterface;
use CardanoPress\Interfaces\HookInterface;
use CardanoPress\Traits\Loggable;
use PBWebDev\CardanoPress\Blockfrost;

class Snapshot implements HookInterface
{
    use Loggable;

    private string $lockKey = '';

    public const LOCK = 'cpg_snapshot_lock_';
    public const HOOK = 'cp_governance_snapshot_';
    public const GROUP = 'cardanopress-governance';
    public const RETRY_DELAY = HOUR_IN_SECONDS;
    public const TAKEN = '_proposal_snapshot_taken';

    public function __construct(LoggerInterface $logger)
    {
        $this->setLogger($logger);
    }

    public function setupHooks(): void
    {
        add_action(self::HOOK . 'wallets', [$this, 'scanWallets']);
        add_action(self::HOOK . 'wallet', [$this, 'scanWallet'], 10, 2);
    }

    public static function isScheduled(int $proposalPostId): bool
    {
        return as_has_scheduled_action(self::HOOK . 'wallets', compact('proposalPostId'), self::GROUP);
    }

    public static function wasScheduled(int $proposalPostId): int
    {
        $retries = as_get_scheduled_actions([
            'hook'     => self::HOOK . 'wallets',
            'args'     => compact('proposalPostId'),
            'group'    => self::GROUP,
            // A failed snapshot never ran, so it counts as never scheduled and can be scheduled again
            'status'   => [
                ActionScheduler_Store::STATUS_PENDING,
                ActionScheduler_Store::STATUS_RUNNING,
                ActionScheduler_Store::STATUS_COMPLETE,
            ],
            'per_page' => -1,
        ], 'ids');

        return count($retries);
    }

    /**
     * Whether a scan started for this proposal, read from the proposal itself
     * since Action Scheduler deletes completed actions after its retention period
     */
    public static function wasTaken(int $proposalPostId): bool
    {
        if (get_post_meta($proposalPostId, self::TAKEN, true)) {
            return true;
        }

        // Snapshots taken before the marker existed are known by the wallets they recorded
        foreach (array_keys((array) get_post_meta($proposalPostId)) as $key) {
            if (preg_match('/^_proposal_snapshot_\d+$/', (string) $key)) {
                return true;
            }
        }

        return false;
    }

    /** When a date and time entered in the site's time falls due, or null when they cannot be read. */
    public static function dueAt(string $siteTime): ?int
    {
        $datetime = strtotime($siteTime);

        if (false === $datetime) {
            return null;
        }

        return (int) ($datetime - (float) get_option('gmt_offset') * HOUR_IN_SECONDS);
    }

    public static function schedule(int $timestamp, int $proposalPostId): int
    {
        return as_schedule_single_action(
            $timestamp,
            self::HOOK . 'wallets',
            compact('proposalPostId'),
            self::GROUP
        );
    }

    /**
     * A scan is dropped once voting has closed or its proposal is deleted, since no vote uses it then,
     * and waits while core is not running.
     *
     * @param array<string, int> $args
     */
    protected function isHeldBack(string $hook, array $args): bool
    {
        if (in_array(get_post_status($args['proposalPostId']), ['archive', false], true)) {
            $this->log($hook . ' dropped, voting has closed or its proposal is gone: ' . wp_json_encode($args));

            return true;
        }

        if (Application::getInstance()->isReady()) {
            return false;
        }

        as_schedule_single_action(time() + self::RETRY_DELAY, $hook, $args, self::GROUP);
        $this->log($hook . ' waits for core: ' . wp_json_encode($args));

        return true;
    }

    public function scanWallets(int $proposalPostId): void
    {
        // A second snapshot, scheduled by an earlier release, must not replace the recorded holdings
        if (self::wasTaken($proposalPostId)) {
            $this->log(self::HOOK . 'wallets skipped, already taken: ' . wp_json_encode(compact('proposalPostId')));

            return;
        }

        if ($this->isHeldBack(self::HOOK . 'wallets', compact('proposalPostId'))) {
            return;
        }

        $this->lockKey = self::LOCK . md5(__METHOD__ . $proposalPostId);

        if ($this->isRunning()) {
            $this->log(__METHOD__ . 'Is already running ' . $this->lockKey);

            return;
        }

        $this->lock();
        update_post_meta($proposalPostId, self::TAKEN, time());

        foreach (get_users() as $user) {
            $userProfile = new Profile($user);
            $userId = $userProfile->getData('ID');

            if (! $userProfile->isConnected()) {
                $this->log('User: ' . $userId . ' is not connected');

                continue;
            }

            if (md5($userProfile->connectedWallet()) === $userProfile->getData('user_login')) {
                $this->log('User: ' . $userId . ' is an old instance');

                continue;
            }


            as_enqueue_async_action(
                self::HOOK . 'wallet',
                compact('proposalPostId', 'userId'),
                self::GROUP
            );
        }

        $this->unlock();
    }

    public function scanWallet(int $proposalPostId, int $userId): void
    {
        if ($this->isHeldBack(self::HOOK . 'wallet', compact('proposalPostId', 'userId'))) {
            return;
        }

        $this->lockKey = self::LOCK . md5(__METHOD__ . $proposalPostId . $userId);

        if ($this->isRunning()) {
            $this->log(__METHOD__ . 'Is already running ' . $this->lockKey);

            return;
        }

        $user = get_user_by('id', $userId);

        if (! $user) {
            $this->log('User: ' . $userId . ' not found');

            return;
        }

        $this->lock();

        $userProfile = new Profile($user);

        if (Application::getInstance()->isReady() && $userProfile->isConnected()) {
            $stakeAddress = $userProfile->connectedStake();
            $blockfrost = new Blockfrost($userProfile->connectedNetwork());
            $proposal = new Proposal($proposalPostId);
            $policyId = $proposal->getPolicy();
            $assets = [];
            $page = 1;

            $details = $blockfrost->getAccountDetails($stakeAddress);
            $assets[] = [
                'unit' => 'lovelace',
                'quantity' => $details['controlled_amount'] ?? '0',
            ];

            if ('' !== $policyId) {
                do {
                    $response = $blockfrost->associatedAssets($stakeAddress, $page);

                    foreach ($response as $asset) {
                        if (0 === strpos($asset['unit'], $policyId)) {
                            $assets[] = $asset;
                        }
                    }

                    $page++;
                } while (100 === count($response));
            }

            update_post_meta($proposalPostId, '_proposal_snapshot_' . $userId, $assets);
            $this->log('User: ' . $userId . ' got scanned');
        } else {
            $this->log('User: ' . $userId . ' is not connected');
        }

        $this->unlock();
    }

    protected function isRunning(): int
    {
        return get_transient($this->lockKey);
    }

    protected function lock(): void
    {
        set_transient($this->lockKey, microtime());
    }

    protected function unlock(): void
    {
        delete_transient($this->lockKey);
    }
}
