<?php

namespace Database\Seeders;

use App\Models\Form;
use App\Models\User;
use App\Services\FormTemplateService;
use Illuminate\Database\Seeder;

/**
 * EA-7: the throwaway copy the accessibility sweep signs in to (scripts/a11y/ci.sh). One owner, one company, one
 * published form that carries every complex field (matrix, ranking, signature, page break, file, address, consent), and
 * one that is embeddable. Never run against production data; it creates only its own rows.
 */
class A11ySeeder extends Seeder
{
    public function run(): void
    {
        $user = User::factory()->withPersonalTeam()->create(['name' => 'Test User', 'email' => 'test@example.com']);
        $team = $user->currentTeam;

        // A second person, so the company page draws a roll with a Remove and a role button on it.
        $colleague = User::factory()->create(['name' => 'Thandi Mokoena', 'email' => 'thandi@example.com']);
        $team->users()->attach($colleague, ['role' => 'editor']);

        $payload = [
            'name' => 'Site visit sign-off',
            'description' => 'Every field type the builder offers, for the accessibility sweep.',
            'fields' => [
                ['key' => 'a', 'type' => 'heading', 'label' => 'Your visit'],
                ['key' => 'b', 'type' => 'text', 'label' => 'Full name', 'required' => true],
                ['key' => 'c', 'type' => 'email', 'label' => 'Email address'],
                ['key' => 'd', 'type' => 'select', 'label' => 'Site', 'choices' => ['North shaft', 'South shaft', 'Plant']],
                ['key' => 'e', 'type' => 'radio', 'label' => 'Was the area safe?', 'choices' => ['Yes', 'No']],
                ['key' => 'f', 'type' => 'matrix', 'label' => 'Rate the service', 'choices' => ['Speed', 'Care', 'Cleanliness']],
                ['key' => 'g', 'type' => 'ranking', 'label' => 'Rank your priorities', 'choices' => ['Cost', 'Time', 'Quality']],
                ['key' => 'h', 'type' => 'rating', 'label' => 'Overall rating'],
                ['key' => 'i', 'type' => 'page_break', 'label' => 'Page two'],
                ['key' => 'j', 'type' => 'address', 'label' => 'Postal address'],
                ['key' => 'k', 'type' => 'file', 'label' => 'Photo of the work'],
                ['key' => 'l', 'type' => 'signature', 'label' => 'Sign here'],
                ['key' => 'm', 'type' => 'consent', 'label' => 'I agree my answers may be stored', 'required' => true],
            ],
        ];

        $service = app(FormTemplateService::class);
        $form = $service->instantiate($payload, $team, $user);
        $form->forceFill(['is_published' => true, 'slug' => 'site-visit'])->save();

        $embed = $service->instantiate(['name' => 'Embedded enquiry', 'fields' => [
            ['key' => 'a', 'type' => 'text', 'label' => 'Your name', 'required' => true],
            ['key' => 'b', 'type' => 'textarea', 'label' => 'Your enquiry'],
        ]], $team, $user);
        $embed->forceFill(['is_published' => true, 'slug' => 'embedded-enquiry', 'settings' => ['allow_embed' => true]])->save();

        Form::forgetPublicCacheFor('team_id', $team->id);
    }
}
