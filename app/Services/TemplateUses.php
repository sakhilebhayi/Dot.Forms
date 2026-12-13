<?php

namespace App\Services;

use App\Models\FormTemplate;
use App\Models\Team;
use App\Models\User;
use App\Support\FormTemplates;
use Illuminate\Support\Facades\DB;

/**
 * "Recently used" on the templates page (connected template library T5): the built-in and company templates a person
 * last started a form from, per company. Re-read through what may still be offered, so a template since withdrawn or
 * removed drops out.
 */
class TemplateUses
{
    public const LIBRARY = 'library';

    public const COMPANY = 'company';

    public const SHOWN = 4;

    public function record(User $user, Team $team, string $kind, string $ref): void
    {
        DB::table('form_template_uses')->upsert(
            [['user_id' => $user->id, 'team_id' => $team->id, 'kind' => $kind, 'ref' => mb_substr($ref, 0, 120), 'used_at' => now()]],
            ['user_id', 'team_id', 'kind', 'ref'],
            ['used_at'],
        );
    }

    /**
     * @return list<array{kind: string, slug: string|null, template: array<string, mixed>|null, company: FormTemplate|null}>
     */
    public function recent(User $user, Team $team): array
    {
        $rows = DB::table('form_template_uses')->where('user_id', $user->id)->where('team_id', $team->id)
            ->orderByDesc('used_at')->orderByDesc('id')->limit(self::SHOWN * 3)->get(['kind', 'ref']);

        $company = FormTemplate::query()->where('team_id', $team->id)
            ->whereKey($rows->where('kind', self::COMPANY)->pluck('ref')->filter(fn ($ref) => ctype_digit((string) $ref))->map(fn ($ref) => (int) $ref)->all())
            ->get()->keyBy('id');

        $found = [];
        foreach ($rows as $row) {
            if ($row->kind === self::LIBRARY && ($template = FormTemplates::find((string) $row->ref)) !== null) {
                $found[] = ['kind' => self::LIBRARY, 'slug' => (string) $row->ref, 'template' => $template, 'company' => null];
            } elseif ($row->kind === self::COMPANY && ctype_digit((string) $row->ref) && $company->has((int) $row->ref)) {
                $found[] = ['kind' => self::COMPANY, 'slug' => null, 'template' => null, 'company' => $company->get((int) $row->ref)];
            }
            if (count($found) === self::SHOWN) {
                break;
            }
        }

        return $found;
    }
}
