<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\Form;
use App\Models\FormIntegration;
use App\Models\Team;
use App\Models\User;
use Dot\Connect\Http\Middleware\RequirePass;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/**
 * InfoDot starts a business process when this form is submitted (knowledge to execution, Phase 3).
 *
 * PUT  /api/connect/v1/process-start/forms/{form} switches it on for one form, DELETE switches it off. InfoDot asks in
 * the name of the owner or administrator who linked the process, and that person must be able to manage this form's
 * copies here. Switched on, each new copy is reported to InfoDot through the form's deliveries (queued, with retries),
 * carrying only a reference to the copy and a link to the desk: never an answer.
 */
class InfoDotProcessStartController extends Controller
{
    public function update(Request $request, string $form): JsonResponse
    {
        [$found, $person, $error] = $this->resolve($request, $form);

        if ($error !== null) {
            return $error;
        }

        FormIntegration::query()->updateOrCreate(
            ['form_id' => $found->id, 'type' => FormIntegration::INFODOT_PROCESS],
            ['url' => FormIntegration::INFODOT_TARGET, 'status' => 'active', 'proposed_by' => $person->id, 'reviewed_by' => $person->id, 'reviewed_at' => now(), 'rejected_reason' => null],
        );

        return $this->answer(['form' => (string) $found->id, 'label' => $found->title, 'starts' => true]);
    }

    public function destroy(Request $request, string $form): JsonResponse
    {
        [$found, , $error] = $this->resolve($request, $form);

        if ($error !== null) {
            return $error;
        }

        $found->integrations()->where('type', FormIntegration::INFODOT_PROCESS)->delete();

        return $this->answer(['form' => (string) $found->id, 'starts' => false]);
    }

    /** @return array{0: Form|null, 1: User|null, 2: JsonResponse|null} */
    private function resolve(Request $request, string $form): array
    {
        $pass = RequirePass::pass($request);

        if ($pass->caller !== 'infodot') {
            return [null, null, $this->answer(['error' => 'not_allowed'], 403)];
        }

        $team = $pass->companyUuid !== null ? Team::where('infodot_team_uuid', $pass->companyUuid)->first() : null;
        $found = $team !== null && ctype_digit($form) ? Form::withoutTeamScope()->where('team_id', $team->id)->whereKey((int) $form)->first() : null;

        if ($found === null) {
            return [null, null, $this->answer(['error' => 'not_found'], 404)];
        }

        $person = User::where('infodot_user_uuid', (string) $pass->personUuid)->first();

        if ($person === null || ! $found->canManageSubmissionsBy($person)) {
            return [null, null, $this->answer(['error' => 'no_access'], 403)];
        }

        return [$found, $person, null];
    }

    /** @param  array<string, mixed>  $body */
    private function answer(array $body, int $status = 200): JsonResponse
    {
        return response()->json($body, $status, ['Cache-Control' => 'no-store']);
    }
}
