<?php

namespace App\Livewire\Forms;

use App\Models\Form;
use App\Models\FormField;
use App\Models\FormSubmission;
use App\Notifications\NewFormSubmissionNotification;
use App\Services\ApprovalChainRunner;
use App\Services\FormFieldVisibilityEvaluator;
use App\Services\FormSubmissionIntegrationDispatcher;
use App\Services\PublicFormCache;
use App\Support\FieldTypes;
use App\Support\FormAvailability;
use App\Support\Formula;
use App\Support\HumanCheck;
use App\Support\RespondentFiles;
use App\Support\Retention;
use App\Support\SubmissionRecipients;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Support\Str;
use Livewire\Attributes\Layout;
use Livewire\Attributes\Locked;
use Livewire\Attributes\Validate;
use Livewire\Component;
use Livewire\WithFileUploads;

#[Layout('components.layouts.document')]
class PublicView extends Component
{
    use WithFileUploads;

    public Form $form;

    public array $answers = [];

    public array $uploads = [];

    #[Validate('nullable|string|max:0')]
    public string $website = '';

    /** Server-set when the page opens; locked so a client cannot fake the timing check (S-20). */
    #[Locked]
    public int $startedAt = 0;

    public bool $submitted = false;

    public bool $consentAccepted = false;

    /** The optional human check's answer (Cloudflare Turnstile), when the owner has switched it on. */
    public string $challengeToken = '';

    public ?int $submittedQuizScore = null;

    public ?int $submittedQuizMax = null;

    /** Set server-side at submit; printed on the respondent's receipt. */
    public ?string $receiptAt = null;

    /** Issued by the server per page: retrying the same submit never lodges a second copy. */
    #[Locked]
    public string $clientToken = '';

    /** The typed password while the form's gate holds (R-30 publishing controls). */
    #[Validate('nullable|string|max:255')]
    public string $accessPassword = '';

    #[Locked]
    public bool $isPreview = false;

    public function mount(string $slug): void
    {
        $preview = request()->boolean('preview');

        $this->form = app(PublicFormCache::class)->remember($slug, $preview, function () use ($preview, $slug) {
            // Public/preview lookups must resolve by slug regardless of the
            // viewer's own current team (an authenticated team member may be
            // viewing another team's published form, or previewing while a
            // different team is "current"), so bypass Form's team scope here.
            $query = Form::withoutTeamScope()->where('slug', $slug)->whereNull('archived_at');

            if (! $preview) {
                $query->where('is_published', true);
            }

            return $query->with(['fields' => fn ($fields) => $fields->orderBy('order')])->firstOrFail();
        });

        if ($preview) {
            abort_unless(Auth::check(), 403);
            // A cached preview can outlive its team (a cascade delete fires
            // no events); a form with no team is gone.
            $team = $this->form->team;
            abort_if($team === null, 404);

            Gate::authorize('canEditForm', $team);
        }

        $this->startedAt = now()->timestamp;
        $this->isPreview = $preview;
        $this->clientToken = (string) Str::uuid();

        if (! $preview) {
            Form::withoutTeamScope()->whereKey($this->form->getKey())->toBase()->increment('views_count');
        }

        foreach ($this->form->fields as $field) {
            $this->answers[$field->id] = null;
        }
    }

    /**
     * The password gate (R-30 publishing controls). Computed from the session and the
     * master's settings on every request — never from a client-writable property, so
     * tampering with the component's state cannot open the gate. A signed-in editor's
     * preview is exempt: they already read the master.
     */
    public function passwordSatisfied(): bool
    {
        $hash = $this->accessPasswordHash();

        if ($hash === '' || $this->isPreviewAuthorized()) {
            return true;
        }

        // The unlock is tied to the password it was earned with: changing or removing the password locks every session again.
        return hash_equals(hash('sha256', $hash), (string) session()->get('dotforms-unlocked-'.$this->form->id, ''));
    }

    /**
     * EA-2 (F-02, F-03): whether the form takes answers right now -- published, not
     * archived, inside its open and close dates, under its response limit -- read from
     * fresh database state, never the cached copy. Null when open; otherwise the reason
     * the document shows. A signed-in editor's preview always opens.
     */
    public function availabilityState(): ?string
    {
        if ($this->isPreviewAuthorized()) {
            return null;
        }

        return FormAvailability::state($this->form);
    }

    protected function accessPasswordHash(): string
    {
        return (string) data_get($this->form->settings, 'access_password_hash', '');
    }

    protected function isPreviewAuthorized(): bool
    {
        if (! $this->isPreview || ! Auth::check()) {
            return false;
        }

        $team = $this->form->team;

        return $team !== null && Gate::allows('canEditForm', $team);
    }

    public function unlock(): void
    {
        $limiterKey = 'form-unlock:'.$this->form->id.':'.request()->ip();

        if (RateLimiter::tooManyAttempts($limiterKey, 10)) {
            $this->addError('accessPassword', 'Too many attempts. Please wait a minute and try again.');

            return;
        }

        RateLimiter::hit($limiterKey, 60);

        $hash = $this->accessPasswordHash();

        if ($hash !== '' && Hash::check($this->accessPassword, $hash)) {
            session()->put('dotforms-unlocked-'.$this->form->id, hash('sha256', $this->accessPasswordHash()));
            $this->reset('accessPassword');

            return;
        }

        $this->addError('accessPassword', 'That is not the password for this form.');
    }

    /**
     * The funnel's "started" mark (R-30 analytics): called once from the browser on the
     * respondent's first input. The session flag keeps refreshes and repeat calls from
     * counting twice; previews never count.
     */
    public function markStarted(): void
    {
        $sessionKey = 'dotforms-started-'.$this->form->id;

        if ($this->isPreview || $this->submitted || session()->get($sessionKey, false)) {
            return;
        }

        if (! $this->passwordSatisfied() || $this->availabilityState() !== null) {
            return;
        }

        session()->put($sessionKey, true);
        Form::withoutTeamScope()->whereKey($this->form->getKey())->toBase()->increment('starts_count');
    }

    /**
     * Whether $field should currently be shown to the respondent, per its
     * visibility_rule (if any) evaluated against the answers given so far.
     * Called from the view for every field, and reused in submit()/rules()
     * so a hidden field's answer is neither validated nor recorded.
     */
    public function isFieldVisible(FormField $field): bool
    {
        // Only this form's own fields (S-16): any other id answers "no".
        if ((int) $field->form_id !== (int) $this->form->id) {
            return false;
        }

        return app(FormFieldVisibilityEvaluator::class)
            ->isVisible($field, $this->form->fields, $this->answers);
    }

    public function submit(): void
    {
        // The password gate is enforced here as well as at render: component
        // properties are client-writable, the session flag is not.
        if (! $this->passwordSatisfied()) {
            $this->addError('accessPassword', 'This form needs its password before it can be submitted.');

            return;
        }

        // A retried submit (flaky network, double tap) with the same browser token
        // is answered with the existing copy's receipt, never a duplicate.
        if (preg_match('/^[0-9a-fA-F-]{16,64}$/', $this->clientToken)) {
            /** @var FormSubmission|null $existing */
            $existing = $this->form->submissions()
                ->where('client_token', $this->clientToken)
                ->first();

            if ($existing) {
                $this->submitted = true;
                $this->receiptAt = $existing->submitted_at?->format('j M Y, H:i');
                [$this->submittedQuizScore, $this->submittedQuizMax] = [$existing->quiz_score, $existing->quiz_max_score];

                return;
            }
        }

        if (($reason = $this->availabilityState()) !== null) {
            $this->addError('website', FormAvailability::message($reason));

            return;
        }

        // Three limits (S-20): successful copies per form and address, ATTEMPTS per form and
        // address (a bot that only fails still gets stopped), and a ceiling per form per
        // hour across every address (a botnet), which the owner can raise in config.
        $limiterKey = 'form-submit:'.$this->form->id.':'.request()->ip();
        $attemptKey = 'form-attempt:'.$this->form->id.':'.request()->ip();
        $ceilingKey = 'form-ceiling:'.$this->form->id;
        $ceiling = (int) config('dotforms.forms.max_copies_per_hour', 300);

        if (RateLimiter::tooManyAttempts($limiterKey, 10) || RateLimiter::tooManyAttempts($attemptKey, 30)) {
            $this->addError('website', 'Too many submission attempts. Please try again later.');

            return;
        }

        if ($ceiling > 0 && RateLimiter::tooManyAttempts($ceilingKey, $ceiling)) {
            $this->addError('website', 'This form is receiving a lot of answers right now. Please try again in a little while.');

            return;
        }

        RateLimiter::hit($attemptKey, 60);

        if (! app(HumanCheck::class)->passes($this->challengeToken, request()->ip())) {
            $this->addError('challengeToken', 'Please complete the check that you are not a robot.');

            return;
        }

        $this->validate($this->rules());

        if ($this->website !== '') {
            $this->addError('website', 'Spam detected.');

            return;
        }

        $minSeconds = (int) config('dotforms.forms.min_submit_seconds', 2);

        if ((now()->timestamp - $this->startedAt) < $minSeconds) {
            $this->addError('website', 'Please wait a moment before submitting.');

            return;
        }

        if (($this->form->settings['consent_required'] ?? false) && ! $this->consentAccepted) {
            $this->addError('consentAccepted', 'Consent is required to submit this form.');

            return;
        }

        // Built from this form's own fields only (S-16): nothing else the client sent
        // under answers.* is ever stored or forwarded.
        $submissionData = [];
        foreach ($this->form->fields as $field) {
            $submissionData[$field->id] = $this->answers[$field->id] ?? null;
        }

        foreach ($this->form->fields as $field) {
            if (! $this->isFieldVisible($field)) {
                // A field hidden by conditional logic was never actually
                // shown to the respondent -- don't record whatever stale
                // value it happened to hold (e.g. from before its trigger
                // was answered).
                unset($submissionData[$field->id]);

                continue;
            }

            if (! FieldTypes::collectsAnswer($field->type)) {
                unset($submissionData[$field->id]);

                continue;
            }

            if ($field->type === 'hidden') {
                // The respondent never sees or edits this: the master's set
                // value is recorded, not whatever the client sent.
                $submissionData[$field->id] = $field->options['default_value'] ?? null;

                continue;
            }

            if ($field->type === 'signature' && filled($submissionData[$field->id] ?? null)) {
                $submissionData[$field->id] = $this->storeSignature((string) $submissionData[$field->id]);

                continue;
            }

            if ($field->type === 'file') {
                // Only a file the server itself stored, on the private disk (S-02, S-19).
                $submissionData[$field->id] = isset($this->uploads[$field->id])
                    ? RespondentFiles::store($this->uploads[$field->id], (int) $this->form->id)
                    : null;
            }
        }

        // Calculated fields (R-31): evaluated server-side from the other answers,
        // keyed by field_key — never from anything the client sent for them.
        $byKey = [];
        foreach ($this->form->fields as $field) {
            if (FieldTypes::collectsAnswer($field->type) && $field->type !== 'calculated') {
                $byKey[(string) ($field->options['field_key'] ?? '')] = $submissionData[$field->id] ?? null;
            }
        }
        foreach ($this->form->fields as $field) {
            if ($field->type === 'calculated') {
                $submissionData[$field->id] = $this->isFieldVisible($field)
                    ? Formula::evaluate($field->options['formula'] ?? null, $byKey)
                    : null;
            }
        }

        $attributes = [
            'form_id' => $this->form->id,
            'user_id' => Auth::id(),
            'data' => $submissionData,
            'submitted_at' => now(),
            'completion_seconds' => max(0, now()->timestamp - $this->startedAt),
            'quiz_score' => $this->quizScore($submissionData)[0],
            'quiz_max_score' => $this->quizScore($submissionData)[1],
            'ip_address' => request()->ip(),
            'user_agent' => request()->userAgent(),
            'client_token' => preg_match('/^[0-9a-fA-F-]{16,64}$/', $this->clientToken) ? $this->clientToken : null,
            // EA-3 (D-01): when, and to exactly which words, the respondent agreed.
            // (consent was already required above: reaching here with the box on means it was given)
            'consent_at' => ($this->form->settings['consent_required'] ?? false) ? now() : null,
            'consent_text' => ($this->form->settings['consent_required'] ?? false)
                ? mb_substr((string) ($this->form->settings['consent_label'] ?? 'I consent to processing my submitted data.'), 0, 255)
                : null,
        ];

        // The response limit is checked and the copy written in ONE transaction, with the
        // form row locked (an IMMEDIATE transaction on SQLite), so two last-second
        // respondents cannot both take the final place (F-02). A concurrent retry of the
        // same page hits the unique token and gets the existing receipt (F-08).
        try {
            $submission = DB::transaction(function () use ($attributes): ?FormSubmission {
                /** @var Form|null $fresh */
                $fresh = Form::withoutTeamScope()->whereKey($this->form->id)->lockForUpdate()->first();

                if (! $this->isPreviewAuthorized() && ($fresh === null || FormAvailability::state($fresh) !== null)) {
                    return null;
                }

                $copy = FormSubmission::query()->create($attributes);
                // Approval chains A2: the copy takes the form's chain as it stands now.
                app(ApprovalChainRunner::class)->start($copy);

                return $copy;
                // Again when MariaDB ended it to undo a deadlock: an answer is never lost to one.
            }, 3);
        } catch (UniqueConstraintViolationException) {
            $existing = $this->form->submissions()->where('client_token', $attributes['client_token'])->first();
            $this->submitted = true;
            $this->receiptAt = $existing?->submitted_at?->format('j M Y, H:i');
            [$this->submittedQuizScore, $this->submittedQuizMax] = [$existing?->quiz_score, $existing?->quiz_max_score];

            return;
        }

        if ($submission === null) {
            /** @var Form|null $fresh */
            $fresh = Form::withoutTeamScope()->find($this->form->id);
            $this->addError('website', FormAvailability::message($fresh ? (FormAvailability::state($fresh) ?? 'closed') : 'unpublished'));

            return;
        }

        [$this->submittedQuizScore, $this->submittedQuizMax] = $this->quizScore($submissionData);

        RateLimiter::hit($limiterKey, 60);
        RateLimiter::hit($ceilingKey, 3600);

        $this->form->loadMissing('user', 'fields');

        // EA-4 (E-02): the form's creator and its owners/editors (still in the company),
        // never muted ones; the company owner when nobody else is left.
        Notification::send(
            SubmissionRecipients::for($this->form),
            new NewFormSubmissionNotification($this->form, $submission)
        );

        // Approval chains A3: the first step's people hear that a copy waits for them.
        app(ApprovalChainRunner::class)->announce($this->form, $submission);

        app(FormSubmissionIntegrationDispatcher::class)->dispatch($this->form, $submission);

        // EA-3 (D-02/D-05): the form's retention period, applied as it is used.
        Retention::apply($this->form);

        $this->submitted = true;
        $this->receiptAt = $submission->submitted_at->format('j M Y, H:i');
        $this->reset('uploads', 'website', 'consentAccepted');
    }

    /**
     * What a respondent reads in an error: "The Your name field is required", not "The answers.24 field is required".
     *
     * @return array<string, string>
     */
    protected function validationAttributes(): array
    {
        $names = [];

        foreach ($this->form->fields as $field) {
            $names['answers.'.$field->id] = $field->label;
            $names['answers.'.$field->id.'.*'] = $field->label;
            $names['uploads.'.$field->id] = $field->label;
        }

        return $names;
    }

    /** @return array<string, string> */
    protected function messages(): array
    {
        return [
            'answers.*.required' => 'Please answer “:attribute”.',
            'answers.*.required_if' => 'Please answer “:attribute”.',
            'uploads.*.required' => 'Please add a file for “:attribute”.',
        ];
    }

    protected function rules(): array
    {
        $rules = [
            'website' => ['nullable', 'string', 'max:0'],
            'consentAccepted' => ['boolean'],
        ];

        foreach ($this->form->fields as $field) {
            // A field hidden by conditional logic can't be required --
            // the respondent has no way to fill in something they can't
            // see.
            if (! $this->isFieldVisible($field)) {
                if ($field->type === 'file') {
                    $rules['uploads.'.$field->id] = ['nullable'];
                } else {
                    $rules['answers.'.$field->id] = ['nullable'];
                }

                continue;
            }

            if (! FieldTypes::collectsAnswer($field->type)) {
                continue;
            }

            if ($field->type === 'file') {
                $required = in_array('required', $field->validation_rules ?? [], true);
                // An allow-list by CONTENT (S-02): documents, sheets and pictures only --
                // never html, svg, xml or scripts, whatever the file is called.
                $rules['uploads.'.$field->id] = [$required ? 'required' : 'nullable', 'file', 'max:10240', 'mimes:'.implode(',', RespondentFiles::EXTENSIONS)];

                continue;
            }

            // Every other type's rules live in the one registry the builder
            // stores from, so the two can never drift apart (R-30 Phase 2).
            foreach (FieldTypes::publicRules($field) as $key => $fieldRules) {
                $rules[$key] = $fieldRules;
            }
        }

        return $rules;
    }

    /**
     * The drawn signature arrives as a validated PNG data URL; it is decoded and
     * kept as a real image file beside the form's uploads, and the stored path is
     * what the submission records — never megabytes of base64 in the data column.
     */
    protected function storeSignature(string $dataUrl): ?string
    {
        $binary = base64_decode(substr($dataUrl, strlen('data:image/png;base64,')), true);

        if ($binary === false || $binary === '' || substr($binary, 1, 3) !== 'PNG') {
            return null;
        }

        return RespondentFiles::putSignature($binary, (int) $this->form->id);
    }

    /**
     * @return array{0:int|null,1:int|null}
     */
    protected function quizScore(array $submissionData): array
    {
        if (! ($this->form->settings['quiz_enabled'] ?? false)) {
            return [null, null];
        }

        $answerKey = $this->form->settings['quiz_answer_key'] ?? [];

        if (! is_array($answerKey) || $answerKey === []) {
            return [0, 0];
        }

        $score = 0;
        $max = count($answerKey);

        foreach ($answerKey as $fieldId => $expected) {
            $actual = $submissionData[(int) $fieldId] ?? null;

            if ((string) $actual === (string) $expected) {
                $score++;
            }
        }

        return [$score, $max];
    }

    #[Layout('components.layouts.document')]
    public function render()
    {
        // EA-4/EA-7 (U-02): the tab, history and screen readers name the form itself.
        return view('livewire.forms.public-view')->title($this->form->title.' · Dot.Forms');
    }
}
