<?php

namespace App\Services\ChatBot\Bridge;

use InvalidArgumentException;
use LogicException;

/** Offline reducer. Commands must come from a verified, localized input adapter. */
final class TicketCollection
{
    public function start(string $category, string $originalQuestion): array
    {
        if (! in_array($category, ['order', 'product', 'general'], true)) {
            throw new InvalidArgumentException('Unsupported category.');
        }

        return $this->refresh([
            'category' => $category,
            'original_question' => $this->text($originalQuestion, 12000),
            'details' => [],
            'fields' => [],
            'unavailable' => [],
            'revision' => 0,
            'state' => 'collecting',
        ]);
    }

    public function apply(array $state, array $command): array
    {
        if (in_array($state['state'], ['dispatching', 'unknown', 'cancelled'], true)) {
            throw new LogicException('Collection is not editable in its current state.');
        }
        $type = $command['type'] ?? '';
        if ($type === 'cancel') {
            if ($state['state'] === 'submitted') {
                throw new LogicException('A submitted ticket cannot be cancelled locally.');
            }
            $state['state'] = 'cancelled';
            $state['next_field'] = null;
        } elseif ($type === 'submit') {
            if ($state['state'] !== 'awaiting_confirmation') {
                throw new LogicException('Review a complete summary before submitting.');
            }
            // Local intent only: no external ticket exists merely because this is ready.
            $state['state'] = 'ready_to_submit';
        } elseif (in_array($type, ['provide', 'correct_email'], true)) {
            $field = $type === 'correct_email' ? 'email' : ($command['field'] ?? '');
            $allowed = ['order_number', 'product_reference', 'email', 'name'];
            if (! in_array($field, $allowed, true)) {
                throw new InvalidArgumentException('Unsupported field.');
            }
            $value = $this->text($command['value'] ?? '', $field === 'product_reference' ? 2000 : 320);
            if ($field === 'email' && ! filter_var($value, FILTER_VALIDATE_EMAIL)) {
                throw new InvalidArgumentException('Invalid email format.');
            }
            $state['fields'][$field] = $value;
            $state['unavailable'] = array_values(array_diff($state['unavailable'], [$field]));
            $state = $this->refresh($state);
        } elseif ($type === 'skip') {
            $field = $command['field'] ?? '';
            if (! in_array($field, ['order_number', 'product_reference', 'name'], true)) {
                throw new InvalidArgumentException('A reachable email and original question cannot be skipped.');
            }
            unset($state['fields'][$field]);
            $state['unavailable'] = array_values(array_unique([...$state['unavailable'], $field]));
            $state = $this->refresh($state);
        } elseif ($type === 'add_detail') {
            if (count($state['details']) >= 30) {
                throw new InvalidArgumentException('Too many details in one request.');
            }
            $state['details'][] = $this->text($command['value'] ?? '', 12000);
            $state = $this->refresh($state);
        } else {
            throw new InvalidArgumentException('Unsupported command.');
        }
        $state['revision']++;

        return $state;
    }

    private function refresh(array $state): array
    {
        $fields = match ($state['category']) {
            'order' => ['order_number', 'email', 'name'],
            'product' => ['product_reference', 'email', 'name'],
            default => ['email', 'name'],
        };
        $state['next_field'] = null;
        foreach ($fields as $field) {
            if (empty($state['fields'][$field]) && ! in_array($field, $state['unavailable'], true)) {
                $state['next_field'] = $field;
                break;
            }
        }
        $state['state'] = $state['next_field'] === null ? 'awaiting_confirmation' : 'collecting';

        return $state;
    }

    private function text(mixed $value, int $limit): string
    {
        if (! is_string($value) || trim($value) === '' || mb_strlen($value) > $limit) {
            throw new InvalidArgumentException('Text is missing or exceeds its field limit.');
        }

        return trim($value);
    }
}
