<?php

/**
 * @package ThemePlate
 */

namespace Tests\Integration;

use PBWebDev\CardanoPress\Governance\ProposalCPT;
use PBWebDev\CardanoPress\Governance\ProposalWarnings;
use Tests\LoadDependencies;
use WP_Ajax_UnitTestCase;
use WPAjaxDieContinueException;

class ProposalWarningsTest extends WP_Ajax_UnitTestCase
{
    use LoadDependencies;

    protected const OUT_OF_RANGE = 'Enter a whole number from 1 to 9999 as the identifier.';
    // phpcs:ignore Generic.Files.LineLength.TooLong
    protected const DUPLICATE_7 = 'Identifier 7 is already used by another proposal. Reusing it can count votes against the wrong proposal or prevent someone from voting again. Choose an unused number.';
    protected const VOTED_7 = 'Identifier 7 already has recorded votes. Choose an unused number.';

    protected function setUp(): void
    {
        parent::setUp();
        $this->loadDependencies();
    }

    /** @param int|string|null $identifier */
    protected function createProposal($identifier = null, string $status = 'publish'): int
    {
        $postId = self::factory()->post->create([
            'post_type' => 'proposal',
            'post_status' => $status,
        ]);

        if (null !== $identifier) {
            update_post_meta($postId, 'proposal_id', $identifier);
        }

        return $postId;
    }

    protected function recordUserMeta(string $key): void
    {
        update_user_meta(self::factory()->user->create(), $key, ['option' => '1', 'power' => 5]);
    }

    /** @return array<string, array{0: string}> */
    public function for_statuses(): array
    {
        return [
            'open' => ['publish'],
            'upcoming' => ['future'],
            'closed' => ['archive'],
            'draft' => ['draft'],
            'pending' => ['pending'],
            'private' => ['private'],
            'trashed' => ['trash'],
        ];
    }

    /** @dataProvider for_statuses */
    public function test_an_identifier_of_another_proposal_is_a_duplicate_whatever_its_status(string $status): void
    {
        $this->createProposal(7, $status);

        $this->assertSame(self::DUPLICATE_7, ProposalWarnings::identifierWarning($this->createProposal(), '7'));
        $this->assertSame('', ProposalWarnings::identifierWarning($this->createProposal(), '8'));
    }

    public function test_a_proposal_does_not_clash_with_its_own_identifier_or_votes(): void
    {
        $postId = $this->createProposal(7);
        $this->recordUserMeta('cp_governance_7');

        $this->assertSame('', ProposalWarnings::identifierWarning($postId, '7'));

        $this->createProposal(7, 'draft');

        $this->assertSame(self::DUPLICATE_7, ProposalWarnings::identifierWarning($postId, '7'));
    }

    public function test_another_post_type_does_not_use_up_an_identifier(): void
    {
        update_post_meta(self::factory()->post->create(), 'proposal_id', 7);

        $this->assertSame('', ProposalWarnings::identifierWarning($this->createProposal(), '7'));
        $this->assertSame(1, ProposalWarnings::nextIdentifier());
    }

    public function test_an_unassigned_identifier_with_votes_warns_until_it_is_saved_on_the_proposal(): void
    {
        $postId = $this->createProposal();
        $this->recordUserMeta('cp_governance_7');

        $this->assertSame(self::VOTED_7, ProposalWarnings::identifierWarning($postId, '7'));

        update_post_meta($postId, 'proposal_id', 7);

        $this->assertSame('', ProposalWarnings::identifierWarning($postId, '7'));
    }

    public function test_other_user_meta_sharing_the_prefix_is_not_a_vote(): void
    {
        foreach (['cp_governance_7_note', 'cp_governance_', 'my_cp_governance_7', 'cpXgovernanceX7'] as $key) {
            $this->recordUserMeta($key);
        }

        $this->assertSame('', ProposalWarnings::identifierWarning($this->createProposal(), '7'));
        $this->assertSame(1, ProposalWarnings::nextIdentifier());
    }

    /** @return array<string, array{0: string}> */
    public function for_unusable_identifiers(): array
    {
        return [
            'blank' => [''],
            'zero' => ['0'],
            'negative' => ['-7'],
            'fraction' => ['7.5'],
            'above the range' => ['10000'],
            'five digits' => ['12345'],
            'text' => ['seven'],
        ];
    }

    /** @dataProvider for_unusable_identifiers */
    public function test_an_identifier_outside_the_range_warns_before_reuse_is_checked(string $value): void
    {
        $this->createProposal((int) $value);

        $this->assertSame(self::OUT_OF_RANGE, ProposalWarnings::identifierWarning($this->createProposal(), $value));
    }

    public function test_the_ends_of_the_range_are_usable(): void
    {
        $postId = $this->createProposal();

        $this->assertSame('', ProposalWarnings::identifierWarning($postId, '1'));
        $this->assertSame('', ProposalWarnings::identifierWarning($postId, '9999'));
    }

    public function test_the_first_identifier_is_1(): void
    {
        $this->createProposal();

        $this->assertSame(1, ProposalWarnings::nextIdentifier());
    }

    /** @dataProvider for_statuses */
    public function test_the_next_identifier_follows_the_highest_of_any_status(string $status): void
    {
        $this->createProposal(3);
        $this->createProposal(41, $status);

        $this->assertSame(42, ProposalWarnings::nextIdentifier());
    }

    public function test_the_next_identifier_follows_the_votes_of_a_deleted_proposal(): void
    {
        $this->createProposal(3);
        $deleted = $this->createProposal(41);
        $this->recordUserMeta('cp_governance_41');
        wp_delete_post($deleted, true);

        $this->assertSame(42, ProposalWarnings::nextIdentifier());
    }

    public function test_the_next_identifier_ignores_numbers_outside_the_range(): void
    {
        $this->createProposal(41);
        $this->createProposal(12345);
        $this->recordUserMeta('cp_governance_12345');

        $this->assertSame(42, ProposalWarnings::nextIdentifier());
    }

    public function test_there_is_no_next_identifier_once_9999_is_used(): void
    {
        $this->createProposal(9998);

        $this->assertSame(9999, ProposalWarnings::nextIdentifier());

        $this->createProposal(9999);

        $this->assertNull(ProposalWarnings::nextIdentifier());
    }

    /** @return array<string, mixed> */
    protected function requestWarnings(int $postId, string $role): array
    {
        (new ProposalCPT(null))->register();
        (new ProposalWarnings())->setupHooks();
        $this->_setRole($role);

        $_POST = [
            'postId' => (string) $postId,
            'identifier' => '7',
            'date' => '',
            'time' => '',
        ];

        try {
            $this->_handleAjax(ProposalWarnings::ACTION);
        } catch (WPAjaxDieContinueException $exception) {
        }

        return json_decode($this->_last_response, true);
    }

    public function test_an_editor_gets_the_warnings_for_the_values_on_the_edit_screen(): void
    {
        $this->createProposal(7);

        $this->assertSame(
            ['success' => true, 'data' => ['identifier' => self::DUPLICATE_7, 'snapshot' => '']],
            $this->requestWarnings($this->createProposal(null, 'archive'), 'administrator')
        );
    }

    public function test_a_user_who_cannot_edit_the_proposal_gets_no_warnings(): void
    {
        $this->createProposal(7);

        $this->assertSame(['success' => false], $this->requestWarnings($this->createProposal(), 'subscriber'));
    }
}
