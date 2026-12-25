<?php

namespace App\Library\GuidedSetup\Configure;

use App\Enums\Automation\Workflow\WorkflowTriggerType;
use App\Enums\Automation\Workflow\WorkflowVersionState;
use App\Enums\Documents\DocumentTemplateType;
use App\Library\Automation\Workflow\WorkflowDraftService;
use App\Library\Calendar\BookingTypeManager;
use App\Library\CustomFields\CustomFieldDefinitionManager;
use App\Library\CustomFields\FormFieldMapping;
use App\Library\Documents\Templates\DocumentTemplateService;
use App\Library\Forms\FormManager;
use App\Library\GuidedSetup\Finance\PaymentPreferences;
use App\Library\GuidedSetup\Playbooks\Playbook;
use App\Library\GuidedSetup\SuggestionStore;
use App\Library\Seo\SeoKeywordManager;
use App\Library\Snippets\MessageSnippetManager;
use App\Library\Website\WebsiteStarterDraftService;
use App\Models\AutomationWorkflow;
use App\Models\AutomationWorkflowVersion;
use App\Models\BookingType;
use App\Models\Business;
use App\Models\CrmPipeline;
use App\Models\CustomFieldDefinition;
use App\Models\DocumentTemplate;
use App\Models\Form;
use App\Models\GuidedSetupSession;
use App\Models\MessageSnippet;
use App\Models\SeoKeyword;
use App\Models\User;
use App\Models\Website;
use Illuminate\Support\Str;

/**
 * Quote form, appointment types, message templates, follow-up workflows, contract draft, FAQs, search phrases and
 * a website draft. Everything that could reach a customer is created switched off or as a draft.
 */
final class SalesSetup
{
    public function __construct(
        private readonly Ledger $ledger,
        private readonly SuggestionStore $suggestions,
        private readonly FormManager $forms,
        private readonly BookingTypeManager $bookingTypes,
        private readonly MessageSnippetManager $snippets,
        private readonly WorkflowDraftService $workflows,
        private readonly DocumentTemplateService $documents,
        private readonly SeoKeywordManager $keywords,
        private readonly WebsiteStarterDraftService $websites,
        private readonly CustomFieldDefinitionManager $customFields,
    ) {
    }

    public function quoteForm(User $actor, GuidedSetupSession $session, Business $business, Playbook $playbook): array
    {
        $created = $this->ledger->once($business, $session, 'form', 'quote',
            fn () => Form::query()->where('business_id', $business->id)->where('name', 'Request a quote')->first(),
            function () use ($actor, $business, $playbook) {
                $fields = [
                    ['key' => 'name', 'label' => 'Your name', 'type' => 'text', 'required' => true, 'contact_name' => true],
                    ['key' => 'email', 'label' => 'Email', 'type' => 'email', 'required' => true],
                    ['key' => 'phone', 'label' => 'Phone', 'type' => 'phone', 'required' => true],
                    ...$this->connectedQuestions($business, $playbook),
                ];
                $pipeline = CrmPipeline::query()->forBusiness($business)->whereNull('archived_at')->orderBy('position')->first();

                return $this->forms->create($business, [
                    'name' => 'Request a quote',
                    'intro' => 'Tell us a little about what you need.',
                    'submit_label' => 'Request a quote',
                    'fields' => $fields,
                    'create_opportunity' => $pipeline !== null,
                    'opportunity_pipeline_id' => $pipeline?->id,
                ], (int) $actor->id);
            });

        return StepResult::counted((int) $created, (int) ! $created, 'quote form', 'No quote form.');
    }

    /**
     * The industry's questions, each saving its answer to the matching contact field. A field the owner already
     * defined differently (another type, other choices) is left alone and the question simply isn't connected.
     *
     * @return list<array<string, mixed>>
     */
    private function connectedQuestions(Business $business, Playbook $playbook): array
    {
        return array_map(function (array $question) use ($business): array {
            $definition = $this->contactField($business, $question['maps_to'] ?? null);
            unset($question['maps_to']);

            if ($definition !== null && in_array($definition->type, FormFieldMapping::compatibleTypes($question['type']), true)) {
                $choices = array_map(fn (array $o) => mb_strtolower($o['label']), $definition->optionList());
                $missing = array_filter($question['options'] ?? [], fn (string $o) => ! in_array(mb_strtolower($o), $choices, true));

                if (! $definition->fieldType()->hasOptions() || $missing === []) {
                    $question['custom_field_uid'] = $definition->uid;
                }
            }

            return $question;
        }, $playbook->inquiry);
    }

    private function contactField(Business $business, ?string $label): ?CustomFieldDefinition
    {
        return $label === null ? null : $this->customFields->forBusiness($business)
            ->first(fn (CustomFieldDefinition $d) => mb_strtolower($d->label) === mb_strtolower($label));
    }

    /** "[[Venue]]" -> that field's merge token, or a plain bracketed blank when the Business has no such field. */
    private function merged(Business $business, string $text): string
    {
        return (string) preg_replace_callback('/\[\[([^\]]+)\]\]/', fn (array $m) => $this->contactField($business, $m[1])?->token() ?? '['.mb_strtolower($m[1]).']', $text);
    }

    public function appointmentTypes(User $actor, GuidedSetupSession $session, Business $business, Playbook $playbook): array
    {
        $location = $business->primaryLocation()->first();

        if ($location === null) {
            return StepResult::make(StepResult::NEEDS_INPUT, 'Add your location first; appointment types belong to a location.');
        }

        $created = $kept = 0;

        foreach ($playbook->appointments as $type) {
            $isNew = $this->ledger->once($business, $session, 'booking_type', Str::slug($type['name']),
                fn () => BookingType::query()->where('business_location_id', $location->id)->where('name', $type['name'])->first(),
                fn () => $this->bookingTypes->create($location, [
                    'name' => $type['name'],
                    'description' => $type['description'],
                    'duration_minutes' => $type['minutes'],
                    'is_active' => false,
                ], (int) $actor->id));
            $isNew ? $created++ : $kept++;
        }

        return StepResult::counted($created, $kept, 'appointment type', 'No appointment types for this kind of business.');
    }

    public function messageTemplates(User $actor, GuidedSetupSession $session, Business $business, Playbook $playbook): array
    {
        $created = $kept = 0;

        foreach ($playbook->messages as $message) {
            $isNew = $this->ledger->once($business, $session, 'snippet', $message['key'],
                fn () => MessageSnippet::query()->where('business_id', $business->id)->where('shortcut', $message['shortcut'])->first(),
                fn () => $this->snippets->create($business, [
                    'name' => $message['name'],
                    'shortcut' => $message['shortcut'],
                    'sms_enabled' => true,
                    'email_enabled' => true,
                    'sms_body' => $this->merged($business, $message['sms']),
                    'email_subject' => $message['subject'],
                    'email_body' => $this->merged($business, $message['email']),
                ], (int) $actor->id));
            $isNew ? $created++ : $kept++;
        }

        return StepResult::counted($created, $kept, 'message template', 'No message templates.');
    }

    /** The owner's own FAQs, saved as ready-to-insert replies. */
    public function faqs(User $actor, GuidedSetupSession $session, Business $business): array
    {
        $created = $kept = 0;

        foreach ($this->suggestions->accepted($session, 'faq')->take(20) as $row) {
            $question = trim((string) $row->value['question']);
            $answer = trim((string) $row->value['answer']);
            $key = substr(hash('sha256', mb_strtolower($question)), 0, 12);

            $isNew = $this->ledger->once($business, $session, 'faq', $key,
                fn () => MessageSnippet::query()->where('business_id', $business->id)->where('shortcut', 'faq-'.$key)->first(),
                fn () => $this->snippets->create($business, [
                    'name' => mb_substr('FAQ: '.$question, 0, 120),
                    'shortcut' => 'faq-'.$key,
                    'sms_enabled' => true,
                    'email_enabled' => true,
                    'sms_body' => mb_substr($answer, 0, 1000),
                    'email_subject' => mb_substr($question, 0, 150),
                    'email_body' => $answer,
                ], (int) $actor->id));
            $isNew ? $created++ : $kept++;
        }

        return StepResult::counted($created, $kept, 'FAQ answer', 'No FAQs found yet.');
    }

    /** Draft workflows only: publishing stays with the owner, in the workflow builder. */
    public function followUps(User $actor, GuidedSetupSession $session, Business $business): array
    {
        $formId = $this->ledger->recordId($business, 'form', 'quote');
        $created = $kept = 0;

        $definitions = [
            'new_inquiry' => ['New inquiry follow-up', WorkflowTriggerType::FormSubmitted, $formId === null ? [] : ['form_id' => $formId], [
                ['send_email', ['subject' => 'Thanks for contacting {{business.name}}', 'body' => "Hi {{contact.first_name}},\n\nThanks for reaching out. We have your request and will reply soon.\n\n{{business.name}}"]],
                ['wait', ['mode' => 'duration', 'amount' => 48, 'unit' => 'hours']],
                ['internal_notification', ['message' => $this->followUpReminder($business)]],
            ]],
            'won_thank_you' => ['Thank you after booking', WorkflowTriggerType::OpportunityWon, [], [
                ['send_email', ['subject' => 'You are booked with {{business.name}}', 'body' => "Hi {{contact.first_name}},\n\nThank you for booking with us.\n\n{{business.name}}"]],
            ]],
        ];

        foreach ($definitions as $key => [$name, $trigger, $config, $steps]) {
            if ($key === 'new_inquiry' && $formId === null) {
                continue;
            }

            $isNew = $this->ledger->once($business, $session, 'workflow', $key,
                fn () => AutomationWorkflow::query()->where('business_id', $business->id)->where('name', $name)->first(),
                function () use ($actor, $business, $name, $trigger, $config, $steps) {
                    $workflow = $this->workflows->createWorkflowWithDraft($business, $name, $trigger, (int) $actor->id);
                    $draft = AutomationWorkflowVersion::query()->where('workflow_id', $workflow->id)->where('state', WorkflowVersionState::Draft->value)->firstOrFail();
                    $definition = $draft->definition;
                    $definition['root']['config'] = array_merge($definition['root']['config'], $config);

                    $next = [];
                    foreach (array_reverse($steps) as [$type, $stepConfig]) {
                        $next = [['key' => (string) Str::uuid(), 'type' => $type, 'config' => $stepConfig, 'next' => $next]];
                    }
                    $definition['root']['next'] = $next;
                    $this->workflows->autosave($draft, $definition, (int) $draft->definition_revision);

                    return $workflow;
                });
            $isNew ? $created++ : $kept++;
        }

        return StepResult::counted($created, $kept, 'follow-up workflow draft', 'Follow-ups need the quote form first.');
    }

    private function followUpReminder(Business $business): string
    {
        $details = collect(['Event date', 'Wedding date', 'Preferred date', 'Venue'])
            ->map(fn (string $label) => ($field = $this->contactField($business, $label)) === null ? null : $label.': '.$field->token())
            ->filter()->implode(', ');

        return 'Follow up with {{contact.first_name}} if you have not heard back.'.($details === '' ? '' : ' '.$details);
    }

    /**
     * A service agreement template made only of the Business's own confirmed wording. Where the owner has not said,
     * the draft says so in brackets; no legal term is invented.
     */
    public function contractDraft(User $actor, GuidedSetupSession $session, Business $business): array
    {
        $created = $this->ledger->once($business, $session, 'contract', 'agreement',
            fn () => DocumentTemplate::query()->where('business_id', $business->id)->where('name', 'Service agreement (draft)')->first(),
            function () use ($actor, $session, $business) {
                $template = $this->documents->createBlank($business, 'Service agreement (draft)', DocumentTemplateType::Contract->value, $actor);

                return $this->documents->update($template, ['blocks' => $this->contractBlocks($session, $business)], (int) $template->lock_version, $business);
            });

        return StepResult::counted((int) $created, (int) ! $created, 'contract draft', 'No contract draft.');
    }

    /** @return list<array<string, mixed>> */
    public function contractBlocks(GuidedSetupSession $session, Business $business): array
    {
        $block = fn (string $id, string $type, array $data) => ['id' => $id, 'type' => $type, 'data' => $data];
        $text = fn (string $id, array $runs) => $block($id, 'text', ['align' => 'left', 'runs' => $runs]);
        $section = fn (string $id, string $title) => $block($id, 'section', ['title' => $title]);

        $deposit = $this->suggestions->accepted($session, 'policy.deposit')->first()?->value;
        $cancellation = $this->suggestions->accepted($session, 'policy.cancellation')->first()?->value['text'] ?? null;
        // Terms the owner saved on the payment form win over anything read from a website.
        $preferences = app(PaymentPreferences::class);
        $saved = $preferences->for($business);
        $cancellation = $saved?->cancellation_terms ?? $cancellation;

        $depositText = match (true) {
            $saved !== null => trim(implode(' ', array_filter([$preferences->sentence($saved), $saved->payment_terms, $saved->tax_note]))),
            $deposit === null => '[Say whether a deposit is required, how much, and when it is due.]',
            ($deposit['required'] ?? true) === false => 'No deposit is required.',
            isset($deposit['percent']) => "A deposit of {$deposit['percent']}% is required to confirm the booking. [Add when the balance is due and whether the deposit can be refunded.]",
            isset($deposit['amount_minor']) => 'A deposit of '.number_format($deposit['amount_minor'] / 100, 2).' '.$business->currency_code.' is required to confirm the booking. [Add when the balance is due and whether the deposit can be refunded.]',
            mb_strlen(trim((string) ($deposit['text'] ?? ''))) >= 12 => (string) $deposit['text'],
            default => 'A deposit is required to confirm the booking. [Say how much, when it is due and whether it can be refunded.]',
        };

        return [
            $block('gs-details', 'business_details', ['show' => ['name', 'phone', 'email', 'website']]),
            $block('gs-title', 'heading', ['level' => 1, 'align' => 'left', 'runs' => [['t' => 'Service agreement']]]),
            $text('gs-parties', [['t' => 'This agreement is between '], ['merge' => 'business.name'], ['t' => ' (the "Provider") and '], ['merge' => 'contact.full_name'], ['t' => ' (the "Client").']]),
            $section('gs-sec-services', '1. Services and price'),
            $block('gs-products', 'product_list', ['show_description' => true, 'show_quantity' => true]),
            $section('gs-sec-deposit', '2. Deposit and payment'),
            $text('gs-deposit', [['t' => mb_substr($depositText, 0, 1500)]]),
            $block('gs-payment', 'payment_terms', []),
            $section('gs-sec-cancel', '3. Changes and cancellation'),
            $text('gs-cancel', [['t' => mb_substr($cancellation ?? '[Add your cancellation and rescheduling terms.]', 0, 1500)]]),
            $section('gs-sec-other', '4. Other terms'),
            $text('gs-other', [['t' => '[Add any other terms that apply. Have a qualified professional check this agreement before you use it.]']]),
            $section('gs-sec-sign', 'Agreement'),
            $block('gs-sign', 'signature', ['label' => 'Client signature']),
        ];
    }

    public function searchPhrases(User $actor, GuidedSetupSession $session, Business $business, Playbook $playbook): array
    {
        $cities = $this->suggestions->accepted($session, 'area')->map(fn ($s) => $s->value['text'])->take(3)->values()->all();
        $location = $business->primaryLocation()->first();

        if ($cities === [] && $location?->city) {
            $cities = [$location->city];
        }

        if ($cities === []) {
            return StepResult::make(StepResult::NEEDS_INPUT, 'Search phrases need the cities you serve.');
        }

        // SEO only accepts phrases for a live Business.
        if ($business->status !== \App\Enums\Business\BusinessStatus::Active) {
            return StepResult::make(StepResult::NEEDS_INPUT, 'Search phrases are added once your business is active. Run setup again then.');
        }

        $created = $kept = 0;

        foreach (array_slice($playbook->keywordSeeds, 0, 3) as $seed) {
            foreach (array_slice($cities, 0, 2) as $city) {
                $phrase = str_replace('{city}', mb_strtolower($city), $seed);

                $isNew = $this->ledger->once($business, $session, 'keyword', Str::slug($phrase),
                    fn () => SeoKeyword::query()->where('business_id', $business->id)->where('phrase', $phrase)->first(),
                    fn () => $this->keywords->create((int) $actor->id, $business, $phrase));
                $isNew ? $created++ : $kept++;
            }
        }

        return StepResult::counted($created, $kept, 'search phrase', 'No search phrases.');
    }

    public function websiteDraft(GuidedSetupSession $session, Business $business): array
    {
        if ($session->answer('website_draft') !== true) {
            return StepResult::make(StepResult::SKIPPED, 'You did not ask for a website draft.');
        }

        $existed = Website::query()->where('business_id', $business->id)->first();
        if ($existed === null && $this->ledger->has($business, 'website', 'draft')) {
            return StepResult::make(StepResult::KEPT, 'You removed the website draft, so it was not made again.', 0, 1);
        }

        $website = $existed ?? $this->websites->create($business, (string) array_key_first(\App\Library\Website\WebsiteStarterDesigns::all()), null);
        $this->ledger->record($business, $session, 'website', 'draft', $website);

        return StepResult::counted((int) ($existed === null), (int) ($existed !== null), 'website draft', 'No website draft.');
    }
}
