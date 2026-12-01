<?php

namespace App\Services\CustomerContacts;

use App\Services\CustomerContacts\Investigation\CodexInvestigationRunner;
use App\Services\CustomerContacts\Investigation\InvestigationContract;
use App\Services\CustomerContacts\Investigation\InvestigationEvidence;
use App\Services\CustomerContacts\Investigation\InvestigationStore;
use Carbon\CarbonImmutable;
use RuntimeException;
use Throwable;

/** Agent proposes words; independent review and deterministic gates authorize no business writes. */
class FirstContactAgentDraft
{
    public const VERSION = 'first-contact.agent.2026-11-15.v2';

    public const CHECKS = ['evidence_complete', 'scenario_specific', 'item_facts', 'neutral_intent',
        'hold_and_48_hours', 'eta_options', 'policy_scope', 'no_hidden_timeout', 'friendly_tone', 'translation_equivalent'];

    public function __construct(private readonly InvestigationStore $store, private readonly CodexInvestigationRunner $runner,
        private readonly FirstContactScenario $scenarios, private readonly InvestigationContract $shape) {}

    public function draft(array $facts, array $assessment, array $communication, bool $replay = false): array
    {
        $i = $facts['snapshot']['identity'];
        InvestigationStore::assertOrder($i['order_number']);
        $site = str_starts_with($i['order_number'], 'dad') ? 'dressafford' : 'ellenbridals';
        if ($i['console_key'] !== 'seawave' || $i['site_key'] !== $site || $i['sid'] !== ($site === 'dressafford' ? 35 : 36)
            || data_get($facts, 'order.site.id') !== $i['sid'] || data_get($facts, 'order.order_no') !== $i['order_number']
            || ($assessment['decision'] ?? '') !== 'send' || ($communication['complete'] ?? false) !== true
            || ($communication['clear'] ?? false) !== true) {
            throw new RuntimeException('First-contact identity, eligibility or communication is incomplete.');
        }
        $context = ['brand' => config('customer_contacts.sites.'.$site.'.brand'), 'order_number' => $i['order_number'],
            'first_name' => preg_split('/\s+/u', trim((string) data_get($facts, 'order.customer.name')))[0] ?? '',
            'policy_url' => config('customer_contacts.sites.'.$site.'.policy_url'),
            'event_date' => $assessment['event_date'], 'eta' => $assessment['eta'],
            'event_date_display' => $assessment['event_date'] ? CarbonImmutable::parse($assessment['event_date'])->format('F j, Y') : null,
            'eta_display' => $assessment['eta'] ? CarbonImmutable::parse($assessment['eta'])->format('F j, Y') : null,
            'on_hold_verified' => data_get($facts, 'snapshot.order.on_hold') === true,
            'sources' => $assessment['sources']];
        if (! $context['on_hold_verified']) {
            throw new RuntimeException('Automatic first letters require a verified hold.');
        }
        $input = ['facts' => $facts, 'assessment' => $assessment, 'communication' => $communication,
            'scenario' => $this->scenarios->describe($facts, $assessment), 'mail_context' => $context];
        $inputHash = (new InvestigationEvidence(app(FirstContactEvidence::class), app(FirstContactStore::class)))
            ->fingerprint(['facts' => $facts, 'communication' => $communication]);
        $runtimeHash = $this->runtimeHash();
        $lock = $this->store->orderLock($i['order_number']);
        $id = bin2hex(random_bytes(16));
        $files = $this->store->runStore($id);
        $run = ['id' => $id, 'kind' => 'first_contact', 'status' => 'running', 'phase' => 'investigator',
            'mode' => $replay ? 'replay' : 'frozen_live', 'input_hash' => $inputHash, 'runtime_hash' => $runtimeHash,
            'scope' => ['console' => 'sw', 'site' => $site, 'sid' => $i['sid'], 'order' => $i['order_number'],
                'case_key' => 'sw:'.$i['sid'].':'.$i['order_number'].':first-contact'],
            'started_at' => now()->toIso8601String(), 'business_writes' => []];
        try {
            // Separate from follow-up plans; replay never changes a live first-letter cache.
            $key = 'first-draft-'.$i['order_number'];
            $previous = $replay ? null : $this->store->read($key);
            if (($previous['input_hash'] ?? '') === $inputHash && ($previous['runtime_hash'] ?? '') === $runtimeHash) {
                $old = $this->store->runStore($previous['run_id']);
                $saved = $old->read('run');
                if (($saved['status'] ?? '') === 'reviewed_draft') {
                    return $old->read('mail');
                }
            }
            $files->write('input', $input);
            $files->write('run', $run);
            $candidate = $this->runner->run($id, 'investigator', self::draftSchema(),
                file_get_contents(resource_path('agents/contact-first/draft.md')));
            $files->write('candidate', $candidate);
            $this->validateCandidate($candidate, $run, $input, $files->read('investigator-evidence') ?? []);
            $run['phase'] = 'reviewer';
            $files->write('run', $run);
            $hash = InvestigationEvidence::hash($candidate);
            $review = $this->runner->run($id, 'reviewer', self::reviewSchema(),
                file_get_contents(resource_path('agents/contact-first/review.md'))."\nPLAN_SHA256: ".$hash);
            $files->write('review', $review);
            $this->shape->shape($review, self::reviewSchema());
            $this->coverage($files->read('reviewer-evidence') ?? []);
            if ($review['case_key'] !== $run['scope']['case_key'] || $review['draft_sha256'] !== $hash
                || ! $review['approved'] || $review['issues'] !== [] || in_array(false, $review['checks'], true)
                || $candidate['requires_human_review'] || $candidate['human_review_reasons'] !== []) {
                throw new RuntimeException('First-contact review requires human handling; do not send.');
            }
            if ($this->runtimeHash() !== $runtimeHash) {
                throw new RuntimeException('Draft runtime changed while investigating.');
            }
            // Identity, subject and transport headers always come from trusted facts/config.
            $mail = ['site_key' => $site, 'order_number' => $i['order_number'],
                'from' => config('gmail.accounts.'.$site.'.email'), 'to' => data_get($facts, 'order.customer.email'),
                'subject' => 'Important Update About Your Order '.$i['order_number'], 'body' => $candidate['body_en'],
                'marker' => 'first-contact-v2-'.$i['order_number'], 'content_hash' => hash('sha256', $candidate['body_en']),
                'template_version' => self::VERSION, 'draft_run_id' => $id, 'scenario' => $input['scenario']['branch'],
                'review_hash' => InvestigationEvidence::hash($review)];
            $run['status'] = 'reviewed_draft';
            $run['finished_at'] = now()->toIso8601String();
            $files->write('mail', $mail);
            $files->write('run', $run);
            if (! $replay) {
                $this->store->write($key, ['run_id' => $id, 'input_hash' => $inputHash, 'runtime_hash' => $runtimeHash]);
            }

            return $mail;
        } catch (Throwable $e) {
            $run['status'] = 'draft_failed';
            $run['error_type'] = class_basename($e);
            $run['finished_at'] = now()->toIso8601String();
            $files->write('run', $run);
            throw new RuntimeException('Agent first-contact draft/review failed; inspect private run '.$id.'.', previous: $e);
        } finally {
            flock($lock, LOCK_UN);
            fclose($lock);
        }
    }

    public function validateCandidate(array $draft, array $run, array $input, array $ledger): void
    {
        $this->shape->shape($draft, self::draftSchema());
        $this->coverage($ledger);
        $refs = array_column(array_column($ledger, 'result'), 'evidence_ref');
        if ($draft['case_key'] !== $run['scope']['case_key'] || $draft['scenario'] !== $input['scenario']['branch']
            || $draft['evidence_refs'] === [] || array_diff($draft['evidence_refs'], $refs) !== []
            || trim($draft['rationale_zh']) === '' || trim($draft['body_zh']) === '' || $draft['questions_zh'] === []) {
            throw new RuntimeException('Draft identity, scenario or evidence is invalid.');
        }
        $body = $draft['body_en'];
        foreach (['temporarily on hold', '48 hours', 'Alex', $input['mail_context']['brand']] as $required) {
            if (! str_contains($body, $required)) {
                throw new RuntimeException('Draft misses a required first-letter statement.');
            }
        }
        if (in_array('multi_dress', $input['assessment']['sources'], true)
            && ! str_contains($body, $input['scenario']['item_block'])) {
            throw new RuntimeException('Draft omitted or changed the verified item list.');
        }
        if (in_array('customer_date_before_eta', $input['assessment']['sources'], true)) {
            foreach ([$input['mail_context']['event_date_display'], $input['mail_context']['eta_display'], 'full refund'] as $required) {
                if (! str_contains($body, $required)) {
                    throw new RuntimeException('ETA draft omitted verified dates or refund option.');
                }
            }
            if (! preg_match('/cancel/i', $body) || ! preg_match('/(?:cannot|can.t|unable to) guarantee/i', $body)) {
                throw new RuntimeException('ETA draft omitted cancellation or delivery limitation.');
            }
        }
        foreach ([$body, $draft['body_zh']] as $text) {
            if (preg_match('/automatically|if (?:we (?:do not|don.t) hear|you (?:do not|don.t) (?:reply|respond))|no (?:reply|response)|nosun-agent|(?:investigator|reviewer):\d|自动(?:放行|生产)|不回复.*生产/iu', $text)) {
                throw new RuntimeException('Draft discloses internal handling or evidence identifiers.');
            }
        }
        if (strlen($body) > 16000 || strlen($draft['body_zh']) > 16000) {
            throw new RuntimeException('Draft exceeds first-letter size limit.');
        }
    }

    /** Rebind the reviewed artifact to the final fresh evidence, immediately before MIME/send intent. */
    public function assertSendable(array $mail, array $facts, array $communication): void
    {
        $files = $this->store->runStore($mail['draft_run_id'] ?? '');
        $run = $files->read('run');
        $candidate = $files->read('candidate');
        $review = $files->read('review');
        $input = $files->read('input');
        $fingerprint = app(InvestigationEvidence::class)->fingerprint(['facts' => $facts, 'communication' => $communication]);
        if (($run['kind'] ?? '') !== 'first_contact' || ($run['status'] ?? '') !== 'reviewed_draft'
            || ($run['mode'] ?? '') !== 'frozen_live' || ($run['input_hash'] ?? '') !== $fingerprint
            || ($run['runtime_hash'] ?? '') !== $this->runtimeHash() || $files->read('mail') !== $mail
            || ($review['draft_sha256'] ?? '') !== InvestigationEvidence::hash($candidate)
            || ($review['approved'] ?? false) !== true || ($review['issues'] ?? null) !== []
            || in_array(false, $review['checks'] ?? [false], true)
            || ($mail['review_hash'] ?? '') !== InvestigationEvidence::hash($review)
            || ($mail['body'] ?? '') !== ($candidate['body_en'] ?? null)
            || ($mail['content_hash'] ?? '') !== hash('sha256', $mail['body'] ?? '')) {
            throw new RuntimeException('Reviewed first-contact draft is stale, altered or replay-only.');
        }
        $this->validateCandidate($candidate, $run, $input, $files->read('investigator-evidence') ?? []);
        $this->coverage($files->read('reviewer-evidence') ?? []);
    }

    private function coverage(array $ledger): void
    {
        foreach (['read_case', 'read_order', 'read_contact', 'read_conversation', 'read_policy', 'read_capabilities'] as $name) {
            if (! collect($ledger)->contains(fn ($e) => $e['name'] === $name && data_get($e, 'result.status') === 'ok')) {
                throw new RuntimeException('Agent did not inspect all required first-contact evidence.');
            }
        }
    }

    private function runtimeHash(): string
    {
        return InvestigationEvidence::hash([self::VERSION, config('contact_investigation.codex_binary'),
            config('contact_investigation.model'), CodexInvestigationRunner::inferenceSettings(),
            config('first_contact.template_version'), config('customer_contacts.sites'),
            config('gmail.accounts.dressafford.email'), config('gmail.accounts.ellenbridals.email'),
            array_map(fn ($p) => hash_file('sha256', $p), [__FILE__,
                app_path('Services/CustomerContacts/FirstContactPolicy.php'),
                app_path('Services/CustomerContacts/FirstContactScenario.php'), app_path('Services/CustomerContacts/FirstContactAgentTools.php'),
                app_path('Services/CustomerContacts/Investigation/CodexInvestigationRunner.php'),
                resource_path('agents/contact-first/policy.md'), resource_path('agents/contact-first/draft.md'), resource_path('agents/contact-first/review.md')])]);
    }

    private static function object(array $properties): array
    {
        return ['type' => 'object', 'properties' => $properties, 'required' => array_keys($properties), 'additionalProperties' => false];
    }

    public static function draftSchema(): array
    {
        $text = ['type' => 'string'];
        $strings = ['type' => 'array', 'items' => $text];

        return self::object(['case_key' => $text, 'scenario' => $text, 'rationale_zh' => $text,
            'questions_zh' => $strings, 'body_en' => $text, 'body_zh' => $text, 'evidence_refs' => $strings,
            'requires_human_review' => ['type' => 'boolean'], 'human_review_reasons' => $strings]);
    }

    public static function reviewSchema(): array
    {
        return self::object(['case_key' => ['type' => 'string'], 'draft_sha256' => ['type' => 'string'],
            'approved' => ['type' => 'boolean'], 'checks' => self::object(array_fill_keys(self::CHECKS, ['type' => 'boolean'])),
            'issues' => ['type' => 'array', 'items' => ['type' => 'string']]]);
    }
}
