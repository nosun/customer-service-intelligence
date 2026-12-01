<?php

namespace App\Services\CustomerContacts;

use App\Services\CustomerContacts\Investigation\InvestigationEvidence;
use RuntimeException;

/** Observed combinations, never a diagnosis of why the customer bought them. */
class FirstContactScenario
{
    public function describe(array $facts, array $assessment): array
    {
        $raw = collect(data_get($facts, 'order.items', []))->keyBy('id');
        $items = [];
        foreach ($assessment['dresses'] as $item) {
            $detail = $raw->get($item['id'], []);
            foreach (['item_code', 'color', 'size', 'quantity'] as $key) {
                if (array_key_exists($key, $detail) && $detail[$key] !== $item[$key]) {
                    throw new RuntimeException('Item detail disagrees with the contact snapshot.');
                }
            }
            $items[] = [...$item, 'custom_measurements' => $detail['custom_measurements'] ?? [],
                'measurement_unit' => $detail['measurement_unit'] ?? $detail['custom_measurements_unit'] ?? null];
        }
        $custom = array_values(array_filter($items, fn ($i) => preg_match('/custom/i', $i['size'])));
        $branch = 'mixed';
        $signatures = [];
        $uncertain = false;
        foreach ($custom as $item) {
            // One line with qty>1 already shares one specification. Across lines,
            // unknown units must not silently make two measurement sets identical.
            $measurements = $this->measurements($item['custom_measurements'], $item['measurement_unit']);
            if ($measurements === null || (count($custom) > 1 && empty($item['measurement_unit']))) {
                $uncertain = true;
            }
            $signatures[] = InvestigationEvidence::hash($measurements);
        }
        $unique = fn ($key) => count(array_unique(array_map(fn ($i) => mb_strtolower(trim((string) $i[$key])), $items)));
        if (! in_array('multi_dress', $assessment['sources'], true)) {
            $branch = 'eta_only';
        } elseif ($custom !== []) {
            if (count($custom) === count($items) && $unique('item_code') === 1 && $unique('color') === 1 && ! $uncertain && count(array_unique($signatures)) === 1) {
                $branch = 'identical_custom_quantity';
            } elseif (count($custom) === count($items) && ! $uncertain && count(array_unique($signatures)) > 1) {
                $branch = 'different_custom_measurements';
            } else {
                $branch = 'custom_or_mixed_needs_clarification';
            }
        } elseif ($unique('item_code') === 1 && $unique('color') === 1 && $unique('size') === 1) {
            $branch = 'identical_standard_quantity';
        } elseif ($unique('item_code') === 1 && $unique('size') > 1) {
            $branch = 'same_style_different_sizes';
        } elseif ($unique('item_code') > 1 && $unique('size') === 1) {
            $branch = 'different_styles_same_size';
        }
        $focus = match ($branch) {
            'identical_custom_quantity', 'identical_standard_quantity' => '温和核对数量是否有意选择，或不小心多加了一件；明确有意购买全部完全可以，不推定误购，不引导必须只留一件。',
            'same_style_different_sizes' => '核实是否给不同的人购买，或对尺码选择不确定；提供尺码帮助，确认各尺码的保留数量，不假定试穿退回。',
            'different_styles_same_size' => '核实是否计划全部保留，或仍在比较款式；可提供选款帮助，不假定客户的用途。',
            'different_custom_measurements' => '核对是否为不同的人定制，以及每件与量体尺寸的对应关系；不把Custom Size标签当成尺寸相同。',
            'custom_or_mixed_needs_clarification' => '尺寸或组合存在不确定性，直接询问保留数量及对应规格；不得声称所有定制尺寸相同。',
            'eta_only' => '说明用期与预计送达冲突，友好询问继续或取消，不承诺赶上日期。',
            default => '结合不同款式、颜色、尺码和数量核对保留计划，允许合理的多人、多场合购买。',
        };
        $lines = array_map(fn ($i) => "- Item {$i['item_code']} — Color: {$i['color']}, Size: {$i['size']}, Quantity: {$i['quantity']}", $items);

        return ['branch' => $branch, 'focus_zh' => $focus, 'items' => $items,
            'dress_count' => $assessment['dress_count'], 'item_block' => implode("\n", $lines),
            'measurement_comparison_uncertain' => $uncertain,
            'quantity_counting' => 'Count garment quantities, not item rows; accessories are excluded.'];
    }

    private function measurements(array $values, ?string $unit): ?array
    {
        $unit = mb_strtolower(trim($unit ?? ''));
        if (! in_array($unit, ['', 'in', 'inch', 'inches', 'cm', 'centimeter', 'centimeters'], true)) {
            return null;
        }
        $normalized = [];
        foreach ($values as $key => $value) {
            if (! is_numeric($value) || ! is_finite((float) $value) || (float) $value <= 0) {
                return null;
            }
            $key = preg_replace('/[^a-z]/', '', strtolower($key));
            if ($key === '' || isset($normalized[$key])) {
                return null;
            }
            $normalized[$key] = round((float) $value * (in_array($unit, ['cm', 'centimeter', 'centimeters'], true) ? 1 : 2.54), 4);
        }
        if (array_diff(['bust', 'waist', 'hips', 'height', 'hollowtofloor'], array_keys($normalized)) !== []) {
            return null;
        }
        ksort($normalized);

        return $normalized;
    }
}
