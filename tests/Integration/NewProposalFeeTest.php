<?php

/**
 * @package ThemePlate
 */

namespace Tests\Integration;

use DOMDocument;
use DOMXPath;
use WP_Post;
use WP_UnitTestCase;

/**
 * Each test is one admin request: it loads the plugin and the stand-in for core, so it runs in its own process.
 *
 * @runTestsInSeparateProcesses
 * @preserveGlobalState disabled
 */
class NewProposalFeeTest extends WP_UnitTestCase
{
    private const ADDRESSES = ['mainnet' => 'addr1fee', 'testnet' => 'addr_test1fee'];
    private const INPUTS = [
        'amount' => '[amount]',
        'mainnet' => '[address][mainnet]',
        'testnet' => '[address][testnet]',
    ];

    /** @param array<string, mixed> $config */
    private function saveGlobalConfig(array $config): void
    {
        update_option('cp-governance', $config + ['global_policy' => 'aa41', 'global_calculation' => ['ada', 'token']]);
    }

    /**
     * Loads the plugin on an admin screen, beside a running core.
     *
     * @param array<string, string> $request
     */
    private function openScreen(string $file, array $request): void
    {
        $GLOBALS['cardanoPressVersion'] = '2.0.0';
        $GLOBALS['cardanoPressOptions'] = ['policy_ids' => [['label' => 'First', 'value' => 'aa41']]];

        require_once dirname(__DIR__) . '/Fixtures/core-stand-in.php';

        // The plugin takes core as running only when these classes exist too
        foreach (['Admin', 'Blockfrost'] as $class) {
            class_alias(self::class, 'PBWebDev\\CardanoPress\\' . $class);
        }

        set_current_screen('proposal');

        $GLOBALS['pagenow'] = $file;
        $_REQUEST = $request;

        // The suite has already run init, so it runs again with only the plugin on it
        remove_all_actions('init');
        require_once dirname(__DIR__, 2) . '/cardanopress-governance.php';
        do_action('init');

        $this->assertTrue(cpGovernance()->isReady());
    }

    /** @return array<string, string> the values of the Voting Fee inputs */
    private function newProposalFee(): array
    {
        $postId = self::factory()->post->create(['post_type' => 'proposal', 'post_status' => 'auto-draft']);

        $this->openScreen('post-new.php', ['post_type' => 'proposal']);

        return $this->shownFee($postId);
    }

    /** @return array<string, string> the values of the Voting Fee inputs */
    private function existingProposalFee(): array
    {
        $postId = self::factory()->post->create(['post_type' => 'proposal']);

        $this->openScreen('post.php', ['post' => (string) $postId]);

        return $this->shownFee($postId);
    }

    /** @return array<string, string> the values of the Voting Fee inputs */
    private function shownFee(int $postId): array
    {
        $post = get_post($postId);

        $this->assertInstanceOf(WP_Post::class, $post);
        do_action('add_meta_boxes_proposal', $post);
        ob_start();
        do_meta_boxes('proposal', 'normal', $post);

        $document = new DOMDocument();
        $document->loadHTML('<?xml encoding="utf-8"?>' . ob_get_clean(), LIBXML_NOERROR);

        $form = new DOMXPath($document);
        $fee = [];

        foreach (self::INPUTS as $name => $key) {
            $value = "//input[@name='themeplate[proposal_fee]$key']/@value";

            $this->assertSame(1.0, $form->evaluate("count($value)"));

            $fee[$name] = $form->evaluate("string($value)");
        }

        return $fee;
    }

    public function test_a_new_proposal_starts_from_the_global_fee(): void
    {
        $this->saveGlobalConfig(['global_fee' => ['amount' => '2', 'address' => self::ADDRESSES]]);

        $this->assertSame(['amount' => '2'] + self::ADDRESSES, $this->newProposalFee());
    }

    /** @return array<string, array{array<string, mixed>, array<string, string>}> */
    public function for_partly_filled_global_fee(): array
    {
        return [
            'mainnet address' => [
                ['amount' => '2', 'address' => ['mainnet' => 'addr1fee']],
                ['amount' => '2', 'mainnet' => 'addr1fee', 'testnet' => ''],
            ],
            'testnet address' => [
                ['amount' => '2', 'address' => ['testnet' => 'addr_test1fee']],
                ['amount' => '2', 'mainnet' => '', 'testnet' => 'addr_test1fee'],
            ],
            'amount only' => [
                ['amount' => '2'],
                ['amount' => '2', 'mainnet' => '', 'testnet' => ''],
            ],
        ];
    }

    /**
     * @dataProvider for_partly_filled_global_fee
     * @param array<string, mixed> $fee
     * @param array<string, string> $expected
     */
    public function test_a_part_the_global_fee_does_not_have_stays_blank(array $fee, array $expected): void
    {
        $this->saveGlobalConfig(['global_fee' => $fee]);

        $this->assertSame($expected, $this->newProposalFee());
    }

    /** @return array<string, string> */
    public function test_a_new_proposal_opens_without_a_global_fee(): array
    {
        $this->saveGlobalConfig([]);

        $fee = $this->newProposalFee();

        $this->assertSame(['mainnet' => '', 'testnet' => ''], array_diff_key($fee, ['amount' => '']));

        return $fee;
    }

    /** @return array<string, array{mixed}> */
    public function for_global_fee_without_an_amount(): array
    {
        return [
            'zero' => [['amount' => '0', 'address' => ['mainnet' => '', 'testnet' => '']]],
            'zero with addresses' => [['amount' => '0', 'address' => self::ADDRESSES]],
            'addresses only' => [['address' => self::ADDRESSES]],
            'text' => ['2'],
            'number' => [2],
            'object' => [(object) ['amount' => '2', 'address' => self::ADDRESSES]],
        ];
    }

    /**
     * @depends test_a_new_proposal_opens_without_a_global_fee
     * @dataProvider for_global_fee_without_an_amount
     * @param mixed $fee
     * @param array<string, string> $withoutGlobalFee
     */
    public function test_a_global_fee_without_an_amount_counts_as_none($fee, array $withoutGlobalFee): void
    {
        $this->saveGlobalConfig(['global_fee' => $fee]);

        $this->assertSame($withoutGlobalFee, $this->newProposalFee());
    }

    /** @return array<string, string> */
    public function test_an_existing_proposal_without_a_fee_opens_without_a_global_fee(): array
    {
        $this->saveGlobalConfig([]);

        $fee = $this->existingProposalFee();

        $this->assertSame(['mainnet' => '', 'testnet' => ''], array_diff_key($fee, ['amount' => '']));

        return $fee;
    }

    /**
     * @depends test_an_existing_proposal_without_a_fee_opens_without_a_global_fee
     * @param array<string, string> $withoutGlobalFee
     */
    public function test_an_existing_proposal_without_a_fee_does_not_show_the_global_one(array $withoutGlobalFee): void
    {
        $this->saveGlobalConfig(['global_fee' => ['amount' => '2', 'address' => self::ADDRESSES]]);

        $this->assertSame($withoutGlobalFee, $this->existingProposalFee());
    }
}
