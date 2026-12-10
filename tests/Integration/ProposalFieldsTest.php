<?php

namespace Tests\Integration;

use PBWebDev\CardanoPress\Governance\ProposalFields;
use Tests\LoadDependencies;
use WP_UnitTestCase;

class ProposalFieldsTest extends WP_UnitTestCase
{
    use LoadDependencies;

    public function setUp(): void
    {
        parent::setUp();
        $this->loadDependencies();
    }

    public function test_mapPolicyIds_with_empty_string_returns_empty_array(): void
    {
        $this->assertSame([], ProposalFields::mapPolicyIds(''));
    }

    public function test_mapPolicyIds_with_null_returns_empty_array(): void
    {
        $this->assertSame([], ProposalFields::mapPolicyIds(null));
    }

    public function test_mapPolicyIds_with_blank_row_keeps_blank_choice(): void
    {
        $policyIds = [['label' => '', 'value' => '']];

        $this->assertSame(['' => ''], ProposalFields::mapPolicyIds($policyIds));
    }

    public function test_mapPolicyIds_with_entry_maps_value_to_label(): void
    {
        $policyIds = [
            ['label' => 'Governance Token', 'value' => 'a0028f350aaabe0545fdcb56b039bfb08e4bb4d8c4d7c3c7d481c235'],
        ];

        $this->assertSame(
            ['a0028f350aaabe0545fdcb56b039bfb08e4bb4d8c4d7c3c7d481c235' => 'Governance Token'],
            ProposalFields::mapPolicyIds($policyIds)
        );
    }

    public function test_mapPolicyIds_with_mixed_list_keeps_only_valid_entries(): void
    {
        $policyIds = [
            '',
            ['label' => 'First', 'value' => 'policy1'],
            ['label' => 'No value'],
            ['value' => 'policy-no-label'],
            null,
            ['label' => 'Second', 'value' => 'policy2'],
        ];

        $this->assertSame(
            ['policy1' => 'First', 'policy2' => 'Second'],
            ProposalFields::mapPolicyIds($policyIds)
        );
    }
}
