<?php

use App\Http\Controllers\Auth\EcosystemAuthController;
use App\Http\Controllers\CspReportController;
use App\Http\Controllers\CurrentCompanyTemplatesController;
use App\Http\Controllers\DashboardController;
use App\Http\Controllers\FormExportDownloadController;
use App\Http\Controllers\GuardianHealthController;
use App\Http\Controllers\NotificationMuteController;
use App\Http\Controllers\RespondentFileController;
use App\Http\Controllers\SchedulerProbeController;
use App\Http\Controllers\StartFormController;
use App\Http\Controllers\TemplatePreviewController;
use App\Http\Middleware\AllowFormEmbedding;
use App\Http\Middleware\AuthenticateGuardian;
use App\Http\Middleware\EnsureCompanyEntitled;
use App\Http\Middleware\FollowBusinessContext;
use App\Livewire\Dashboard\Analytics as DashboardAnalytics;
use App\Livewire\Forms\AiAnalytics;
use App\Livewire\Forms\AiBuilder;
use App\Livewire\Forms\AiFieldSuggestion;
use App\Livewire\Forms\Builder;
use App\Livewire\Forms\People;
use App\Livewire\Forms\PublicView;
use App\Livewire\Forms\Submissions;
use App\Livewire\Forms\Templates;
use App\Livewire\Notifications;
use App\Models\Team;
use App\Support\CentralSignIn;
use Illuminate\Foundation\Http\Middleware\PreventRequestForgery;
use Illuminate\Session\Middleware\StartSession;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\Route;
use Illuminate\Support\Str;
use Illuminate\View\Middleware\ShareErrorsFromSession;
use Laravel\Fortify\Features;
use Laravel\Jetstream\Jetstream;

Route::post('/auth/ecosystem', [EcosystemAuthController::class, 'handle'])
    ->middleware('throttle:30,1,ecosystem-auth')   // EA-5 (S-14): per address, a flood of guessed tokens is turned away
    ->withoutMiddleware(['Illuminate\Foundation\Http\Middleware\PreventRequestForgery', 'Illuminate\Foundation\Http\Middleware\VerifyCsrfToken', 'Illuminate\Foundation\Http\Middleware\ValidateCsrfToken'])->name('auth.ecosystem');

// Browsers POST Content-Security-Policy violation reports here (the policy is report-only, see SecurityHeaders). The browser sends
// no cookie, CSRF token or login, so the route drops the web group's session and CSRF middleware: a report neither starts a
// session nor needs one. Throttled per IP; the controller keeps only the violated directive and the blocked host.
Route::post('/csp-report', CspReportController::class)
    ->withoutMiddleware([StartSession::class, ShareErrorsFromSession::class, PreventRequestForgery::class])
    ->middleware('throttle:60,1,csp-report')
    ->name('csp.report');

// Links minted before the token moved into a POST body carried it in the URL. They are no longer honoured:
// the visitor is sent to the normal sign-in page and the token in the URL is never read.
Route::get('/auth/ecosystem', [EcosystemAuthController::class, 'legacy']);

// EA-5 (O-08): RFC 9116 contact. Answered by the app as well as by the file, so it works while the web server's document root is
// the folder above public/.
Route::get('/.well-known/security.txt', function () {
    abort_unless(is_file(public_path('.well-known/security.txt')), 404);

    return response(file_get_contents(public_path('.well-known/security.txt')), 200, ['Content-Type' => 'text/plain; charset=UTF-8']);
})->name('security.txt');

Route::get('/', function () {
    return view('welcome');
});

// Cookie Policy — Jetstream's termsAndPrivacyPolicy feature covers terms.show/policy.show
// natively (registered at /terms-of-service and /privacy-policy, reading resources/markdown/
// terms.md and policy.md). There's no Jetstream equivalent for a Cookie Policy, so this one is
// wired by hand, following the exact same Markdown-source convention.
Route::get('/cookies', function () {
    return view('cookies', [
        'cookies' => Str::markdown(file_get_contents(Jetstream::localizedMarkdownPath('cookies.md'))),
    ]);
})->name('cookies');

Route::middleware([
    'auth:sanctum',
    config('jetstream.auth_session'),
    'verified',
    // R-81: the person's companies follow InfoDot during the session (off unless DOTCONNECT_ENABLED), ahead of the
    // company check, which then reads a workspace the person still has. The public form below is deliberately outside.
    FollowBusinessContext::class,
    // R-50: the company whose book is opened must still hold Dot.Forms. The public form below is deliberately outside.
    EnsureCompanyEntitled::class,
])->group(function () {
    Route::get('/dashboard', DashboardController::class)->name('dashboard');

    // EA-4 (E-06): the in-app notification list.
    Route::get('/notifications', Notifications::class)->name('notifications');

    Route::get('/dashboard/analytics', DashboardAnalytics::class)
        ->name('dashboard.analytics');

    Route::get('/teams/{team}/forms', function (Team $team) {
        Gate::authorize('view', $team);

        return view('teams.forms', [
            'team' => $team,
        ]);
    })->name('teams.forms');

    // The desk's primary action (R-50): set a blank form, then open it on the press.
    Route::post('/teams/{team}/forms', StartFormController::class)->name('teams.forms.store');

    Route::get('/teams/{team}/forms/{form}/builder', Builder::class)
        ->name('teams.forms.builder');

    Route::get('/teams/{team}/forms/{form}/submissions', Submissions::class)
        ->name('teams.forms.submissions');

    // EA-2 (S-19): respondents' files, private, authorised and logged.
    Route::get('/teams/{team}/forms/{form}/copies/{submission}/files/{field}', RespondentFileController::class)
        ->whereNumber(['submission', 'field'])
        ->name('teams.forms.copies.file');

    // EA-6 (P-02): a built export, from a signed, expiring link, for the person who asked.
    Route::get('/teams/{team}/forms/{form}/exports/{export}', FormExportDownloadController::class)
        ->middleware('signed')
        ->name('teams.forms.exports.download');

    // EA-3 (D-03): find, export or erase one person's copies across the company.
    Route::get('/teams/{team}/forms/people', People::class)->name('teams.forms.people');

    Route::get('/teams/{team}/forms/templates', Templates::class)
        ->name('teams.forms.templates');

    // Connected template library T5: a template shown as the form it makes, before anything is made.
    Route::get('/teams/{team}/forms/templates/library/{slug}', [TemplatePreviewController::class, 'library'])
        ->where('slug', '[a-z0-9]+(?:-[a-z0-9]+)*')->name('teams.forms.templates.library');
    Route::get('/teams/{team}/forms/templates/company/{template}', [TemplatePreviewController::class, 'company'])
        ->whereNumber('template')->name('teams.forms.templates.company');
    Route::post('/teams/{team}/forms/templates/library/{slug}', [TemplatePreviewController::class, 'useLibrary'])
        ->where('slug', '[a-z0-9]+(?:-[a-z0-9]+)*')->middleware('throttle:20,1')->name('teams.forms.templates.library.use');
    Route::post('/teams/{team}/forms/templates/library/{slug}/copy', [TemplatePreviewController::class, 'copyLibrary'])
        ->where('slug', '[a-z0-9]+(?:-[a-z0-9]+)*')->middleware('throttle:20,1')->name('teams.forms.templates.library.copy');
    Route::post('/teams/{team}/forms/templates/company/{template}', [TemplatePreviewController::class, 'useCompany'])
        ->whereNumber('template')->middleware('throttle:20,1')->name('teams.forms.templates.company.use');

    // Actionable workflows W1: an InfoDot process step links to /templates?template=<slug>. InfoDot does not know this
    // platform's company ids, so this opens the templates page of the company the person is working in, carrying the
    // template it names; nothing is made until they press Use it.
    Route::get('/templates', CurrentCompanyTemplatesController::class)->name('forms.templates.current');

    Route::get('/teams/{team}/forms/ai-builder', AiBuilder::class)
        ->name('teams.forms.ai-builder');

    Route::get('/teams/{team}/forms/{form}/ai-suggestions', AiFieldSuggestion::class)
        ->name('teams.forms.ai-suggestions');

    Route::get('/teams/{team}/forms/{form}/ai-analytics', AiAnalytics::class)
        ->name('teams.forms.ai-analytics');
});

Route::get('/forms/{slug}', PublicView::class)
    ->middleware(AllowFormEmbedding::class)
    ->name('forms.public');

// Public liveness probe for the cron scheduler and queue worker, watched from GitHub every
// 15 minutes by .github/workflows/scheduler-watchdog.yml.
Route::get('/up/scheduler', SchedulerProbeController::class)->name('up.scheduler');

// Guardian observability report for Dot.Brain (dot-guardian/v1): operational
// detail, so behind a bearer token (fails closed with 503 when none is
// configured) rather than public like /up and /up/scheduler.
Route::get('/guardian/health', GuardianHealthController::class)
    ->middleware(AuthenticateGuardian::class)
    ->name('guardian.health');

// Public sign-up is closed (accounts are created by InfoDot at first sign-in). Keep the named route so any link or
// invitation email that points at it lands on the login page instead of failing.
if (! Features::enabled(Features::registration())) {
    Route::get('/register', fn () => redirect()->to(CentralSignIn::register('/login')))->name('register');
}

// EA-4 (E-02): "stop these emails for this form", from a signed link in each email. Opening
// the link only asks; the POST confirms (mail scanners open links on their own).
Route::middleware(['signed', 'throttle:20,1'])->group(function () {
    Route::get('/forms/notifications/{form}/{user}/stop', [NotificationMuteController::class, 'show'])
        ->whereNumber(['form', 'user'])->name('forms.notifications.mute');
    Route::post('/forms/notifications/{form}/{user}/stop', [NotificationMuteController::class, 'store'])
        ->whereNumber(['form', 'user']);
});
