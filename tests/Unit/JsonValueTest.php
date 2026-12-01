<?php

namespace Tests\Unit;

use App\Support\JsonValue;
use PHPUnit\Framework\TestCase;

class JsonValueTest extends TestCase
{
    public function test_object_key_order_does_not_change_persisted_json_identity(): void
    {
        $this->assertTrue(JsonValue::equals(
            ['runtime' => ['provider' => 'codex', 'version' => 1], 'items' => [['id' => 7, 'status' => 'queued']]],
            ['items' => [['status' => 'queued', 'id' => 7]], 'runtime' => ['version' => 1, 'provider' => 'codex']],
        ));
    }

    public function test_list_order_scalar_types_and_missing_values_remain_significant(): void
    {
        $this->assertFalse(JsonValue::equals(['a', 'b'], ['b', 'a']));
        $this->assertFalse(JsonValue::equals(['id' => 7], ['id' => '7']));
        $this->assertFalse(JsonValue::equals(['approved' => true], ['approved' => 1]));
        $this->assertFalse(JsonValue::equals(['value' => null], []));
    }
}
