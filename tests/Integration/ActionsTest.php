<?php

/**
 * @package ThemePlate
 */

namespace Tests\Integration;

use PBWebDev\CardanoPress\Governance\Actions;
use PBWebDev\CardanoPress\Governance\Application;
use PBWebDev\CardanoPress\Governance\Manifest;
use PBWebDev\CardanoPress\Governance\Snapshot;
use Tests\LoadDependencies;
use WP_Ajax_UnitTestCase;
use WPAjaxDieContinueException;
use WPAjaxDieStopException;

class ActionsTest extends WP_Ajax_UnitTestCase
{
    use LoadDependencies;

    protected Actions $actions;

    public const REQUIRED_KEYS = [
        'proposalId',
        'optionValue',
        'transaction',
    ];

    public function setUp(): void
    {
        parent::setUp();
        $this->loadDependencies();

        $this->actions = new Actions();

        $this->actions->setupHooks();
    }

    /** @param array<int, mixed> $values */
    protected function fill_post(array $values): void
    {
        $data = array_combine(self::REQUIRED_KEYS, $values);

        if (!is_array($data)) {
            return;
        }

        $_POST = array_merge($_POST, $data);
    }

    protected function do_ajax(string $action): void
    {
        try {
            $_POST['_wpnonce'] = wp_create_nonce('cardanopress-actions');

            $this->_handleAjax($action);
        } catch (WPAjaxDieContinueException $exception) {
        } catch (WPAjaxDieStopException $exception) {
        }
    }

    /** @return array<int, array<int, string>> */
    public function for_with_incomplete_data(): array
    {
        return array_map(
            function ($key) {
                return [$key];
            },
            self::REQUIRED_KEYS
        );
    }

    /** @dataProvider for_with_incomplete_data */
    public function test_with_incomplete_data(string $missed): void
    {
        $this->do_ajax('cp-governance_proposal_vote_verify');

        $output = json_decode($this->_last_response, true);

        $this->assertFalse($output['success']);
        $this->assertSame($this->actions->getAjaxMessage('somethingWrong'), $output['data']);
    }

    /** @return array<int, array<int, int>> */
    public function for_with_invalid_identifier(): array
    {
        return [
            [0],
            [10000],
            [99999999],
        ];
    }

    /** @dataProvider for_with_invalid_identifier */
    public function test_with_invalid_identifier(int $identifier): void
    {
        $this->fill_post(array($identifier, 'test', 'test'));
        $this->do_ajax('cp-governance_proposal_vote_verify');

        $output = json_decode($this->_last_response, true);

        $this->assertFalse($output['success']);

        if (0 === $identifier) {
            $this->assertSame($this->actions->getAjaxMessage('somethingWrong'), $output['data']);
        } else {
            $this->assertSame($this->actions->getAjaxMessage('invalidIdentifier'), $output['data']);
        }
    }

    /** @return array<int, array<int, string>> */
    public function for_with_invalid_vote(): array
    {
        return [
            ['0'],
            ['100'],
            ['9999'],
            ['test'],
        ];
    }

    /** @dataProvider for_with_invalid_vote */
    public function test_with_invalid_vote(string $option): void
    {
        $this->fill_post(array(9999, $option, 'test'));
        $this->do_ajax('cp-governance_proposal_vote_verify');

        $output = json_decode($this->_last_response, true);

        $this->assertFalse($output['success']);

        if ('0' === $option) {
            $this->assertSame($this->actions->getAjaxMessage('somethingWrong'), $output['data']);
        } else {
            $this->assertSame($this->actions->getAjaxMessage('invalidOption'), $output['data']);
        }
    }

    /** @return array<int, array<int, string>> */
    public function for_with_invalid_transaction(): array
    {
        return [
            ['test'],
            ['40ce33d3ec8811af'],
            ['69f01e8bd839a0d8c32697cb9c60e352'],
        ];
    }

    /** @dataProvider for_with_invalid_transaction */
    public function test_with_invalid_transaction(string $hash): void
    {
        $this->fill_post(array(9999, 99, $hash));
        $this->do_ajax('cp-governance_proposal_vote_complete');

        $output = json_decode($this->_last_response, true);

        $this->assertFalse($output['success']);
        $this->assertSame($this->actions->getAjaxMessage('invalidHash'), $output['data']);
    }

    public function test_localized_messages_include_the_unrecorded_vote_message(): void
    {
        $handle = Manifest::HANDLE_PREFIX . 'script';

        wp_register_script($handle, 'https://example.test/script.js', [], '1.0.0', true);
        $this->actions->localizeMessages();

        $this->assertStringContainsString(
            '"unrecorded":"Your vote transaction was sent but could not be recorded.',
            (string) wp_scripts()->get_data($handle, 'data')
        );
    }

    /**
     * Stands in for an active CardanoPress core, which the readiness check requires, and loads the
     * bundled Action Scheduler that the main plugin file normally loads.
     */
    protected function bootReadyApplication(): void
    {
        require_once getcwd() . '/dependencies/vendor/woocommerce/action-scheduler/action-scheduler.php';

        if (! defined('CP_GOVERNANCE_FILE')) {
            define('CP_GOVERNANCE_FILE', getcwd() . '/cardanopress-governance.php');
        }

        new class (CP_GOVERNANCE_FILE) extends Application {
            public function isReady(): bool
            {
                return true;
            }
        };
    }

    /** @return array<string, array{0: mixed, 1: array{amount: mixed, address: string}}> */
    public function for_voting_fee(): array
    {
        return [
            'fee never saved' => [
                null,
                ['amount' => 0, 'address' => ''],
            ],
            'amount without an address' => [
                ['amount' => '2'],
                ['amount' => '2', 'address' => ''],
            ],
            'amount and address' => [
                ['amount' => '2', 'address' => ['mainnet' => 'addr1fee', 'testnet' => 'addr_test1fee']],
                ['amount' => '2', 'address' => 'addr1fee'],
            ],
        ];
    }

    /**
     * @dataProvider for_voting_fee
     * @param mixed $savedFee
     * @param array{amount: mixed, address: string} $expectedFee
     */
    public function test_verify_resolves_the_voting_fee($savedFee, array $expectedFee): void
    {
        $this->bootReadyApplication();

        $userId = self::factory()->user->create();
        self::assertIsInt($userId);
        wp_set_current_user($userId);

        $profile = Application::getInstance()->userProfile();
        $profile->saveNetwork('mainnet');

        $postId = self::factory()->post->create([
            'post_type' => 'proposal',
            'post_status' => 'publish',
        ]);
        self::assertIsInt($postId);

        update_post_meta($postId, 'proposal_id', 1234);
        update_post_meta($postId, 'proposal_config', '');
        update_post_meta($postId, 'proposal_calculation', ['token']);
        update_post_meta($postId, 'proposal_policy', 'abc123');
        add_post_meta($postId, 'proposal_options', ['label' => 'Yes', 'value' => 1]);

        if (null !== $savedFee) {
            update_post_meta($postId, 'proposal_fee', $savedFee);
        }

        as_schedule_single_action(time() + HOUR_IN_SECONDS, Snapshot::HOOK . 'wallets', [
            'proposalPostId' => $postId,
        ], Snapshot::GROUP);
        update_post_meta($postId, '_proposal_snapshot_' . $profile->getData('ID'), [
            ['unit' => 'abc123token', 'quantity' => 5],
        ]);

        $this->fill_post(array(1234, 1, ''));
        $this->do_ajax('cp-governance_proposal_vote_verify');

        $output = json_decode($this->_last_response, true);

        $this->assertTrue($output['success']);
        $this->assertSame(['votingFee' => $expectedFee, 'votingPower' => 5], $output['data']);
    }
}
