<?php

namespace App\Http\Controllers;

use App\Models\Form;
use App\Models\FormAuditEvent;
use App\Models\Team;
use App\Support\RespondentFiles;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Symfony\Component\HttpFoundation\StreamedResponse;

/**
 * The only way a respondent's file or signature leaves Dot.Forms (EA-2, S-19): for a
 * signed-in member who may read this form's copies, from the private disk, always as an
 * attachment, never sniffed or rendered, and every download is logged.
 */
class RespondentFileController extends Controller
{
    public function __invoke(Team $team, Form $form, int $submission, int $field): StreamedResponse
    {
        $user = Auth::user();

        abort_unless($user !== null, 403);
        Gate::authorize('view', $team);
        $form->assertBelongsToTeam($team);
        abort_unless($form->canViewSubmissionsBy($user), 403);

        $copy = $form->submissions()->findOrFail($submission);
        $fileField = $form->fields()->whereIn('type', ['file', 'signature'])->findOrFail($field);

        $path = RespondentFiles::ownedPath(($copy->data ?? [])[$fileField->id] ?? null, (int) $form->id);
        $disk = Storage::disk(RespondentFiles::disk());

        abort_unless($path !== null && $disk->exists($path), 404);

        FormAuditEvent::record((int) $team->id, (int) $form->id, 'file.downloaded', ['submission_id' => $copy->id, 'field_id' => $fileField->id]);

        Log::info('security.respondent_file.download', [
            'form_id' => $form->id,
            'submission_id' => $copy->id,
            'field_id' => $fileField->id,
            'user_id' => $user->id,
        ]);

        $name = sprintf('FRM-%03d-%d-%s.%s', $form->id, $copy->id, Str::slug($fileField->label) ?: 'file', pathinfo($path, PATHINFO_EXTENSION));

        return $disk->download($path, $name, [
            'X-Content-Type-Options' => 'nosniff',
            'Content-Security-Policy' => "sandbox; default-src 'none'",
            'Cache-Control' => 'private, no-store',
        ]);
    }
}
