<?php

namespace App\Support;

/**
 * The built-in master templates (R-30 Phase 3, brief §19): genuinely usable South African
 * business forms, not placeholders. Each field carries a symbolic `key` local to its
 * template; FormTemplateService remaps keys to fresh uuids when a template is used, so
 * visibility rules survive instantiation. A template may only use registry types.
 *
 * Every template carries the template standard (T1) under `standard`, the same shape as Dot.Sheet's: version, status,
 * owner, when it was reviewed and when it is due again, its jurisdiction, QA status, the InfoDot processes and journey
 * stages it serves, an optional notice shown with it, and whether it holds sample data (never). Only published
 * templates are offered or used: find() and published() leave the others out, and all() is for checking them.
 */
class FormTemplates
{
    public const PUBLISHED = 'published';

    /** What the standard holds, in order. */
    public const STANDARD = ['version', 'status', 'owner', 'reviewed_on', 'review_due_on', 'jurisdiction', 'qa_status', 'processes', 'stages', 'notice', 'sample_data'];

    public const JURISDICTIONS = ['ZA' => 'South Africa', 'any' => 'Any country'];

    public const STAGES = ['start', 'manage', 'grow'];

    /**
     * The templates that may be offered and used.
     *
     * @return array<string, array<string, mixed>> keyed by template slug
     */
    public static function published(): array
    {
        return array_filter(self::all(), fn (array $template) => ($template['standard']['status'] ?? null) === self::PUBLISHED);
    }

    /**
     * A published template by its slug.
     *
     * @return array<string, mixed>|null
     */
    public static function find(string $slug): ?array
    {
        return self::published()[$slug] ?? null;
    }

    /**
     * The published templates made for a journey stage (T5, "For your business"): those for that stage alone first, then
     * by name.
     *
     * @return array<string, array<string, mixed>> keyed by template slug
     */
    public static function forStage(string $stage, int $limit = 3): array
    {
        $found = array_filter(self::published(), fn (array $template) => in_array($stage, $template['standard']['stages'] ?? [], true));
        uksort($found, fn (string $a, string $b) => [count($found[$a]['standard']['stages']), $found[$a]['name']] <=> [count($found[$b]['standard']['stages']), $found[$b]['name']]);

        return array_slice($found, 0, $limit, preserve_keys: true);
    }

    /**
     * Every template, published or not.
     *
     * @return array<string, array<string, mixed>> keyed by template slug
     */
    public static function all(): array
    {
        return [
            'leave-application' => [
                'name' => 'Leave application',
                'group' => 'Human resources',
                'description' => 'Leave type, dates and the supporting note when it is sick leave.',
                'settings' => ['confirmation_message' => 'Your leave application is in — you will hear back once it has been decided.'],
                'standard' => [
                    'version' => '1.0',
                    'status' => 'published',
                    'owner' => 'InfoDot library',
                    'reviewed_on' => '2026-12-13',
                    'review_due_on' => '2027-12-13',
                    'jurisdiction' => 'ZA',
                    'qa_status' => 'tested',
                    'processes' => ['approving-and-recording-leave'],
                    'stages' => ['manage'],
                    'notice' => 'A starting point, not legal advice.',
                    'sample_data' => false,
                ],
                // Approval chains A4: suggested steps, people left blank (a template can't know them).
                'approval_steps' => ['Line manager', 'Owner'],
                'fields' => [
                    ['key' => 'name', 'type' => 'text', 'label' => 'Employee full name', 'required' => true],
                    ['key' => 'number', 'type' => 'text', 'label' => 'Employee number', 'placeholder' => 'As on your payslip'],
                    ['key' => 'type', 'type' => 'select', 'label' => 'Leave type', 'required' => true, 'choices' => ['Annual', 'Sick', 'Family responsibility', 'Maternity / parental', 'Unpaid']],
                    ['key' => 'from', 'type' => 'date', 'label' => 'First day of leave', 'required' => true],
                    ['key' => 'to', 'type' => 'date', 'label' => 'Last day of leave', 'required' => true],
                    ['key' => 'reason', 'type' => 'textarea', 'label' => 'Reason', 'helper' => 'A sentence is enough for annual leave.'],
                    ['key' => 'note', 'type' => 'file', 'label' => 'Doctor\'s note', 'helper' => 'Required for more than two consecutive sick days.',
                        'visibility' => ['logic' => 'all', 'rules' => [['trigger_field_key' => 'type', 'operator' => 'equals', 'value' => 'Sick']]]],
                ],
            ],

            'job-application' => [
                'name' => 'Job application',
                'group' => 'Human resources',
                'description' => 'Candidate details, the role, CV upload and POPIA consent, over two pages.',
                'settings' => ['consent_required' => false],
                'standard' => [
                    'version' => '1.0',
                    'status' => 'published',
                    'owner' => 'InfoDot library',
                    'reviewed_on' => '2026-12-13',
                    'review_due_on' => '2027-12-13',
                    'jurisdiction' => 'ZA',
                    'qa_status' => 'tested',
                    'processes' => ['hiring-and-onboarding-an-employee', 'writing-a-job-description-and-advert'],
                    'stages' => ['manage'],
                    'notice' => 'A starting point, not legal advice.',
                    'sample_data' => false,
                ],
                'fields' => [
                    ['key' => 'name', 'type' => 'text', 'label' => 'Full name', 'required' => true],
                    ['key' => 'email', 'type' => 'email', 'label' => 'Email address', 'required' => true],
                    ['key' => 'phone', 'type' => 'phone', 'label' => 'Phone number', 'required' => true],
                    ['key' => 'country', 'type' => 'country', 'label' => 'Country of residence', 'required' => true],
                    ['key' => 'brk', 'type' => 'page_break', 'label' => 'Page break'],
                    ['key' => 'role', 'type' => 'text', 'label' => 'Position applied for', 'required' => true],
                    ['key' => 'experience', 'type' => 'scale', 'label' => 'Years of relevant experience (0–10+)'],
                    ['key' => 'cv', 'type' => 'file', 'label' => 'CV (PDF)', 'required' => true],
                    ['key' => 'letter', 'type' => 'textarea', 'label' => 'Short motivation'],
                    ['key' => 'consent', 'type' => 'consent', 'label' => 'I consent to this information being processed for recruitment (POPIA)', 'required' => true],
                ],
            ],

            'employee-onboarding' => [
                'name' => 'Employee onboarding',
                'group' => 'Human resources',
                'description' => 'What payroll and IT need on day one, with banking details on their own page.',
                'settings' => [],
                'standard' => [
                    'version' => '1.0',
                    'status' => 'published',
                    'owner' => 'InfoDot library',
                    'reviewed_on' => '2026-12-13',
                    'review_due_on' => '2027-12-13',
                    'jurisdiction' => 'ZA',
                    'qa_status' => 'tested',
                    'processes' => ['hiring-and-onboarding-an-employee'],
                    'stages' => ['manage'],
                    'notice' => 'A starting point, not legal advice.',
                    'sample_data' => false,
                ],
                'fields' => [
                    ['key' => 'name', 'type' => 'text', 'label' => 'Full name', 'required' => true],
                    ['key' => 'id', 'type' => 'text', 'label' => 'ID / passport number', 'required' => true],
                    ['key' => 'start', 'type' => 'date', 'label' => 'Start date', 'required' => true],
                    ['key' => 'email', 'type' => 'email', 'label' => 'Personal email', 'required' => true],
                    ['key' => 'phone', 'type' => 'phone', 'label' => 'Phone number', 'required' => true],
                    ['key' => 'brk', 'type' => 'page_break', 'label' => 'Page break'],
                    ['key' => 'tax', 'type' => 'text', 'label' => 'SARS tax number'],
                    ['key' => 'bank', 'type' => 'select', 'label' => 'Bank', 'choices' => ['Absa', 'Capitec', 'FNB', 'Nedbank', 'Standard Bank', 'TymeBank', 'Other']],
                    ['key' => 'account', 'type' => 'text', 'label' => 'Account number'],
                    ['key' => 'shirt', 'type' => 'select', 'label' => 'Shirt size', 'choices' => ['S', 'M', 'L', 'XL', 'XXL']],
                    ['key' => 'consent', 'type' => 'consent', 'label' => 'I consent to this information being processed for employment administration', 'required' => true],
                ],
            ],

            'exit-interview' => [
                'name' => 'Exit interview',
                'group' => 'Human resources',
                'description' => 'Why people leave, what they would change, and whether they would return.',
                'settings' => [],
                'standard' => [
                    'version' => '1.0',
                    'status' => 'published',
                    'owner' => 'InfoDot library',
                    'reviewed_on' => '2026-12-13',
                    'review_due_on' => '2027-12-13',
                    'jurisdiction' => 'any',
                    'qa_status' => 'tested',
                    'processes' => ['when-an-employee-resigns-or-leaves'],
                    'stages' => ['manage'],
                    'notice' => null,
                    'sample_data' => false,
                ],
                'fields' => [
                    ['key' => 'role', 'type' => 'text', 'label' => 'Your role', 'required' => true],
                    ['key' => 'tenure', 'type' => 'select', 'label' => 'Time with the company', 'choices' => ['Under 1 year', '1–3 years', '3–5 years', 'Over 5 years']],
                    ['key' => 'reason', 'type' => 'multiselect', 'label' => 'Main reasons for leaving', 'choices' => ['Pay', 'Growth', 'Management', 'Workload', 'Relocation', 'Career change', 'Other']],
                    ['key' => 'rating', 'type' => 'rating', 'label' => 'Your overall experience here'],
                    ['key' => 'return', 'type' => 'yesno', 'label' => 'Would you work here again?'],
                    ['key' => 'why', 'type' => 'textarea', 'label' => 'What should change?',
                        'visibility' => ['logic' => 'any', 'rules' => [
                            ['trigger_field_key' => 'rating', 'operator' => 'less_than', 'value' => '4'],
                            ['trigger_field_key' => 'return', 'operator' => 'equals', 'value' => 'No'],
                        ]]],
                ],
            ],

            'training-evaluation' => [
                'name' => 'Training evaluation',
                'group' => 'Human resources',
                'description' => 'Was the course worth the day: content, trainer, usefulness.',
                'settings' => [],
                'standard' => [
                    'version' => '1.0',
                    'status' => 'published',
                    'owner' => 'InfoDot library',
                    'reviewed_on' => '2026-12-13',
                    'review_due_on' => '2027-12-13',
                    'jurisdiction' => 'any',
                    'qa_status' => 'tested',
                    'processes' => ['training-employees-and-keeping-training-records'],
                    'stages' => ['manage'],
                    'notice' => null,
                    'sample_data' => false,
                ],
                'fields' => [
                    ['key' => 'course', 'type' => 'text', 'label' => 'Course attended', 'required' => true],
                    ['key' => 'date', 'type' => 'date', 'label' => 'Date attended'],
                    ['key' => 'content', 'type' => 'rating', 'label' => 'Content quality', 'required' => true],
                    ['key' => 'trainer', 'type' => 'rating', 'label' => 'Trainer', 'required' => true],
                    ['key' => 'useful', 'type' => 'scale', 'label' => 'How useful will this be in your work?'],
                    ['key' => 'again', 'type' => 'yesno', 'label' => 'Should we run it again?'],
                    ['key' => 'comments', 'type' => 'textarea', 'label' => 'Comments'],
                ],
            ],

            'expense-claim' => [
                'name' => 'Expense claim',
                'group' => 'Finance',
                'description' => 'One expense per claim, with the slip attached and VAT split out.',
                'settings' => [],
                'standard' => [
                    'version' => '1.0',
                    'status' => 'published',
                    'owner' => 'InfoDot library',
                    'reviewed_on' => '2026-12-13',
                    'review_due_on' => '2027-12-13',
                    'jurisdiction' => 'any',
                    'qa_status' => 'tested',
                    'processes' => ['tracking-expenses-and-receipts', 'approving-and-paying-expense-claims'],
                    'stages' => ['start', 'manage'],
                    'notice' => null,
                    'sample_data' => false,
                ],
                // Approval chains A4: suggested steps, people left blank (a template can't know them).
                'approval_steps' => ['Line manager', 'Finance'],
                'fields' => [
                    ['key' => 'name', 'type' => 'text', 'label' => 'Claimant', 'required' => true],
                    ['key' => 'date', 'type' => 'date', 'label' => 'Date of expense', 'required' => true],
                    ['key' => 'category', 'type' => 'select', 'label' => 'Category', 'required' => true, 'choices' => ['Travel', 'Fuel', 'Accommodation', 'Meals', 'Stationery', 'Airtime / data', 'Other']],
                    ['key' => 'amount', 'type' => 'currency', 'label' => 'Amount (incl. VAT)', 'required' => true],
                    ['key' => 'vat', 'type' => 'yesno', 'label' => 'Is VAT shown on the slip?'],
                    ['key' => 'slip', 'type' => 'file', 'label' => 'Slip or invoice', 'required' => true],
                    ['key' => 'notes', 'type' => 'textarea', 'label' => 'What was it for?'],
                ],
            ],

            'purchase-request' => [
                'name' => 'Purchase request',
                'group' => 'Finance',
                'description' => 'What is needed, from whom, for how much — with a motivation above R10 000.',
                'settings' => [],
                'standard' => [
                    'version' => '1.0',
                    'status' => 'published',
                    'owner' => 'InfoDot library',
                    'reviewed_on' => '2026-12-13',
                    'review_due_on' => '2027-12-13',
                    'jurisdiction' => 'any',
                    'qa_status' => 'tested',
                    'processes' => ['buying-from-a-supplier'],
                    'stages' => ['manage'],
                    'notice' => null,
                    'sample_data' => false,
                ],
                // Approval chains A4: suggested steps, people left blank (a template can't know them).
                'approval_steps' => ['Line manager', 'Finance'],
                'fields' => [
                    ['key' => 'requester', 'type' => 'text', 'label' => 'Requested by', 'required' => true],
                    ['key' => 'item', 'type' => 'text', 'label' => 'Item or service', 'required' => true],
                    ['key' => 'supplier', 'type' => 'text', 'label' => 'Preferred supplier'],
                    ['key' => 'amount', 'type' => 'currency', 'label' => 'Estimated amount', 'required' => true],
                    ['key' => 'needed', 'type' => 'date', 'label' => 'Needed by'],
                    ['key' => 'motivation', 'type' => 'textarea', 'label' => 'Motivation', 'helper' => 'Required for amounts over R10 000.',
                        'visibility' => ['logic' => 'all', 'rules' => [['trigger_field_key' => 'amount', 'operator' => 'greater_than', 'value' => '10000']]]],
                    ['key' => 'quote', 'type' => 'file', 'label' => 'Quotation'],
                ],
            ],

            'incident-report' => [
                'name' => 'Incident report',
                'group' => 'Operations',
                'description' => 'What happened, where, injuries and photos — injury details only appear when needed.',
                'settings' => [],
                'standard' => [
                    'version' => '1.0',
                    'status' => 'published',
                    'owner' => 'InfoDot library',
                    'reviewed_on' => '2026-12-13',
                    'review_due_on' => '2027-12-13',
                    'jurisdiction' => 'any',
                    'qa_status' => 'tested',
                    'processes' => ['workplace-health-and-safety-basics'],
                    'stages' => ['manage'],
                    'notice' => null,
                    'sample_data' => false,
                ],
                'fields' => [
                    ['key' => 'reporter', 'type' => 'text', 'label' => 'Reported by', 'required' => true],
                    ['key' => 'when', 'type' => 'datetime', 'label' => 'When it happened', 'required' => true],
                    ['key' => 'where', 'type' => 'text', 'label' => 'Location / site', 'required' => true],
                    ['key' => 'severity', 'type' => 'select', 'label' => 'Severity', 'required' => true, 'choices' => ['Near miss', 'Minor', 'Serious', 'Critical']],
                    ['key' => 'injuries', 'type' => 'yesno', 'label' => 'Was anyone injured?', 'required' => true],
                    ['key' => 'injured', 'type' => 'textarea', 'label' => 'Who was injured, and how?', 'required' => true,
                        'visibility' => ['logic' => 'all', 'rules' => [['trigger_field_key' => 'injuries', 'operator' => 'equals', 'value' => 'Yes']]]],
                    ['key' => 'description', 'type' => 'textarea', 'label' => 'What happened?', 'required' => true],
                    ['key' => 'photo', 'type' => 'file', 'label' => 'Photo of the scene'],
                ],
            ],

            'site-inspection' => [
                'name' => 'Site inspection checklist',
                'group' => 'Operations',
                'description' => 'A walk-through with scores, findings and the inspector\'s signature.',
                'settings' => [],
                'standard' => [
                    'version' => '1.0',
                    'status' => 'published',
                    'owner' => 'InfoDot library',
                    'reviewed_on' => '2026-12-13',
                    'review_due_on' => '2027-12-13',
                    'jurisdiction' => 'any',
                    'qa_status' => 'tested',
                    'processes' => ['workplace-health-and-safety-basics'],
                    'stages' => ['manage'],
                    'notice' => null,
                    'sample_data' => false,
                ],
                'fields' => [
                    ['key' => 'site', 'type' => 'text', 'label' => 'Site', 'required' => true],
                    ['key' => 'inspector', 'type' => 'text', 'label' => 'Inspector', 'required' => true],
                    ['key' => 'date', 'type' => 'date', 'label' => 'Inspection date', 'required' => true],
                    ['key' => 'housekeeping', 'type' => 'rating', 'label' => 'Housekeeping', 'required' => true],
                    ['key' => 'ppe', 'type' => 'rating', 'label' => 'PPE compliance', 'required' => true],
                    ['key' => 'equipment', 'type' => 'rating', 'label' => 'Equipment condition', 'required' => true],
                    ['key' => 'brk', 'type' => 'page_break', 'label' => 'Page break'],
                    ['key' => 'findings', 'type' => 'textarea', 'label' => 'Findings and actions'],
                    ['key' => 'photos', 'type' => 'file', 'label' => 'Photos'],
                    ['key' => 'sign', 'type' => 'signature', 'label' => 'Inspector\'s signature', 'required' => true],
                ],
            ],

            'maintenance-request' => [
                'name' => 'Maintenance request',
                'group' => 'Operations',
                'description' => 'What is broken, where, and how urgently it is needed back.',
                'settings' => [],
                'standard' => [
                    'version' => '1.0',
                    'status' => 'published',
                    'owner' => 'InfoDot library',
                    'reviewed_on' => '2026-12-13',
                    'review_due_on' => '2027-12-13',
                    'jurisdiction' => 'any',
                    'qa_status' => 'tested',
                    'processes' => ['maintaining-equipment-and-vehicles'],
                    'stages' => ['manage'],
                    'notice' => null,
                    'sample_data' => false,
                ],
                'fields' => [
                    ['key' => 'requester', 'type' => 'text', 'label' => 'Reported by', 'required' => true],
                    ['key' => 'location', 'type' => 'text', 'label' => 'Location', 'required' => true],
                    ['key' => 'asset', 'type' => 'text', 'label' => 'Equipment / asset'],
                    ['key' => 'urgency', 'type' => 'select', 'label' => 'Urgency', 'required' => true, 'choices' => ['Can wait', 'This week', 'Today', 'Production is stopped']],
                    ['key' => 'problem', 'type' => 'textarea', 'label' => 'Describe the problem', 'required' => true],
                    ['key' => 'photo', 'type' => 'file', 'label' => 'Photo'],
                ],
            ],

            'equipment-inspection' => [
                'name' => 'Equipment inspection',
                'group' => 'Operations',
                'description' => 'Pre-use check: pass/fail items and what was found.',
                'settings' => [],
                'standard' => [
                    'version' => '1.0',
                    'status' => 'published',
                    'owner' => 'InfoDot library',
                    'reviewed_on' => '2026-12-13',
                    'review_due_on' => '2027-12-13',
                    'jurisdiction' => 'any',
                    'qa_status' => 'tested',
                    'processes' => ['maintaining-equipment-and-vehicles'],
                    'stages' => ['manage'],
                    'notice' => null,
                    'sample_data' => false,
                ],
                'fields' => [
                    ['key' => 'equipment', 'type' => 'text', 'label' => 'Equipment / plant number', 'required' => true],
                    ['key' => 'operator', 'type' => 'text', 'label' => 'Operator', 'required' => true],
                    ['key' => 'date', 'type' => 'date', 'label' => 'Date', 'required' => true],
                    ['key' => 'safe', 'type' => 'yesno', 'label' => 'Safe to operate?', 'required' => true],
                    ['key' => 'defects', 'type' => 'textarea', 'label' => 'Defects found', 'required' => true,
                        'visibility' => ['logic' => 'all', 'rules' => [['trigger_field_key' => 'safe', 'operator' => 'equals', 'value' => 'No']]]],
                    ['key' => 'hours', 'type' => 'number', 'label' => 'Hour / km reading'],
                    ['key' => 'sign', 'type' => 'signature', 'label' => 'Operator\'s signature'],
                ],
            ],

            'supplier-onboarding' => [
                'name' => 'Supplier onboarding',
                'group' => 'Business',
                'description' => 'Company details, CIPC registration and banking documents, over two pages.',
                'settings' => [],
                'standard' => [
                    'version' => '1.0',
                    'status' => 'published',
                    'owner' => 'InfoDot library',
                    'reviewed_on' => '2026-12-13',
                    'review_due_on' => '2027-12-13',
                    'jurisdiction' => 'ZA',
                    'qa_status' => 'tested',
                    'processes' => ['opening-an-account-with-a-supplier'],
                    'stages' => ['start'],
                    'notice' => null,
                    'sample_data' => false,
                ],
                'fields' => [
                    ['key' => 'company', 'type' => 'text', 'label' => 'Registered company name', 'required' => true],
                    ['key' => 'trading', 'type' => 'text', 'label' => 'Trading name'],
                    ['key' => 'reg', 'type' => 'text', 'label' => 'CIPC registration number', 'placeholder' => '2019/123456/07'],
                    ['key' => 'vat', 'type' => 'text', 'label' => 'VAT number'],
                    ['key' => 'contact', 'type' => 'text', 'label' => 'Contact person', 'required' => true],
                    ['key' => 'email', 'type' => 'email', 'label' => 'Email', 'required' => true],
                    ['key' => 'phone', 'type' => 'phone', 'label' => 'Phone', 'required' => true],
                    ['key' => 'brk', 'type' => 'page_break', 'label' => 'Page break'],
                    ['key' => 'bee', 'type' => 'select', 'label' => 'B-BBEE level', 'choices' => ['1', '2', '3', '4', '5', '6', '7', '8', 'Not rated']],
                    ['key' => 'regdoc', 'type' => 'file', 'label' => 'CIPC registration document'],
                    ['key' => 'bankletter', 'type' => 'file', 'label' => 'Bank confirmation letter'],
                    ['key' => 'taxclear', 'type' => 'file', 'label' => 'SARS tax clearance'],
                ],
            ],

            'customer-enquiry' => [
                'name' => 'Customer enquiry',
                'group' => 'Business',
                'description' => 'A short way in: who they are, what they need, how to reach them.',
                'settings' => [],
                'standard' => [
                    'version' => '1.0',
                    'status' => 'published',
                    'owner' => 'InfoDot library',
                    'reviewed_on' => '2026-12-13',
                    'review_due_on' => '2027-12-13',
                    'jurisdiction' => 'any',
                    'qa_status' => 'tested',
                    'processes' => ['answering-a-customer-enquiry'],
                    'stages' => ['start'],
                    'notice' => null,
                    'sample_data' => false,
                ],
                'fields' => [
                    ['key' => 'name', 'type' => 'text', 'label' => 'Your name', 'required' => true],
                    ['key' => 'email', 'type' => 'email', 'label' => 'Email', 'required' => true],
                    ['key' => 'phone', 'type' => 'phone', 'label' => 'Phone'],
                    ['key' => 'about', 'type' => 'select', 'label' => 'What is this about?', 'choices' => ['A quote', 'An order', 'Support', 'Something else']],
                    ['key' => 'message', 'type' => 'textarea', 'label' => 'How can we help?', 'required' => true],
                ],
            ],

            'client-satisfaction' => [
                'name' => 'Client satisfaction survey',
                'group' => 'Business',
                'description' => 'Rating, likelihood to recommend, and the follow-up question only unhappy clients see.',
                'settings' => [],
                'standard' => [
                    'version' => '1.0',
                    'status' => 'published',
                    'owner' => 'InfoDot library',
                    'reviewed_on' => '2026-12-13',
                    'review_due_on' => '2027-12-13',
                    'jurisdiction' => 'any',
                    'qa_status' => 'tested',
                    'processes' => ['collecting-and-acting-on-customer-feedback'],
                    'stages' => ['manage'],
                    'notice' => null,
                    'sample_data' => false,
                ],
                'fields' => [
                    ['key' => 'service', 'type' => 'rating', 'label' => 'How was the service?', 'required' => true],
                    ['key' => 'recommend', 'type' => 'scale', 'label' => 'How likely are you to recommend us? (0–10)', 'required' => true],
                    ['key' => 'gone-wrong', 'type' => 'textarea', 'label' => 'What went wrong?',
                        'visibility' => ['logic' => 'any', 'rules' => [
                            ['trigger_field_key' => 'service', 'operator' => 'less_than', 'value' => '4'],
                            ['trigger_field_key' => 'recommend', 'operator' => 'less_than', 'value' => '7'],
                        ]]],
                    ['key' => 'best', 'type' => 'textarea', 'label' => 'What did we do well?'],
                    ['key' => 'contact', 'type' => 'yesno', 'label' => 'May we contact you about your feedback?'],
                ],
            ],

            'quotation-request' => [
                'name' => 'Quotation request',
                'group' => 'Business',
                'description' => 'What the client needs priced, by when, and where to send it.',
                'settings' => [],
                'standard' => [
                    'version' => '1.0',
                    'status' => 'published',
                    'owner' => 'InfoDot library',
                    'reviewed_on' => '2026-12-13',
                    'review_due_on' => '2027-12-13',
                    'jurisdiction' => 'any',
                    'qa_status' => 'tested',
                    'processes' => ['writing-and-sending-a-quote'],
                    'stages' => ['start'],
                    'notice' => null,
                    'sample_data' => false,
                ],
                'fields' => [
                    ['key' => 'company', 'type' => 'text', 'label' => 'Company / name', 'required' => true],
                    ['key' => 'email', 'type' => 'email', 'label' => 'Email for the quote', 'required' => true],
                    ['key' => 'phone', 'type' => 'phone', 'label' => 'Phone'],
                    ['key' => 'needs', 'type' => 'textarea', 'label' => 'What do you need quoted?', 'required' => true],
                    ['key' => 'budget', 'type' => 'currency', 'label' => 'Budget, if you have one'],
                    ['key' => 'by', 'type' => 'date', 'label' => 'Needed by'],
                ],
            ],

            'customer-complaint' => [
                'name' => 'Customer complaint',
                'group' => 'Business',
                'description' => 'What went wrong, the order it relates to and what the customer would like done, logged the day it comes in.',
                'settings' => ['confirmation_message' => 'Thank you. Your complaint is logged and we will come back to you with a first answer.'],
                'standard' => [
                    'version' => '1.0',
                    'status' => 'published',
                    'owner' => 'InfoDot library',
                    'reviewed_on' => '2026-12-13',
                    'review_due_on' => '2027-12-13',
                    'jurisdiction' => 'any',
                    'qa_status' => 'tested',
                    'processes' => ['handling-a-customer-complaint'],
                    'stages' => ['start'],
                    'notice' => null,
                    'sample_data' => false,
                ],
                'fields' => [
                    ['key' => 'name', 'type' => 'text', 'label' => 'Your name', 'required' => true],
                    ['key' => 'email', 'type' => 'email', 'label' => 'Email address', 'required' => true],
                    ['key' => 'phone', 'type' => 'phone', 'label' => 'Phone number', 'helper' => 'If you would rather we phone you.'],
                    ['key' => 'reference', 'type' => 'text', 'label' => 'Order, invoice or account number', 'placeholder' => 'If you have one'],
                    ['key' => 'date', 'type' => 'date', 'label' => 'When did it happen?'],
                    ['key' => 'about', 'type' => 'select', 'label' => 'What is it about?', 'required' => true, 'choices' => ['A product', 'A service', 'A delivery', 'An invoice or payment', 'How we treated you', 'Something else']],
                    ['key' => 'what', 'type' => 'textarea', 'label' => 'What went wrong?', 'required' => true, 'helper' => 'In your own words. Include anything you have already tried.'],
                    ['key' => 'wants', 'type' => 'select', 'label' => 'What would you like us to do?', 'required' => true, 'choices' => ['Repair or redo it', 'Replace it', 'Refund me', 'Explain what happened', 'Something else']],
                    ['key' => 'wants_other', 'type' => 'text', 'label' => 'Tell us what you would like',
                        'visibility' => ['logic' => 'all', 'rules' => [['trigger_field_key' => 'wants', 'operator' => 'equals', 'value' => 'Something else']]]],
                    ['key' => 'evidence', 'type' => 'file', 'label' => 'Photo or document', 'helper' => 'A photo of the problem, a slip or an email, if you have one.'],
                    ['key' => 'contact', 'type' => 'radio', 'label' => 'How should we reply?', 'choices' => ['Email', 'Phone']],
                    ['key' => 'consent', 'type' => 'consent', 'label' => 'I agree that you may use these details to look into and answer my complaint', 'required' => true],
                ],
            ],

            'returns-refund-request' => [
                'name' => 'Returns and refunds request',
                'group' => 'Business',
                'description' => 'The item, proof of purchase, why it is coming back and the remedy asked for, with the consumer\'s choice when goods are faulty.',
                'settings' => ['confirmation_message' => 'Thank you. We have your return request and will tell you what happens next.'],
                'standard' => [
                    'version' => '1.0',
                    'status' => 'published',
                    'owner' => 'InfoDot library',
                    'reviewed_on' => '2026-12-13',
                    'review_due_on' => '2027-12-13',
                    'jurisdiction' => 'ZA',
                    'qa_status' => 'tested',
                    'processes' => ['handling-returns-and-refunds'],
                    'stages' => ['manage'],
                    'notice' => 'A starting point, not legal advice.',
                    'sample_data' => false,
                ],
                'fields' => [
                    ['key' => 'name', 'type' => 'text', 'label' => 'Your name', 'required' => true],
                    ['key' => 'email', 'type' => 'email', 'label' => 'Email address', 'required' => true],
                    ['key' => 'phone', 'type' => 'phone', 'label' => 'Phone number'],
                    ['key' => 'reference', 'type' => 'text', 'label' => 'Order or invoice number', 'required' => true],
                    ['key' => 'bought', 'type' => 'date', 'label' => 'Date of purchase', 'required' => true],
                    ['key' => 'item', 'type' => 'text', 'label' => 'Item being returned', 'required' => true],
                    ['key' => 'proof', 'type' => 'file', 'label' => 'Proof of purchase', 'helper' => 'A slip, invoice or order email.'],
                    ['key' => 'brk', 'type' => 'page_break', 'label' => 'Page break'],
                    ['key' => 'reason', 'type' => 'select', 'label' => 'Why is it coming back?', 'required' => true, 'choices' => ['It is faulty or broken', 'It is not what was described or ordered', 'Bought online or by phone, and changed my mind', 'Changed my mind (bought in store)', 'Something else']],
                    ['key' => 'fault', 'type' => 'textarea', 'label' => 'Describe the fault', 'required' => true,
                        'visibility' => ['logic' => 'all', 'rules' => [['trigger_field_key' => 'reason', 'operator' => 'equals', 'value' => 'It is faulty or broken']]]],
                    ['key' => 'remedy', 'type' => 'select', 'label' => 'What would you like?', 'required' => true, 'choices' => ['Repair', 'Replacement', 'Refund', 'Exchange for something else', 'Credit note']],
                    ['key' => 'photo', 'type' => 'file', 'label' => 'Photo of the item', 'helper' => 'Helpful when it is damaged.'],
                    ['key' => 'details', 'type' => 'textarea', 'label' => 'Anything else we should know?'],
                    ['key' => 'consent', 'type' => 'consent', 'label' => 'I agree that you may use these details to handle my return', 'required' => true],
                ],
            ],

            'event-registration' => [
                'name' => 'Event registration',
                'group' => 'Business',
                'description' => 'Who is coming, how many seats each person needs, and dietary requirements.',
                'settings' => [],
                'standard' => [
                    'version' => '1.0',
                    'status' => 'published',
                    'owner' => 'InfoDot library',
                    'reviewed_on' => '2026-12-13',
                    'review_due_on' => '2027-12-13',
                    'jurisdiction' => 'any',
                    'qa_status' => 'tested',
                    'processes' => [],
                    'stages' => [],
                    'notice' => null,
                    'sample_data' => false,
                ],
                'fields' => [
                    ['key' => 'name', 'type' => 'text', 'label' => 'Full name', 'required' => true],
                    ['key' => 'email', 'type' => 'email', 'label' => 'Email', 'required' => true],
                    ['key' => 'seats', 'type' => 'select', 'label' => 'Seats needed', 'required' => true, 'choices' => ['1', '2', '3', '4', '5', '6', '7', '8', '9', '10'],
                        'helper' => 'For a group of more than 10, contact us and we will arrange it.'],
                    ['key' => 'diet', 'type' => 'multiselect', 'label' => 'Dietary requirements', 'choices' => ['None', 'Vegetarian', 'Vegan', 'Halaal', 'Kosher', 'Gluten-free']],
                    ['key' => 'notes', 'type' => 'textarea', 'label' => 'Anything we should know?'],
                ],
            ],

            'order-form' => [
                'name' => 'Order form',
                'group' => 'Business',
                'description' => 'What the customer wants, by when, delivered or collected, and how they will pay. You confirm the price before anything is charged.',
                'settings' => ['confirmation_message' => 'Thank you. We have your order and will confirm the price and the delivery date before we go ahead.'],
                'standard' => [
                    'version' => '1.0',
                    'status' => 'published',
                    'owner' => 'InfoDot library',
                    'reviewed_on' => '2026-12-14',
                    'review_due_on' => '2027-12-14',
                    'jurisdiction' => 'any',
                    'qa_status' => 'tested',
                    'processes' => ['taking-and-fulfilling-a-customer-order'],
                    'stages' => ['manage'],
                    'notice' => null,
                    'sample_data' => false,
                ],
                'fields' => [
                    ['key' => 'name', 'type' => 'text', 'label' => 'Your name', 'required' => true],
                    ['key' => 'business', 'type' => 'text', 'label' => 'Business name', 'helper' => 'If you are ordering for a business.'],
                    ['key' => 'email', 'type' => 'email', 'label' => 'Email address', 'required' => true],
                    ['key' => 'phone', 'type' => 'phone', 'label' => 'Phone number', 'required' => true],
                    ['key' => 'brk', 'type' => 'page_break', 'label' => 'Page break'],
                    ['key' => 'items', 'type' => 'textarea', 'label' => 'What would you like to order?', 'required' => true,
                        'helper' => 'One item per line, with the quantity. For example: 3 x 5 litre white paint.'],
                    ['key' => 'quote', 'type' => 'text', 'label' => 'Quote number', 'helper' => 'If we sent you a quote.'],
                    ['key' => 'needed', 'type' => 'date', 'label' => 'Needed by'],
                    ['key' => 'handover', 'type' => 'radio', 'label' => 'Delivery or collection?', 'required' => true, 'choices' => ['Deliver it to me', 'I will collect it']],
                    ['key' => 'address', 'type' => 'address', 'label' => 'Delivery address', 'required' => true,
                        'visibility' => ['logic' => 'all', 'rules' => [['trigger_field_key' => 'handover', 'operator' => 'equals', 'value' => 'Deliver it to me']]]],
                    ['key' => 'pay', 'type' => 'select', 'label' => 'How would you like to pay?', 'required' => true, 'choices' => ['EFT before delivery or collection', 'Card on delivery or collection', 'Cash on collection', 'On my account with you']],
                    ['key' => 'notes', 'type' => 'textarea', 'label' => 'Anything else we should know?'],
                    ['key' => 'consent', 'type' => 'consent', 'label' => 'I agree that you may use these details to process and deliver my order', 'required' => true],
                ],
            ],

            'marketing-permission' => [
                'name' => 'Marketing permission',
                'group' => 'Business',
                'description' => 'Choose what you want to hear about from us, and how. We send nothing unless you say yes.',
                'settings' => ['confirmation_message' => 'Thank you. We will only send what you chose, and every message will say how to stop.'],
                'standard' => [
                    'version' => '1.0',
                    'status' => 'published',
                    'owner' => 'InfoDot library',
                    'reviewed_on' => '2026-12-28',
                    'review_due_on' => '2027-12-28',
                    'jurisdiction' => 'ZA',
                    'qa_status' => 'tested',
                    'processes' => ['asking-permission-to-send-marketing-messages', 'winning-customers-on-whatsapp'],
                    'stages' => ['grow'],
                    'notice' => 'A starting point, not legal advice.',
                    'sample_data' => false,
                ],
                'fields' => [
                    ['key' => 'name', 'type' => 'text', 'label' => 'Your full name', 'required' => true],
                    ['key' => 'business', 'type' => 'text', 'label' => 'Your business', 'helper' => 'If you are asking for a business.'],
                    ['key' => 'about', 'type' => 'textarea', 'label' => 'Which of our goods or services would you like to hear about?', 'required' => true],
                    ['key' => 'how', 'type' => 'multiselect', 'label' => 'How may we send it?', 'required' => true, 'choices' => ['Email', 'SMS', 'WhatsApp']],
                    ['key' => 'email', 'type' => 'email', 'label' => 'Email address', 'required' => true,
                        'visibility' => ['logic' => 'all', 'rules' => [['trigger_field_key' => 'how', 'operator' => 'contains', 'value' => 'Email']]]],
                    ['key' => 'phone', 'type' => 'phone', 'label' => 'Cellphone number', 'required' => true,
                        'visibility' => ['logic' => 'any', 'rules' => [
                            ['trigger_field_key' => 'how', 'operator' => 'contains', 'value' => 'SMS'],
                            ['trigger_field_key' => 'how', 'operator' => 'contains', 'value' => 'WhatsApp'],
                        ]]],
                    ['key' => 'consent', 'type' => 'consent', 'label' => 'I agree that you may send me marketing about what I wrote above, only in the ways I chose. I can stop it at any time, at no cost', 'required' => true],
                ],
            ],

            'business-registration-details' => [
                'name' => 'Business registration details',
                'group' => 'Business',
                'description' => 'A business customer\'s registered name, CIPC number, tax and VAT numbers, addresses and accounts contact, with the documents to check them against.',
                'settings' => ['confirmation_message' => 'Thank you. We have your business details and will let you know once your account is set up.'],
                'standard' => [
                    'version' => '1.0',
                    'status' => 'published',
                    'owner' => 'InfoDot library',
                    'reviewed_on' => '2026-12-14',
                    'review_due_on' => '2027-12-14',
                    'jurisdiction' => 'ZA',
                    'qa_status' => 'tested',
                    'processes' => ['taking-on-a-new-customer', 'keeping-customer-records-up-to-date'],
                    'stages' => ['manage'],
                    'notice' => null,
                    'sample_data' => false,
                ],
                'fields' => [
                    ['key' => 'registered', 'type' => 'text', 'label' => 'Registered name', 'required' => true, 'helper' => 'Exactly as on the CIPC registration certificate.'],
                    ['key' => 'trading', 'type' => 'text', 'label' => 'Trading name', 'helper' => 'If you trade under a different name.'],
                    ['key' => 'entity', 'type' => 'select', 'label' => 'Type of business', 'required' => true, 'choices' => ['Private company (Pty) Ltd', 'Public company', 'Personal liability company (Inc)', 'Non-profit company (NPC)', 'Close corporation (CC)', 'Sole proprietor', 'Partnership', 'Trust', 'Co-operative', 'Other']],
                    ['key' => 'reg', 'type' => 'text', 'label' => 'CIPC registration number', 'placeholder' => '2019/123456/07',
                        'visibility' => ['logic' => 'all', 'rules' => [['trigger_field_key' => 'entity', 'operator' => 'not_equals', 'value' => 'Sole proprietor']]]],
                    ['key' => 'vatreg', 'type' => 'yesno', 'label' => 'Is the business registered for VAT?', 'required' => true],
                    ['key' => 'vat', 'type' => 'text', 'label' => 'VAT number', 'required' => true, 'placeholder' => '4xxxxxxxxx',
                        'visibility' => ['logic' => 'all', 'rules' => [['trigger_field_key' => 'vatreg', 'operator' => 'equals', 'value' => 'Yes']]]],
                    ['key' => 'tax', 'type' => 'text', 'label' => 'Income tax reference number'],
                    ['key' => 'brk', 'type' => 'page_break', 'label' => 'Page break'],
                    ['key' => 'physical', 'type' => 'address', 'label' => 'Physical address', 'required' => true],
                    ['key' => 'postal', 'type' => 'textarea', 'label' => 'Postal address', 'helper' => 'Only if it is different from the physical address.'],
                    ['key' => 'contact', 'type' => 'text', 'label' => 'Main contact person', 'required' => true],
                    ['key' => 'role', 'type' => 'text', 'label' => 'Their role', 'placeholder' => 'Owner, director, buyer'],
                    ['key' => 'email', 'type' => 'email', 'label' => 'Email address', 'required' => true],
                    ['key' => 'phone', 'type' => 'phone', 'label' => 'Phone number', 'required' => true],
                    ['key' => 'accounts', 'type' => 'email', 'label' => 'Email for invoices and statements', 'helper' => 'If invoices should go somewhere else.'],
                    ['key' => 'brk2', 'type' => 'page_break', 'label' => 'Page break'],
                    ['key' => 'regdoc', 'type' => 'file', 'label' => 'CIPC registration certificate',
                        'visibility' => ['logic' => 'all', 'rules' => [['trigger_field_key' => 'entity', 'operator' => 'not_equals', 'value' => 'Sole proprietor']]]],
                    ['key' => 'vatdoc', 'type' => 'file', 'label' => 'VAT registration notice',
                        'visibility' => ['logic' => 'all', 'rules' => [['trigger_field_key' => 'vatreg', 'operator' => 'equals', 'value' => 'Yes']]]],
                    ['key' => 'address_proof', 'type' => 'file', 'label' => 'Proof of business address', 'helper' => 'A utility bill or lease, not older than three months.'],
                    ['key' => 'consent', 'type' => 'consent', 'label' => 'I confirm these details are correct and agree that you may use them to open and run our account', 'required' => true],
                ],
            ],
        ];
    }
}
