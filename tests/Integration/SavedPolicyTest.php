<?php

/**
 * @package ThemePlate
 */

namespace Tests\Integration;

use DOMDocument;
use DOMElement;
use DOMNodeList;
use DOMXPath;
use WP_Post;
use WP_UnitTestCase;

/**
 * Each test is one admin request: it loads the plugin, and may load the stand-in for core, so it runs in its own
 * process.
 *
 * @runTestsInSeparateProcesses
 * @preserveGlobalState disabled
 */
class SavedPolicyTest extends WP_UnitTestCase
{
    private const OPTION = 'cp-governance';

    private const PROPOSAL_FIELD = 'themeplate[proposal_policy]';
    private const GLOBAL_FIELD = self::OPTION . '[global_policy]';

    private const LISTED = [
        ['label' => 'First', 'value' => 'aa41'],
        ['label' => 'Second', 'value' => 'bb41'],
    ];
    private const ALL_REMOVED = [['label' => '', 'value' => '']];

    /** @param mixed $policy */
    private function saveGlobalPolicy($policy): void
    {
        update_option(self::OPTION, ['global_policy' => $policy]);
    }

    /** @param mixed $policy */
    private function createProposal($policy): int
    {
        return self::factory()->post->create([
            'post_type' => 'proposal',
            'meta_input' => ['proposal_policy' => $policy],
        ]);
    }

    /**
     * Loads the plugin on an admin screen, beside a core with this Policy ID list or, for null, without core.
     *
     * @param array<string, string>[]|null $policyIds
     * @param array<string, string> $request
     */
    private function openScreen(string $file, array $request, ?array $policyIds): void
    {
        if (null !== $policyIds) {
            $GLOBALS['cardanoPressVersion'] = '2.0.0';
            $GLOBALS['cardanoPressOptions'] = ['policy_ids' => $policyIds];

            require_once dirname(__DIR__) . '/Fixtures/core-stand-in.php';

            // The plugin takes core as running only when these classes exist too
            foreach (['Admin', 'Blockfrost'] as $class) {
                class_alias(self::class, 'PBWebDev\\CardanoPress\\' . $class);
            }
        }

        set_current_screen('proposal');

        $GLOBALS['pagenow'] = $file;
        $_REQUEST = $request;

        // The suite has already run init, so it runs again with only the plugin on it
        remove_all_actions('init');
        require_once dirname(__DIR__, 2) . '/cardanopress-governance.php';
        do_action('init');

        $this->assertSame(null !== $policyIds, cpGovernance()->isReady());
    }

    /** @return array<string, string> the choices of the proposal's Policy ID, label by value */
    private function proposalChoices(int $postId, string $predicate = ''): array
    {
        $post = get_post($postId);

        $this->assertInstanceOf(WP_Post::class, $post);
        do_action('add_meta_boxes_proposal', $post);
        ob_start();
        do_meta_boxes('proposal', 'normal', $post);

        return $this->choices((string) ob_get_clean(), self::PROPOSAL_FIELD, $predicate);
    }

    /** @return array<string, string> the choices of the Global Config Policy ID, label by value */
    private function globalChoices(string $predicate = ''): array
    {
        ob_start();
        do_action('themeplate_settings_' . self::OPTION . '_normal', self::OPTION);

        return $this->choices((string) ob_get_clean(), self::GLOBAL_FIELD, $predicate);
    }

    /** @return array<string, string> */
    private function choices(string $html, string $field, string $predicate): array
    {
        $document = new DOMDocument();
        $document->loadHTML('<?xml encoding="utf-8"?>' . $html, LIBXML_NOERROR);

        $form = new DOMXPath($document);
        $select = "//select[@name='$field']";
        $options = $form->query($select . '/option' . $predicate);
        $choices = [];

        $this->assertSame(1.0, $form->evaluate("count($select)"));
        $this->assertInstanceOf(DOMNodeList::class, $options);

        foreach ($options as $option) {
            $this->assertInstanceOf(DOMElement::class, $option);
            $this->assertArrayNotHasKey($option->getAttribute('value'), $choices);

            $choices[$option->getAttribute('value')] = $option->textContent;
        }

        return $choices;
    }

    /** @return array<string, array{array<string, string>[], array<string, string>}> */
    public function for_lists_without_the_saved_policy(): array
    {
        return [
            'other policies listed' => [self::LISTED, ['aa41' => 'First', 'bb41' => 'Second']],
            'every policy removed' => [self::ALL_REMOVED, ['' => '']],
        ];
    }

    /**
     * @dataProvider for_lists_without_the_saved_policy
     * @param array<string, string>[] $policyIds
     * @param array<string, string> $listed
     */
    public function test_an_unlisted_policy_stays_the_marked_choice_of_its_proposal(
        array $policyIds,
        array $listed
    ): void {
        $this->saveGlobalPolicy('dd41');

        $postId = $this->createProposal('cc41');

        $this->openScreen('post.php', ['post' => (string) $postId], $policyIds);

        $marked = ['cc41' => 'No longer listed: cc41'];

        $this->assertSame($listed + $marked, $this->proposalChoices($postId));
        $this->assertSame($marked, $this->proposalChoices($postId, '[@selected]'));
    }

    /**
     * @dataProvider for_lists_without_the_saved_policy
     * @param array<string, string>[] $policyIds
     * @param array<string, string> $listed
     */
    public function test_an_unlisted_policy_stays_the_marked_choice_of_the_global_config(
        array $policyIds,
        array $listed
    ): void {
        $this->saveGlobalPolicy('dd41');
        $this->openScreen('edit.php', ['post_type' => 'proposal', 'page' => self::OPTION], $policyIds);

        $marked = ['dd41' => 'No longer listed: dd41'];

        $this->assertSame($listed + $marked, $this->globalChoices());
        $this->assertSame($marked, $this->globalChoices('[@selected]'));
    }

    /**
     * @dataProvider for_lists_without_the_saved_policy
     * @param array<string, string>[] $policyIds
     * @param array<string, string> $listed
     */
    public function test_a_new_proposal_starts_from_the_marked_global_policy(array $policyIds, array $listed): void
    {
        $this->saveGlobalPolicy('dd41');

        $postId = self::factory()->post->create(['post_type' => 'proposal', 'post_status' => 'auto-draft']);

        $this->openScreen('post-new.php', ['post_type' => 'proposal'], $policyIds);

        $marked = ['dd41' => 'No longer listed: dd41'];

        $this->assertSame($listed + $marked, $this->proposalChoices($postId));
        $this->assertSame($marked, $this->proposalChoices($postId, '[@selected]'));
    }

    public function test_the_saved_policies_stay_selected_as_plain_ids_while_core_is_not_running(): void
    {
        $this->saveGlobalPolicy('dd41');

        $postId = $this->createProposal('cc41');

        $this->openScreen('post.php', ['post' => (string) $postId], null);

        $this->assertSame(['cc41' => 'cc41'], $this->proposalChoices($postId, '[@selected]'));
        $this->assertSame(['cc41' => 'cc41'], $this->proposalChoices($postId));
        $this->assertSame(['dd41' => 'dd41'], $this->globalChoices('[@selected]'));
        $this->assertSame(['dd41' => 'dd41'], $this->globalChoices());
    }

    public function test_a_listed_policy_is_selected_without_a_mark_or_an_added_choice(): void
    {
        $this->saveGlobalPolicy('aa41');

        $postId = $this->createProposal('bb41');

        $this->openScreen('post.php', ['post' => (string) $postId], self::LISTED);

        $listed = ['aa41' => 'First', 'bb41' => 'Second'];

        $this->assertSame(['bb41' => 'Second'], $this->proposalChoices($postId, '[@selected]'));
        $this->assertSame($listed, $this->proposalChoices($postId));
        $this->assertSame(['aa41' => 'First'], $this->globalChoices('[@selected]'));
        $this->assertSame($listed, $this->globalChoices());
    }

    public function test_a_form_without_a_saved_policy_offers_no_added_choice(): void
    {
        $postId = $this->createProposal('');

        $this->openScreen('post.php', ['post' => (string) $postId], self::LISTED);

        foreach ([$this->proposalChoices($postId), $this->globalChoices()] as $choices) {
            $this->assertSame(['', 'aa41', 'bb41'], array_keys($choices));
            $this->assertStringContainsString('Select', $choices['']);
        }
    }

    public function test_a_proposal_does_not_offer_an_unlisted_global_policy(): void
    {
        $this->saveGlobalPolicy('dd41');

        $postId = $this->createProposal('aa41');

        $this->openScreen('post.php', ['post' => (string) $postId], self::LISTED);

        $this->assertArrayHasKey('dd41', $this->globalChoices());
        $this->assertSame(['aa41' => 'First', 'bb41' => 'Second'], $this->proposalChoices($postId));
    }

    /** @return array<string, array{string, array<string, string>}> */
    public function for_global_policy_beside_an_unlisted_one_of_a_proposal(): array
    {
        return [
            'another one' => ['aa41', []],
            'the same one' => ['cc41', ['cc41' => 'No longer listed: cc41']],
        ];
    }

    /**
     * @dataProvider for_global_policy_beside_an_unlisted_one_of_a_proposal
     * @param array<string, string> $marked
     */
    public function test_the_global_config_offers_an_unlisted_policy_of_a_proposal_only_when_it_holds_it(
        string $globalPolicy,
        array $marked
    ): void {
        $this->saveGlobalPolicy($globalPolicy);

        $postId = $this->createProposal('cc41');

        $this->openScreen('post.php', ['post' => (string) $postId], self::LISTED);

        $this->assertArrayHasKey('cc41', $this->proposalChoices($postId));
        $this->assertSame(['aa41' => 'First', 'bb41' => 'Second'] + $marked, $this->globalChoices());
    }

    public function test_later_reads_in_the_request_see_a_global_policy_changed_after_init(): void
    {
        $this->saveGlobalPolicy('dd41');

        $postId = $this->createProposal('cc41');

        $this->openScreen('post.php', ['post' => (string) $postId], self::LISTED);
        $this->saveGlobalPolicy('aa41');

        $this->assertSame('aa41', cpGovernance()->option('global_policy'));
    }

    /** @return array<string, array{mixed}> */
    public function for_damaged_value(): array
    {
        return [
            'list' => [['cc41']],
            'nested list' => [[['cc41']]],
            'number' => [7],
            'true' => [true],
            'object' => [(object) ['value' => 'cc41']],
        ];
    }

    /**
     * @dataProvider for_damaged_value
     * @param mixed $damaged
     */
    public function test_a_damaged_value_does_not_stop_the_form_of_a_proposal_or_the_global_config($damaged): void
    {
        $this->saveGlobalPolicy($damaged);

        $postId = $this->createProposal($damaged);

        $this->openScreen('post.php', ['post' => (string) $postId], self::LISTED);

        $this->assertArrayHasKey('aa41', $this->proposalChoices($postId));
        $this->assertArrayHasKey('aa41', $this->globalChoices());
    }

    /**
     * @dataProvider for_damaged_value
     * @param mixed $damaged
     */
    public function test_a_damaged_global_policy_does_not_stop_the_form_of_a_new_proposal($damaged): void
    {
        $this->saveGlobalPolicy($damaged);

        $postId = self::factory()->post->create(['post_type' => 'proposal', 'post_status' => 'auto-draft']);

        $this->openScreen('post-new.php', ['post_type' => 'proposal'], self::LISTED);

        $this->assertArrayHasKey('aa41', $this->proposalChoices($postId));
    }
}
