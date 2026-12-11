<?php

namespace App\Http\Controllers;

use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;

/**
 * Actionable workflows W1: an InfoDot process step links to /templates?template=<slug>. InfoDot does not know this
 * platform's company ids, so this opens the templates page of the company the person is working in, carrying the
 * template it names. Nothing is made until they press Use it; an unknown slug is dropped on the templates page.
 */
class CurrentCompanyTemplatesController extends Controller
{
    public function __invoke(Request $request): RedirectResponse
    {
        $team = $request->user()->currentTeam;
        abort_if($team === null, 404);

        $slug = $request->query('template');

        return redirect()->route('teams.forms.templates', ['team' => $team] + (is_string($slug) && $slug !== '' ? ['template' => $slug] : []));
    }
}
