<?php

namespace App\Services\InfoDot;

use App\Actions\Ecosystem\FollowInfoDotContext;
use App\Actions\Ecosystem\ProvisionUserFromInfoDot;
use App\Exceptions\ClaimRequired;
use App\Models\Form;
use App\Models\FormsInfoDotWork;
use App\Models\Team;
use App\Models\User;
use App\Services\FormTemplateService;
use App\Support\FormTemplates;
use Dot\Connect\Contracts\WorkReceiver;
use Dot\Connect\Exceptions\ConnectUnavailable;
use Dot\Connect\Hub\PersonContext;
use Dot\Connect\Jwt\Pass;
use Dot\Connect\Work\WorkOrder;
use Dot\Connect\Work\WorkReceipt;
use Dot\Connect\Work\WorkRefused;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

/**
 * Work contract 0.4.2 in Dot.Forms (actionable workflows W2): a process step in InfoDot becomes a form here.
 *
 * The kind says what the form starts from: `form` (or none) is an empty draft named after the step, and any other kind is
 * a built-in template named by its slug (`customer-enquiry`), the same names the template links use. The step's
 * instructions are for whoever builds the form, not for the people who will fill it in, so they are never written into
 * the form: the builder links back to the step instead. The form is made in the business the order names and belongs to
 * the person the step is given to (or, with nobody named, the person who started the run). Both must be allowed to
 * create forms in that business here; InfoDot shows a refusal on the step.
 *
 * The step is finished when the form is published (published_at set: it was put into use, even if it has since closed
 * on its date or been archived), started once the form has been changed after it was made, and cancelled when it is
 * deleted or archived without ever being published. Taking a form out of use opens the step again.
 */
class FormsWorkReceiver implements WorkReceiver
{
    /** The kind for an empty form. */
    public const BLANK = 'form';

    public function __construct(
        private PersonContext $context,
        private ProvisionUserFromInfoDot $provision,
        private FollowInfoDotContext $follow,
        private FormTemplateService $templates,
    ) {}

    public function create(WorkOrder $order, Pass $pass): WorkReceipt
    {
        $existing = FormsInfoDotWork::where('source', $order->source)->first();

        if ($existing !== null) {
            return self::receipt($existing);
        }

        $kind = $order->kind ?? self::BLANK;
        $title = Str::limit($order->title, 255, '');
        $payload = $kind === self::BLANK ? ['name' => $title, 'fields' => []] : (FormTemplates::all()[$kind] ?? null);

        if ($payload === null) {
            throw new WorkRefused(WorkRefused::KIND_UNKNOWN);
        }

        $team = Team::where('infodot_team_uuid', $order->companyUuid)->first();

        if ($team === null) {
            throw new WorkRefused(WorkRefused::COMPANY_NOT_HERE);
        }

        $requester = $this->person($order->requestedBy);

        if ($requester === null || ! self::mayCreate($requester, $team)) {
            throw new WorkRefused(WorkRefused::NOT_ALLOWED);
        }

        $owner = $requester;

        if ($order->assigneeUuid !== null) {
            $owner = $this->person($order->assigneeUuid);

            if ($owner === null || ! $owner->belongsToTeam($team)) {
                throw new WorkRefused(WorkRefused::ASSIGNEE_NOT_IN_COMPANY);
            }

            if (! self::mayCreate($owner, $team)) {
                throw new WorkRefused(WorkRefused::ASSIGNEE_NOT_ALLOWED);
            }
        }

        try {
            $work = DB::transaction(function () use ($order, $team, $owner, $payload, $title) {
                // Named after the step, whatever the template is called.
                $form = $this->templates->instantiate(['name' => $title] + $payload, $team, $owner);

                return FormsInfoDotWork::create([
                    'team_id' => $team->id,
                    'source' => $order->source,
                    'form_id' => $form->id,
                    'link' => $order->link !== null ? Str::limit($order->link, 500, '') : null,
                    'context' => $order->context !== null ? Str::limit($order->context, 255, '') : null,
                ]);
            });
        } catch (UniqueConstraintViolationException) {
            // The same step arrived twice at once: the other request made the form. This one's is rolled back.
            $work = FormsInfoDotWork::where('source', $order->source)->firstOrFail();
        }

        return self::receipt($work);
    }

    public function status(string $companyUuid, array $sources): array
    {
        $team = Team::where('infodot_team_uuid', $companyUuid)->first();

        if ($team === null) {
            return [];
        }

        $found = [];

        FormsInfoDotWork::where('team_id', $team->id)->whereIn('source', $sources)->with('form')->get()
            ->each(function (FormsInfoDotWork $work) use (&$found) {
                $found[$work->source] = self::receipt($work);
            });

        return $found;
    }

    /** Where the form behind a step stands, in the contract's words. */
    public static function receipt(FormsInfoDotWork $work): WorkReceipt
    {
        $form = $work->form;

        if ($form === null) {
            return new WorkReceipt(ref: 'gone-'.$work->id, status: WorkReceipt::CANCELLED);
        }

        $published = $form->published_at !== null;

        $status = match (true) {
            $published => WorkReceipt::DONE,
            $form->archived_at !== null => WorkReceipt::CANCELLED,
            $work->created_at !== null && $form->updated_at !== null && $form->updated_at->greaterThan($work->created_at) => WorkReceipt::STARTED,
            default => WorkReceipt::OPEN,
        };

        $doneBy = $published && $work->published_by !== null
            ? User::whereKey($work->published_by)->value('infodot_user_uuid')
            : null;

        return new WorkReceipt(
            ref: (string) $form->id,
            status: $status,
            url: route('teams.forms.builder', [$form->team_id, $form->id]),
            doneByUuid: is_string($doneBy) && $doneBy !== '' ? $doneBy : null,
            doneAt: $published ? $form->published_at->toIso8601String() : null,
        );
    }

    /** Whether a person may create forms in this business (the same rule as the forms page). */
    private static function mayCreate(User $user, Team $team): bool
    {
        return $user->belongsToTeam($team) && $user->can('canCreateForm', $team);
    }

    /**
     * The local account for an InfoDot person, made from InfoDot's answer when this platform has not met them, and
     * joined to the businesses InfoDot lists for them.
     */
    private function person(string $uuid): ?User
    {
        $user = User::where('infodot_user_uuid', $uuid)->first();

        try {
            if ($user === null) {
                $person = $this->context->for($uuid)['person'] ?? null;

                if (! is_array($person) || ($person['status'] ?? null) !== 'active') {
                    return null;
                }

                $user = ($this->provision)(['user' => [
                    'uuid' => $uuid,
                    'email' => $person['email'] ?? null,
                    'email_verified' => ($person['email_verified'] ?? false) === true,
                    'name' => $person['name'] ?? null,
                ]]);
            }

            if ($user !== null && ($this->follow)($user) === FollowInfoDotContext::ENDED) {
                return null;
            }
        } catch (ClaimRequired) {
            // A local account with that address is waiting for its owner to prove it: nothing is linked on their behalf.
            return null;
        } catch (ConnectUnavailable) {
            // InfoDot could not be asked: go on with what is known here, and refuse if that is not enough.
        }

        return $user;
    }
}
