<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\Artisan;

/**
 * EA-2 (S-02/S-19): respondents' files and signatures leave the public disk once, on
 * deploy. The command copies, checks the size, repoints the copy and only then deletes
 * the public file; a re-run skips what has moved. Data only: down() leaves them private.
 */
return new class extends Migration
{
    public function up(): void
    {
        Artisan::call('forms:move-respondent-files', ['--apply' => true]);
    }

    public function down(): void
    {
        // Deliberately not reversed: putting respondents' files back on the public disk
        // would reopen the exposure this migration closes.
    }
};
