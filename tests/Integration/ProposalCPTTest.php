<?php

namespace Tests\Integration;

use PBWebDev\CardanoPress\Governance\ProposalCPT;
use Tests\LoadDependencies;
use WP_Post;
use WP_UnitTestCase;

class ProposalCPTTest extends WP_UnitTestCase
{
    use LoadDependencies;

    public function test_prepareData_keeps_the_tally_when_the_options_cannot_be_read(): void
    {
        $this->loadDependencies();

        $postId = self::factory()->post->create([
            'post_type' => 'proposal',
        ]);
        $post = get_post($postId);
        self::assertInstanceOf(WP_Post::class, $post);

        add_post_meta($postId, 'proposal_options', ['label' => 'Yes', 'value' => 1]);
        update_post_meta($postId, '_proposal_data', [1 => 5]);

        $failRead = static function ($value, $objectId, $metaKey, $single) {
            return 'proposal_options' === $metaKey && !$single ? false : $value;
        };

        add_filter('get_post_metadata', $failRead, 10, 4);
        (new ProposalCPT(null))->prepareData($postId, $post);
        remove_filter('get_post_metadata', $failRead, 10);

        $this->assertSame([1 => 5], get_post_meta($postId, '_proposal_data', true));
    }

    public function test_proposals_open_in_the_block_editor_unless_the_site_chooses_otherwise(): void
    {
        $this->loadDependencies();
        (new ProposalCPT(null))->setupHooks();

        $this->assertTrue(use_block_editor_for_post_type('proposal'));

        add_filter('use_block_editor_for_post_type', '__return_false', 100);

        $this->assertFalse(use_block_editor_for_post_type('proposal'));
    }

    public function test_setupHooks_leaves_the_choice_of_editor_alone(): void
    {
        $this->loadDependencies();
        (new ProposalCPT(null))->setupHooks();

        $own = [];

        foreach ($GLOBALS['wp_filter']['use_block_editor_for_post_type']->callbacks ?? [] as $callbacks) {
            foreach ($callbacks as $callback) {
                if (is_array($callback['function']) && $callback['function'][0] instanceof ProposalCPT) {
                    $own[] = $callback['function'][1];
                }
            }
        }

        $this->assertSame([], $own);
    }
}
