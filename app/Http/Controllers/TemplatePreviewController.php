<?php

namespace App\Http\Controllers;

use App\Models\FormTemplate;
use App\Models\Team;
use App\Services\FormTemplateService;
use App\Services\TemplatePreview;
use App\Services\TemplateUses;
use App\Support\FormTemplates;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Support\Facades\Gate;

/**
 * A template shown as the form it makes (connected template library T5), before anything is made. A built-in by its
 * slug (published only); a company's own by its id, found only inside the company in the address.
 */
class TemplatePreviewController extends Controller
{
    public function library(Team $team, string $slug, TemplatePreview $preview): Response
    {
        Gate::authorize('view', $team);
        $template = FormTemplates::find($slug);
        abort_if($template === null, 404);

        return $this->show($team, $template, $preview, ['slug' => $slug]);
    }

    public function company(Team $team, int $template, TemplatePreview $preview): Response
    {
        Gate::authorize('view', $team);
        $found = FormTemplate::query()->where('team_id', $team->id)->findOrFail($template);

        return $this->show($team, ['name' => $found->name, 'description' => $found->description, 'fields' => $found->payload['fields'] ?? [], 'standard' => []] + (array) $found->payload, $preview, ['company' => $found]);
    }

    /** "Start from it" on the preview of a built-in: a draft, opened in the press. Nothing is published. */
    public function useLibrary(Request $request, Team $team, string $slug, FormTemplateService $templates, TemplateUses $uses): RedirectResponse
    {
        Gate::authorize('canCreateForm', $team);
        $template = FormTemplates::find($slug);
        abort_if($template === null, 404);

        $form = $templates->instantiate($template, $team, $request->user());
        $uses->record($request->user(), $team, TemplateUses::LIBRARY, $slug);

        return redirect()->route('teams.forms.builder', ['team' => $team, 'form' => $form])
            ->with('status', 'Drafted from the "'.$template['name'].'" template — set it, then publish.');
    }

    /** "Start from it" on the preview of a company's own template. */
    public function useCompany(Request $request, Team $team, int $template, FormTemplateService $templates, TemplateUses $uses): RedirectResponse
    {
        Gate::authorize('canCreateForm', $team);
        $found = FormTemplate::query()->where('team_id', $team->id)->findOrFail($template);

        $form = $templates->instantiate($found->payload, $team, $request->user());
        $uses->record($request->user(), $team, TemplateUses::COMPANY, (string) $found->id);

        return redirect()->route('teams.forms.builder', ['team' => $team, 'form' => $form])
            ->with('status', 'Drafted from your "'.$found->name.'" template.');
    }

    /**
     * @param  array<string, mixed>  $template
     * @param  array<string, mixed>  $which
     */
    private function show(Team $team, array $template, TemplatePreview $preview, array $which): Response
    {
        return response()->view('forms.template-preview', [
            'team' => $team,
            'template' => $template,
            'fields' => $preview->fields($template),
            'canUse' => Gate::allows('canCreateForm', $team),
        ] + $which)->header('Cache-Control', 'private, no-store');
    }
}
