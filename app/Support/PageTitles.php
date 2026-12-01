<?php

namespace App\Support;

use App\Models\Form;
use Illuminate\Http\Request;

/**
 * EA-7 (WCAG 2.4.2): every signed-in page names itself in the tab, the history and the screen reader's page list, instead of
 * all of them reading "Dot.Forms". Resolved from the route name so a page needs no edit of its own; a page that sets
 * its own title (a Livewire ->title(), or a title="" on <x-app-layout>) wins.
 */
class PageTitles
{
    private const BY_ROUTE = [
        'dashboard' => 'The desk',
        'dashboard.analytics' => 'Tallies',
        'notifications' => 'Notifications',
        'profile.show' => 'Account',
        'teams.show' => 'Company settings',
        'teams.create' => 'New company',
        'teams.forms' => 'The book',
        'teams.forms.templates' => 'Master templates',
        'teams.forms.ai-builder' => 'Set with AI',
        'teams.forms.people' => "Respondents' data",
        'teams.forms.builder' => 'The press',
        'teams.forms.submissions' => 'Copies',
        'teams.forms.ai-suggestions' => 'AI fields',
        'teams.forms.ai-analytics' => 'AI summary',
    ];

    public static function for(Request $request): ?string
    {
        $name = $request->route()?->getName();
        $title = $name !== null ? (self::BY_ROUTE[$name] ?? null) : null;

        if ($title === null) {
            return null;
        }

        // The press, the copies and the AI pages belong to one form: say which.
        $form = $request->route('form');
        if ($form instanceof Form && str_starts_with((string) $name, 'teams.forms.') && filled($form->title)) {
            return $title.' · '.$form->title;
        }

        return $title;
    }
}
