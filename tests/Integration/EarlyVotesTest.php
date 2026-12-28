<?php

/**
 * @package ThemePlate
 */

namespace Tests\Integration;

use PBWebDev\CardanoPress\Governance\Application;
use PBWebDev\CardanoPress\Governance\Installer;
use PBWebDev\CardanoPress\Governance\Profile;
use PBWebDev\CardanoPress\Governance\Proposal;
use Tests\LoadDependencies;
use WP_UnitTestCase;
use WP_User;

class EarlyVotesTest extends WP_UnitTestCase
{
    use LoadDependencies;

    private const PROPOSAL_ID = 7;
    private const META_KEY = 'cp_governance_7';
    private const HASH = 'cccccccccccccccccccccccccccccccccccccccccccccccccccccccccccccccc';
    private const LINK = 'https://cardanoscan.io/transaction/' . self::HASH;
    private const TIME = 1652000000;
    private const DATE = 'May 8, 2022 8:53 am UTC';

    private Proposal $proposal;
    private int $userId;

    protected function setUp(): void
    {
        parent::setUp();
        $this->loadDependencies();

        if (! defined('CP_GOVERNANCE_FILE')) {
            define('CP_GOVERNANCE_FILE', dirname(__DIR__, 2) . '/cardanopress-governance.php');
        }

        $postId = self::factory()->post->create(['post_type' => 'proposal']);

        update_post_meta($postId, 'proposal_id', self::PROPOSAL_ID);
        add_post_meta($postId, 'proposal_options', ['value' => 1, 'label' => 'Yes']);

        $this->proposal = new Proposal($postId);
        $this->userId = self::factory()->user->create();
    }

    private function profile(): Profile
    {
        return new Profile(new WP_User($this->userId));
    }

    /** @param mixed $value */
    private function castVote($value): void
    {
        add_user_meta(self::factory()->user->create(), self::META_KEY, $value);
    }

    private function render(string $template): string
    {
        $proposal = $this->proposal;

        ob_start();
        require dirname(__DIR__, 2) . '/templates/proposal/' . $template . '.php';

        return trim((string) preg_replace('/\s+/', ' ', (string) ob_get_clean()));
    }

    /** @return array<string, array{0: mixed, 1: string, 2: string, 3: array{hash: string, link: string}}> */
    public function for_saved_votes(): array
    {
        $noTransaction = ['hash' => '', 'link' => ''];
        $transaction = ['hash' => self::HASH, 'link' => self::LINK];

        return [
            'plain text' => ['1', '1', 'Yes', $noTransaction],
            'option and hash only' => [['option' => '1', 'transaction' => self::HASH], '1', 'Yes', $transaction],
            'converted by an update' => [
                ['option' => '1', 'transaction' => '', 'power' => 0, 'time' => self::TIME],
                '1',
                'Yes',
                $noTransaction,
            ],
            'damaged text' => ['a:4:{s:6:"opt', 'a:4:{s:6:"opt', '', $noTransaction],
            'a number' => [1, '1', 'Yes', $noTransaction],
            'false' => [false, '', '', $noTransaction],
            'empty array' => [[], '', '', $noTransaction],
            'null values' => [
                ['option' => null, 'transaction' => null, 'power' => null, 'time' => null],
                '',
                '',
                $noTransaction,
            ],
            'unusable values' => [
                ['option' => ['1'], 'transaction' => false, 'power' => 'many', 'time' => ''],
                '',
                '',
                $noTransaction,
            ],
            'an object' => [(object) ['option' => '1'], '', '', $noTransaction],
        ];
    }

    /**
     * @dataProvider for_saved_votes
     * @param mixed $saved
     * @param array{hash: string, link: string} $transaction
     */
    public function test_shows_a_saved_vote(
        $saved,
        string $votedOption,
        string $label,
        array $transaction
    ): void {
        global $wpdb;

        // WordPress saves false and numbers as plain text, so store the value directly
        $wpdb->insert($wpdb->usermeta, [
            'user_id' => $this->userId,
            'meta_key' => self::META_KEY,
            'meta_value' => is_string($saved) ? $saved : serialize($saved),
        ]);
        wp_cache_delete($this->userId, 'user_meta');

        $this->assertSame([
            [
                'option' => $label,
                'transaction' => $transaction,
                'power' => 0,
                'time' => '--',
            ],
        ], $this->proposal->getCastedVotes());
        $this->assertSame(1, $this->proposal->getTotalVotes());
        $this->assertSame(0, $this->proposal->getTotalPower());
        $this->assertSame($votedOption, $this->profile()->hasVoted(self::PROPOSAL_ID));
    }

    public function test_reads_a_vote_as_it_was_saved(): void
    {
        $this->profile()->saveVote(self::PROPOSAL_ID, '1', self::HASH, 5);

        $stored = get_user_meta($this->userId, self::META_KEY, true);

        $this->assertSame(['option', 'transaction', 'power', 'time'], array_keys($stored));
        $this->assertSame($stored, $this->profile()->getVote(self::PROPOSAL_ID));
    }

    public function test_reads_no_vote_as_empty_parts(): void
    {
        $this->assertSame(
            ['option' => '', 'transaction' => '', 'power' => 0, 'time' => 0],
            $this->profile()->getVote(self::PROPOSAL_ID)
        );
    }

    public function test_shows_the_vote_of_a_removed_user(): void
    {
        global $wpdb;

        add_user_meta($this->userId, self::META_KEY, [
            'option' => '1',
            'transaction' => self::HASH,
            'power' => 5,
            'time' => self::TIME,
        ]);
        $wpdb->delete($wpdb->users, ['ID' => $this->userId]);
        clean_user_cache($this->userId);

        $this->assertSame([
            [
                'option' => 'Yes',
                'transaction' => ['hash' => self::HASH, 'link' => self::LINK],
                'power' => 5,
                'time' => self::DATE,
            ],
        ], $this->proposal->getCastedVotes());
    }

    public function test_votes_list_says_what_was_not_recorded(): void
    {
        $this->castVote('1');

        $list = $this->render('voting-transactions');

        $this->assertStringContainsString(
            '<td> <p>No transaction recorded</p> <small>--</small> </td> <td>Yes</td> <td>--</td>',
            $list
        );
        $this->assertStringNotContainsString('<a', $list);
        $this->assertStringNotContainsString('&curren;', $list);
    }

    public function test_votes_list_shows_a_complete_vote(): void
    {
        $this->castVote(['option' => '1', 'transaction' => self::HASH, 'power' => 5, 'time' => self::TIME]);

        $list = $this->render('voting-transactions');

        $this->assertStringContainsString(
            '<p><a href="' . self::LINK . '" target="_blank"> ' . self::HASH . ' </a></p>'
                . ' <small>' . self::DATE . '</small> </td> <td>Yes</td> <td>5&curren;</td>',
            $list
        );
    }

    /** @return array<string, array{0: mixed[], 1: string}> */
    public function for_vote_stats(): array
    {
        $complete = ['option' => '1', 'transaction' => self::HASH, 'power' => 5, 'time' => self::TIME];

        return [
            'no votes' => [
                [],
                '<strong>0</strong> unique votes with <strong>0</strong> total voting power. </p>',
            ],
            'all powers known' => [
                [$complete, $complete],
                '<strong>2</strong> unique votes with <strong>10</strong> total voting power. </p>',
            ],
            'one power missing' => [
                [$complete, $complete, '1'],
                '<strong>3</strong> unique votes with <strong>10</strong> recorded voting power.'
                    . ' <strong>1</strong> vote has no recorded power. </p>',
            ],
            'some powers missing' => [
                [$complete, '1', ['option' => '1', 'transaction' => self::HASH]],
                '<strong>3</strong> unique votes with <strong>5</strong> recorded voting power.'
                    . ' <strong>2</strong> votes have no recorded power. </p>',
            ],
            'all powers missing' => [
                ['1', '1'],
                '<strong>2</strong> unique votes with <strong>0</strong> recorded voting power.'
                    . ' <strong>2</strong> votes have no recorded power. </p>',
            ],
        ];
    }

    /**
     * @dataProvider for_vote_stats
     * @param mixed[] $votes
     */
    public function test_vote_stats_say_how_many_votes_have_no_recorded_power(array $votes, string $expected): void
    {
        array_map([$this, 'castVote'], $votes);

        $this->assertStringContainsString(
            '<p class="mt-4 mb-0 italic">* ' . $expected,
            $this->render('voting-status')
        );
    }

    public function test_an_update_leaves_a_saved_vote_as_it_is(): void
    {
        foreach (['network' => 'mainnet', 'wallet' => 'addr1', 'stake' => 'stake1'] as $key => $value) {
            update_user_meta($this->userId, 'cardanopress_connected_' . $key, $value);
        }

        add_user_meta($this->userId, self::META_KEY, '1');
        delete_option(Installer::DATA_PREFIX . 'version');

        $application = new Application(CP_GOVERNANCE_FILE);
        $installer = new Installer($application);

        $installer->setupHooks();
        $installer->maybeDoUpgrades();

        $this->assertSame($application->getData('Version'), get_option(Installer::DATA_PREFIX . 'version'));
        $this->assertSame('1', get_user_meta($this->userId, self::META_KEY, true));
    }
}
