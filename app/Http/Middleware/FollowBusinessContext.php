<?php

namespace App\Http\Middleware;

use App\Actions\Ecosystem\FollowInfoDotContext;
use App\Models\User;
use Closure;
use Dot\Connect\Exceptions\ConnectUnavailable;
use Dot\Connect\Support\Connect;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Log;
use Symfony\Component\HttpFoundation\Response;

/**
 * R-81: while a person works here, their companies and roles follow InfoDot within about a minute, instead of only
 * at sign-in.
 *
 * Does nothing unless DOTCONNECT_ENABLED is on, the request has the browser session, carries no bearer token, someone
 * is signed in with that session and their account is linked to InfoDot.
 *
 * It sits exactly where EnsureCompanyEntitled sits, one place ahead of it each time: on the signed-in route group
 * (routes/web.php), on Jetstream's own pages (config/jetstream.php) and among Livewire's persistent middleware
 * (AppServiceProvider), so a component update from one of those pages follows too, and the company check always reads
 * a workspace the person still has. It is deliberately NOT in the web group. The public form is a page in that group,
 * and so are Livewire's update and upload endpoints, which a respondent's answers and files go through: a middleware
 * on the group would run for every respondent. On the routes it is on, the public form, its Livewire updates, its
 * uploads, the embed, the signed "stop these emails" links, sign-in and the health checks never reach it: nobody is
 * looked up, nothing is read from the cache, InfoDot is not asked and nothing is written. The two public pages
 * Jetstream's group does hold (terms and privacy policy) are passed straight through before anyone is looked up.
 *
 * The builder's machine calls are passed through as well (POLL_METHODS): they must never wait on InfoDot or read or
 * write anything for this. Nothing is missed by that: a lost membership is applied by InfoDot's event and by the
 * person's next ordinary request (opening a page, or any other action in the builder), and each of those components
 * checks the membership again from the database when it wakes (hydrate), so an open builder stops saving as soon as
 * the membership row is gone. The builder's presence channel (broadcasting/auth) is outside this middleware and is
 * answered from the database the same way.
 *
 * When InfoDot cannot be reached the request carries on with what is already known here: Dot.Forms is not one of the
 * platforms that close when the answer is unknown (R-81 decision 4 names Finance, HR and Files). The failure is
 * logged once and InfoDot is not asked again for that person for a minute, so an outage costs one slow request a
 * minute and not every one. A person InfoDot has suspended is signed out.
 */
class FollowBusinessContext
{
    /** Public pages inside Jetstream's route group: anyone may read them, so nobody is looked up for them. */
    public const PUBLIC_PAGES = ['terms.show', 'policy.show'];

    /**
     * Livewire calls a page makes by itself, on a timer, that never follow:
     * - autoSave: the builder's 30-second autosave, for as long as a builder is open;
     * - checkSummary, checkGeneration: the 2-second poll while an AI summary or draft is being made.
     *
     * A component update follows as usual when it carries anything else: another call, or a changed field.
     */
    public const POLL_METHODS = ['autoSave', 'checkSummary', 'checkGeneration'];

    /** How long InfoDot is left alone for a person after it could not be reached. */
    public const UNREACHABLE_SECONDS = 60;

    public function __construct(private FollowInfoDotContext $follow) {}

    public function handle(Request $request, Closure $next): Response
    {
        if (! Connect::enabled() || ! $request->hasSession() || filled($request->bearerToken())
            || $request->routeIs(...self::PUBLIC_PAGES) || $this->isPoll($request)) {
            return $next($request);
        }

        // The browser session's person, as EnsureCompanyEntitled reads them: on Jetstream's pages the route's own
        // sign-in check runs after this.
        $user = Auth::guard('web')->user();

        if (! $user instanceof User || blank($user->infodot_user_uuid)) {
            return $next($request);
        }

        $unreachable = self::unreachableKey($user);

        if (Cache::has($unreachable)) {
            return $next($request);
        }

        try {
            $outcome = ($this->follow)($user);
        } catch (ConnectUnavailable $e) {
            Cache::put($unreachable, true, self::UNREACHABLE_SECONDS);
            Log::warning('Dot Connect: the business context could not be read; carrying on with what is known here.', ['reason' => $e->reason]);

            return $next($request);
        }

        if ($outcome === FollowInfoDotContext::ENDED) {
            return $this->signOut($request);
        }

        if ($outcome === FollowInfoDotContext::APPLIED) {
            // The person may have just lost the company they were working in. The sync has cleared it as their
            // current team, and their own workspace opens the next time the current team is read.
            $user->unsetRelation('currentTeam');
        }

        return $next($request);
    }

    /** Where "InfoDot could not be reached just now" is kept for a person. */
    public static function unreachableKey(User $user): string
    {
        return 'dotconnect:unreachable:'.$user->getKey();
    }

    /**
     * A Livewire update that is nothing but a page's own timer: every component in it changes no field and calls
     * only POLL_METHODS (at least one). Read from the update itself, because every Livewire call arrives at one path.
     */
    private function isPoll(Request $request): bool
    {
        if (! $this->isLivewire($request)) {
            return false;
        }

        $components = request()->input('components');

        if (! is_array($components) || $components === []) {
            return false;
        }

        foreach ($components as $component) {
            $calls = is_array($component) ? ($component['calls'] ?? null) : null;

            if (! is_array($calls) || $calls === [] || ! empty($component['updates'])) {
                return false;
            }

            foreach ($calls as $call) {
                if (! is_array($call) || ! in_array($call['method'] ?? null, self::POLL_METHODS, true)) {
                    return false;
                }
            }
        }

        return true;
    }

    /** As EnsureCompanyEntitled tells it: Livewire hands a persistent middleware a copy of the page's request. */
    private function isLivewire(Request $request): bool
    {
        return $request->headers->has('X-Livewire') || request()->headers->has('X-Livewire');
    }

    private function signOut(Request $request): Response
    {
        Auth::guard('web')->logout();

        $request->session()->invalidate();
        $request->session()->regenerateToken();

        // Livewire shows whatever a refused update answers; a plain 401 tells it the session is over.
        if ($request->expectsJson() || $this->isLivewire($request)) {
            return response()->json(['message' => 'Unauthenticated.'], 401);
        }

        return redirect()->route('login');
    }
}
