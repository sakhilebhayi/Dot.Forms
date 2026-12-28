<?php

namespace Tests\Feature;

use App\Livewire\Forms\PublicView;
use App\Livewire\Forms\Templates;
use App\Models\Form;
use App\Models\FormSubmission;
use App\Models\User;
use App\Support\FormTemplates;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Livewire\Livewire;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

/** The template standard (T1) on every built-in template, and the two Priority 1 forms (T2). */
class FormTemplateStandardTest extends TestCase
{
    use RefreshDatabase;

    /** @return array<string, array{string}> */
    public static function templates(): array
    {
        return collect(array_keys(FormTemplates::all()))->mapWithKeys(fn (string $slug) => [$slug => [$slug]])->all();
    }

    #[DataProvider('templates')]
    public function test_every_template_carries_the_full_template_standard(string $slug): void
    {
        $standard = FormTemplates::all()[$slug]['standard'] ?? null;

        $this->assertIsArray($standard);
        $this->assertSame(FormTemplates::STANDARD, array_keys($standard));
        $this->assertMatchesRegularExpression('/^\d+\.\d+$/', $standard['version']);
        $this->assertSame(FormTemplates::PUBLISHED, $standard['status']);
        $this->assertSame('InfoDot library', $standard['owner']);
        $this->assertSame(Carbon::parse($standard['reviewed_on'])->addMonthsNoOverflow(12)->toDateString(), $standard['review_due_on']);
        $this->assertArrayHasKey($standard['jurisdiction'], FormTemplates::JURISDICTIONS);
        $this->assertNotSame('', $standard['qa_status']);
        $this->assertTrue(array_is_list($standard['processes']));
        foreach ($standard['processes'] as $process) {
            $this->assertMatchesRegularExpression('/^[a-z0-9]+(-[a-z0-9]+)*$/', $process);
        }
        $this->assertSame([], array_diff($standard['stages'], FormTemplates::STAGES));
        $this->assertTrue($standard['notice'] === null || (is_string($standard['notice']) && $standard['notice'] !== ''));
        $this->assertFalse($standard['sample_data']);
    }

    public function test_only_published_templates_are_offered_and_an_unknown_one_is_not_found(): void
    {
        $this->assertSame(array_keys(FormTemplates::all()), array_keys(FormTemplates::published()));
        $this->assertNull(FormTemplates::find('no-such-form'));
        $this->assertSame('Customer complaint', FormTemplates::find('customer-complaint')['name']);
    }

    public function test_the_templates_page_shows_the_jurisdiction_and_the_notice(): void
    {
        $owner = User::factory()->withPersonalTeam()->create();
        $this->actingAs($owner);

        Livewire::test(Templates::class, ['team' => $owner->currentTeam])
            ->assertSee('Customer complaint')
            ->assertSee('Returns and refunds request')
            ->assertSee('South Africa · A starting point, not legal advice.')
            ->assertSee('Any country');
    }

    public function test_the_event_registration_form_no_longer_promises_a_seat_limit_it_does_not_set(): void
    {
        $this->assertStringNotContainsString('limit', FormTemplates::find('event-registration')['description']);
    }

    public function test_the_complaint_form_works_from_its_first_use(): void
    {
        $form = $this->draftFrom('customer-complaint');
        $fields = $form->fields()->orderBy('order')->get()->keyBy('label');

        $fill = fn () => Livewire::test(PublicView::class, ['slug' => $form->slug])
            ->set('answers.'.$fields['Your name']->id, 'Naledi')
            ->set('answers.'.$fields['Email address']->id, 'naledi@example.com')
            ->set('answers.'.$fields['What is it about?']->id, 'A delivery')
            ->set('answers.'.$fields['What went wrong?']->id, 'The order came two weeks late.')
            ->set('answers.'.$fields['What would you like us to do?']->id, 'Explain what happened')
            ->set('answers.'.$fields['I agree that you may use these details to look into and answer my complaint']->id, true);

        $fill()->set('answers.'.$fields['I agree that you may use these details to look into and answer my complaint']->id, false)
            ->call('submit')
            ->assertHasErrors(['answers.'.$fields['I agree that you may use these details to look into and answer my complaint']->id]);

        $fill()->call('submit')->assertHasNoErrors();

        $this->assertSame(1, FormSubmission::query()->count());
    }

    public function test_the_returns_form_asks_for_the_fault_only_when_the_item_is_faulty(): void
    {
        $form = $this->draftFrom('returns-refund-request');
        $fields = $form->fields()->orderBy('order')->get()->keyBy('label');
        $reason = 'answers.'.$fields['Why is it coming back?']->id;
        $fault = 'answers.'.$fields['Describe the fault']->id;

        $fill = fn () => Livewire::test(PublicView::class, ['slug' => $form->slug])
            ->set('answers.'.$fields['Your name']->id, 'Pieter')
            ->set('answers.'.$fields['Email address']->id, 'pieter@example.com')
            ->set('answers.'.$fields['Order or invoice number']->id, 'INV-1042')
            ->set('answers.'.$fields['Date of purchase']->id, '2026-12-01')
            ->set('answers.'.$fields['Item being returned']->id, 'Kettle')
            ->set('answers.'.$fields['What would you like?']->id, 'Replacement')
            ->set('answers.'.$fields['I agree that you may use these details to handle my return']->id, true);

        $fill()->set($reason, 'It is faulty or broken')->call('submit')->assertHasErrors([$fault]);
        $fill()->set($reason, 'It is faulty or broken')->set($fault, 'It stopped heating after a week.')->call('submit')->assertHasNoErrors();
        $fill()->set($reason, 'Changed my mind (bought in store)')->call('submit')->assertHasNoErrors();

        $this->assertSame(2, FormSubmission::query()->count());
    }

    public function test_the_marketing_permission_form_asks_only_for_the_ways_chosen_and_needs_a_yes(): void
    {
        $form = $this->draftFrom('marketing-permission');
        $fields = $form->fields()->orderBy('order')->get()->keyBy('label');
        $email = 'answers.'.$fields['Email address']->id;
        $phone = 'answers.'.$fields['Cellphone number']->id;
        $yes = 'answers.'.$fields['I agree that you may send me marketing about what I wrote above, only in the ways I chose. I can stop it at any time, at no cost']->id;

        $fill = fn (array $ways) => Livewire::test(PublicView::class, ['slug' => $form->slug])
            ->set('answers.'.$fields['Your full name']->id, 'Naledi Mokoena')
            ->set('answers.'.$fields['Which of our goods or services would you like to hear about?']->id, 'Garden tools')
            ->set('answers.'.$fields['How may we send it?']->id, $ways);

        // Nothing is ticked beforehand: a box that was already ticked is not a yes.
        $fill(['Email'])->set($email, 'naledi@example.com')->call('submit')->assertHasErrors([$yes]);
        $fill(['Email'])->set($yes, true)->call('submit')->assertHasErrors([$email])->assertHasNoErrors([$phone]);
        $fill(['WhatsApp'])->set($yes, true)->call('submit')->assertHasErrors([$phone])->assertHasNoErrors([$email]);
        $this->assertSame(0, FormSubmission::query()->count());

        $fill(['Email'])->set($email, 'naledi@example.com')->set($yes, true)->call('submit')->assertHasNoErrors();
        $fill(['SMS', 'WhatsApp'])->set($phone, '082 123 4567')->set($yes, true)->call('submit')->assertHasNoErrors();
        $this->assertSame(2, FormSubmission::query()->count());
    }

    public function test_the_event_registration_form_takes_one_to_ten_seats_and_nothing_else(): void
    {
        $form = $this->draftFrom('event-registration');
        $fields = $form->fields()->orderBy('order')->get()->keyBy('label');
        $seats = 'answers.'.$fields['Seats needed']->id;

        $fill = fn () => Livewire::test(PublicView::class, ['slug' => $form->slug])
            ->set('answers.'.$fields['Full name']->id, 'Ayanda')
            ->set('answers.'.$fields['Email']->id, 'ayanda@example.com');

        foreach (['0', '-3', '500', '2.5'] as $wrong) {
            $fill()->set($seats, $wrong)->call('submit')->assertHasErrors([$seats]);
        }
        $fill()->set($seats, '4')->call('submit')->assertHasNoErrors();

        $this->assertSame(1, FormSubmission::query()->count());
    }

    public function test_the_order_form_asks_for_an_address_only_for_a_delivery(): void
    {
        $form = $this->draftFrom('order-form');
        $fields = $form->fields()->orderBy('order')->get()->keyBy('label');
        $handover = 'answers.'.$fields['Delivery or collection?']->id;
        $address = 'answers.'.$fields['Delivery address']->id;

        $fill = fn () => Livewire::test(PublicView::class, ['slug' => $form->slug])
            ->set('answers.'.$fields['Your name']->id, 'Sipho')
            ->set('answers.'.$fields['Email address']->id, 'sipho@example.com')
            ->set('answers.'.$fields['Phone number']->id, '082 555 0101')
            ->set('answers.'.$fields['What would you like to order?']->id, "3 x 5 litre white paint\n2 x roller")
            ->set('answers.'.$fields['How would you like to pay?']->id, 'EFT before delivery or collection')
            ->set('answers.'.$fields['I agree that you may use these details to process and deliver my order']->id, true);

        $fill()->set($handover, 'Deliver it to me')->call('submit')->assertHasErrors([$address.'.street']);
        $fill()->set($handover, 'Deliver it to me')->set($address, ['street' => '12 Main Road', 'city' => 'Polokwane', 'province' => 'Limpopo', 'code' => '0699'])
            ->call('submit')->assertHasNoErrors();
        $fill()->set($handover, 'I will collect it')->call('submit')->assertHasNoErrors();
        $fill()->set($handover, 'I will collect it')->set('answers.'.$fields['How would you like to pay?']->id, 'Bitcoin')->call('submit')
            ->assertHasErrors(['answers.'.$fields['How would you like to pay?']->id]);

        $this->assertSame(2, FormSubmission::query()->count());
    }

    public function test_the_business_registration_form_asks_for_the_vat_number_only_from_a_vat_vendor(): void
    {
        $form = $this->draftFrom('business-registration-details');
        $fields = $form->fields()->orderBy('order')->get()->keyBy('label');
        $vatreg = 'answers.'.$fields['Is the business registered for VAT?']->id;
        $vat = 'answers.'.$fields['VAT number']->id;

        $fill = fn () => Livewire::test(PublicView::class, ['slug' => $form->slug])
            ->set('answers.'.$fields['Registered name']->id, 'Mokoena Hardware (Pty) Ltd')
            ->set('answers.'.$fields['Type of business']->id, 'Private company (Pty) Ltd')
            ->set('answers.'.$fields['CIPC registration number']->id, '2019/123456/07')
            ->set('answers.'.$fields['Physical address']->id, ['street' => '4 Station Street', 'city' => 'Mbombela', 'province' => 'Mpumalanga', 'code' => '1200'])
            ->set('answers.'.$fields['Main contact person']->id, 'Lerato Mokoena')
            ->set('answers.'.$fields['Email address']->id, 'lerato@example.com')
            ->set('answers.'.$fields['Phone number']->id, '013 555 0199')
            ->set('answers.'.$fields['I confirm these details are correct and agree that you may use them to open and run our account']->id, true);

        $fill()->set($vatreg, 'Yes')->call('submit')->assertHasErrors([$vat]);
        $fill()->set($vatreg, 'Yes')->set($vat, '4123456789')->call('submit')->assertHasNoErrors();
        $fill()->set($vatreg, 'No')->call('submit')->assertHasNoErrors();

        $this->assertSame(2, FormSubmission::query()->count());
        $this->assertSame('ZA', FormTemplates::find('business-registration-details')['standard']['jurisdiction']);
        $this->assertSame(['taking-and-fulfilling-a-customer-order'], FormTemplates::find('order-form')['standard']['processes']);
    }

    private function draftFrom(string $slug): Form
    {
        $owner = User::factory()->withPersonalTeam()->create();
        $this->actingAs($owner);

        Livewire::test(Templates::class, ['team' => $owner->currentTeam])
            ->call('useTemplate', $slug)
            ->assertRedirect();

        $form = Form::query()->where('team_id', $owner->currentTeam->id)->latest('id')->firstOrFail();
        $this->assertFalse((bool) $form->is_published);
        $form->update(['is_published' => true]);

        return $form;
    }
}
