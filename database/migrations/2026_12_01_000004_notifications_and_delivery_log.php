<?php

use App\Models\FormIntegration;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;

/**
 * EA-4: in-app notifications (E-06), per-person "stop emails for this form" (E-02), the
 * delivery log of webhook and CRM pushes (E-08) and each integration's signing secret (S-10).
 */
return new class extends Migration
{
    public function up(): void
    {
        if (! Schema::hasTable('notifications')) {
            Schema::create('notifications', function (Blueprint $table): void {
                $table->uuid('id')->primary();
                $table->string('type');
                $table->morphs('notifiable');
                $table->text('data');
                $table->timestamp('read_at')->nullable();
                $table->timestamps();
            });
        }

        Schema::create('form_notification_mutes', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('form_id')->constrained()->cascadeOnDelete();
            $table->foreignId('user_id')->constrained()->cascadeOnDelete();
            $table->timestamp('created_at')->useCurrent();
            $table->unique(['form_id', 'user_id']);
        });

        Schema::create('form_deliveries', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('form_id')->constrained()->cascadeOnDelete();
            $table->foreignId('form_submission_id')->constrained()->cascadeOnDelete();
            $table->string('integration_type', 32);
            $table->string('status', 16)->default('pending'); // pending | sent | failed | blocked
            $table->unsignedSmallInteger('attempts')->default(0);
            $table->unsignedSmallInteger('last_status_code')->nullable();
            $table->string('last_error', 255)->nullable();
            $table->timestamp('delivered_at')->nullable();
            $table->timestamps();
            $table->unique(['form_submission_id', 'integration_type']);
            $table->index(['form_id', 'status']);
        });

        Schema::table('form_integrations', function (Blueprint $table): void {
            $table->text('signing_secret')->nullable();
        });

        // Integrations made before EA-4 get a secret too, so every delivery is signed.
        FormIntegration::query()->whereNull('signing_secret')->each(function ($integration): void {
            $integration->forceFill(['signing_secret' => Str::random(48)])->save();
        });
    }

    public function down(): void
    {
        Schema::table('form_integrations', fn (Blueprint $table) => $table->dropColumn('signing_secret'));
        Schema::dropIfExists('form_deliveries');
        Schema::dropIfExists('form_notification_mutes');
    }
};
