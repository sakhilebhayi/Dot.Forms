<?php

namespace App\Support;

use App\Models\Form;
use App\Models\FormField;
use App\Models\FormSubmission;
use App\Models\Team;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;

/**
 * Files that respondents send (EA-2, S-02/S-19).
 *
 * They are stored on a PRIVATE disk, under a server-made name with an extension from a
 * fixed allow-list, and are only ever served through the authorised download route
 * (as an attachment, nosniff, sandboxed). Before EA-2 they sat on the public disk, where
 * an HTML or SVG file was served from the app's own origin.
 */
final class RespondentFiles
{
    /** What a respondent may send, checked by content (Laravel's `mimes` rule). */
    public const EXTENSIONS = [
        'pdf', 'jpg', 'jpeg', 'png', 'webp', 'gif', 'heic',
        'doc', 'docx', 'xls', 'xlsx', 'ppt', 'pptx', 'odt', 'ods', 'odp',
        'csv', 'txt', 'rtf',
    ];

    public const ROOT = 'respondent-files';

    public static function disk(): string
    {
        return (string) config('dotforms.forms.respondent_disk', 'local');
    }

    public static function folder(int $formId): string
    {
        return self::ROOT.'/'.$formId;
    }

    public static function store(UploadedFile $file, int $formId): string
    {
        $extension = strtolower((string) ($file->guessExtension() ?: $file->getClientOriginalExtension()));
        $extension = in_array($extension, self::EXTENSIONS, true) ? $extension : 'bin';

        return $file->storeAs(self::folder($formId), Str::uuid().'.'.$extension, self::disk());
    }

    public static function putSignature(string $png, int $formId): string
    {
        $path = self::folder($formId).'/signatures/'.Str::uuid().'.png';
        Storage::disk(self::disk())->put($path, $png);

        return $path;
    }

    /**
     * The authorised download link for a file or signature answer, or null. Pure: it
     * reads only the records it is handed and checks they belong together.
     */
    public static function url(Team $team, Form $form, FormSubmission $submission, FormField $field): ?string
    {
        if (! in_array($field->type, ['file', 'signature'], true)
            || (int) $submission->form_id !== (int) $form->id
            || (int) $field->form_id !== (int) $form->id
            || self::ownedPath(($submission->data ?? [])[$field->id] ?? null, (int) $form->id) === null) {
            return null;
        }

        return route('teams.forms.copies.file', [
            'team' => $team, 'form' => $form, 'submission' => $submission->id, 'field' => $field->id,
        ]);
    }

    /** Deletes the files and signatures one copy holds (EA-3, D-02). */
    public static function deleteFor(FormSubmission $copy): void
    {
        $disk = Storage::disk(self::disk());

        foreach ((array) ($copy->data ?? []) as $value) {
            if (($path = self::ownedPath($value, (int) $copy->form_id)) !== null) {
                $disk->delete($path);
            }
        }
    }

    /** Deletes every respondent file a form ever received (EA-3, D-02). */
    public static function deleteForm(int $formId): void
    {
        Storage::disk(self::disk())->deleteDirectory(self::folder($formId));
    }

    /** A stored answer that is one of this form's own respondent files, or null. */
    public static function ownedPath(mixed $value, int $formId): ?string
    {
        if (! is_string($value) || $value === '' || str_contains($value, '..')) {
            return null;
        }

        return str_starts_with($value, self::folder($formId).'/') ? $value : null;
    }
}
