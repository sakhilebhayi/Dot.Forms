<?php

namespace App\Http\Controllers;

use App\Models\Form;
use App\Models\FormAuditEvent;
use App\Models\FormExport;
use App\Models\Team;
use App\Support\RespondentFiles;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\Storage;
use Symfony\Component\HttpFoundation\StreamedResponse;

/**
 * The only way a built export leaves Dot.Forms (EA-6, P-02): a signed, expiring link, for
 * the person who asked for it, who must still be allowed to read this form's copies now.
 * Always an attachment, never sniffed, and every download is logged.
 */
class FormExportDownloadController extends Controller
{
    public function __invoke(Team $team, Form $form, string $export): StreamedResponse
    {
        $user = Auth::user();

        abort_unless($user !== null, 403);
        Gate::authorize('view', $team);
        $form->assertBelongsToTeam($team);
        abort_unless($form->canViewSubmissionsBy($user), 403);

        $record = FormExport::query()
            ->whereKey($export)
            ->where('form_id', $form->id)
            ->where('team_id', $team->id)
            ->first();

        abort_unless($record !== null && (int) $record->user_id === (int) $user->id, 404);
        abort_unless($record->isReady(), 410);

        $disk = Storage::disk(RespondentFiles::disk());
        abort_unless($disk->exists((string) $record->path), 404);

        FormAuditEvent::record((int) $team->id, (int) $form->id, 'copies.export_downloaded', ['export' => $record->id, 'format' => $record->format]);

        return $disk->download((string) $record->path, 'form-'.$form->id.'-submissions.'.$record->format, [
            'X-Content-Type-Options' => 'nosniff',
            'Cache-Control' => 'private, no-store',
        ]);
    }
}
