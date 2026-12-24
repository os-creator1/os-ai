<?php

namespace App\Library\GuidedSetup\Playbooks;

use App\Enums\Business\BusinessIndustry;

/** The playbooks that ship with MotionGrove. */
final class PlaybookLibrary implements PlaybookProvider
{
    public function playbooks(): array
    {
        return [
            $this->make('photo_booth', 'Photo booth business', BusinessIndustry::PhotoBoothService,
                ['photo booth', 'photobooth', '360 booth', 'mirror booth', 'selfie booth'],
                'Event bookings', ['Quote sent', 'Deposit paid', 'Booked', 'Event completed'],
                [['Event date', 'date'], ['Venue', 'text'], ['Event type', 'select', ['Wedding', 'Birthday', 'Corporate', 'School', 'Other']], ['Guest count', 'number']],
                ['Wedding', 'Corporate', 'Birthday', 'Repeat client'], ['Event inquiries', 'Booked clients'],
                [['Booking call', 15, 'A short call to check the date and choose a package.']],
                ['Which booth are you interested in?', 'Venue', 'How many guests?'],
                ['photo booth rental {city}', 'wedding photo booth {city}', 'corporate event photo booth {city}']),
            $this->make('wedding_photography', 'Wedding photographer', BusinessIndustry::Photographer,
                ['wedding photograph', 'wedding photos', 'elopement', 'engagement session', 'bridal portraits'],
                'Weddings', ['Consultation booked', 'Proposal sent', 'Contract signed', 'Booked', 'Gallery delivered'],
                [['Wedding date', 'date'], ['Venue', 'text'], ['Partner name', 'text'], ['Hours of coverage', 'number']],
                ['Engagement', 'Elopement', 'Full day', 'Referral'], ['Wedding inquiries', 'Booked couples'],
                [['Consultation', 30, 'A call to hear about your day and check availability.'], ['Engagement session', 60, 'A relaxed photo session before the wedding.']],
                ['Wedding venue', 'Partner name', 'Tell us about your day'],
                ['wedding photographer {city}', 'elopement photographer {city}', 'engagement photos {city}']),
            $this->make('general_photography', 'Photographer', BusinessIndustry::Photographer,
                ['photograph', 'photo studio', 'portrait', 'headshot', 'family session', 'newborn'],
                'Sessions', ['Contacted', 'Session booked', 'Editing', 'Delivered'],
                [['Session type', 'select', ['Portrait', 'Family', 'Headshot', 'Event', 'Product', 'Other']], ['Preferred date', 'date'], ['Location', 'text']],
                ['Portrait', 'Family', 'Headshot', 'Commercial'], ['Session inquiries', 'Past clients'],
                [['Discovery call', 15, 'A short call to plan your session.'], ['Photo session', 60, 'Your photography session.']],
                ['What kind of session are you looking for?', 'Preferred date'],
                ['portrait photographer {city}', 'family photographer {city}', 'headshot photographer {city}']),
            $this->make('dj', 'DJ', BusinessIndustry::EventServices,
                ['disc jockey', ' dj ', 'djs', 'dj service', 'mobile dj', 'emcee'],
                'Event bookings', ['Call booked', 'Quote sent', 'Deposit paid', 'Booked', 'Event completed'],
                [['Event date', 'date'], ['Venue', 'text'], ['Event type', 'select', ['Wedding', 'Birthday', 'Corporate', 'School', 'Club', 'Other']], ['Guest count', 'number'], ['Music preferences', 'long_text']],
                ['Wedding', 'Corporate', 'School', 'Repeat client'], ['Event inquiries', 'Booked clients'],
                [['Consultation call', 30, 'A call about your event and the music you want.']],
                ['Venue', 'How many guests?', 'What music do you love?'],
                ['wedding dj {city}', 'dj hire {city}', 'corporate event dj {city}']),
            $this->make('event_rental', 'Event rental business', BusinessIndustry::EventServices,
                ['rental', 'rentals', 'tent', 'table and chair', 'bounce house', 'party hire', 'linens'],
                'Rental orders', ['Quote sent', 'Deposit paid', 'Delivery scheduled', 'Returned', 'Closed'],
                [['Event date', 'date'], ['Delivery address', 'text'], ['Items needed', 'long_text'], ['Guest count', 'number']],
                ['Delivery', 'Pickup', 'Corporate', 'Repeat client'], ['Rental inquiries', 'Customers'],
                [['Planning call', 20, 'A call to confirm items, delivery and setup.']],
                ['What would you like to rent?', 'Delivery address', 'How many guests?'],
                ['party rentals {city}', 'tent rental {city}', 'table and chair rental {city}']),
            $this->make('event_planning', 'Event planner', BusinessIndustry::EventServices,
                ['event planner', 'event planning', 'wedding planner', 'wedding planning', 'day-of coordination', 'coordinator'],
                'Planning clients', ['Consultation booked', 'Proposal sent', 'Contract signed', 'Planning', 'Event completed'],
                [['Event date', 'date'], ['Event type', 'select', ['Wedding', 'Corporate', 'Private party', 'Fundraiser', 'Other']], ['Venue', 'text'], ['Budget', 'currency'], ['Guest count', 'number']],
                ['Full planning', 'Partial planning', 'Day-of', 'Referral'], ['Planning inquiries', 'Active clients'],
                [['Consultation', 45, 'A first conversation about your event.']],
                ['What are you planning?', 'Venue (if chosen)', 'Approximate budget'],
                ['event planner {city}', 'wedding planner {city}', 'corporate event planning {city}']),
        ];
    }

    /**
     * @param  list<string>  $keywords
     * @param  list<string>  $stages
     * @param  list<array{0: string, 1: string, 2?: list<string>}>  $fields
     * @param  list<string>  $tags
     * @param  list<string>  $groups
     * @param  list<array{0: string, 1: int, 2: string}>  $appointments
     * @param  list<string>  $inquiry
     * @param  list<string>  $seeds
     */
    private function make(string $key, string $label, BusinessIndustry $industry, array $keywords, string $pipeline, array $stages, array $fields, array $tags, array $groups, array $appointments, array $inquiry, array $seeds): Playbook
    {
        $form = [];

        foreach ($inquiry as $i => $question) {
            $form[] = ['key' => 'detail_'.($i + 1), 'label' => $question, 'type' => $i === count($inquiry) - 1 ? 'textarea' : 'text', 'required' => false];
        }

        return new Playbook(
            $key,
            $label,
            $industry,
            $keywords,
            $pipeline,
            array_merge([['New inquiry', 'new_inquiry']], array_map(fn (string $s) => [$s], $stages)),
            array_map(fn (array $f) => array_filter(['label' => $f[0], 'type' => $f[1], 'options' => $f[2] ?? null]), $fields),
            $tags,
            $groups,
            array_map(fn (array $a) => ['name' => $a[0], 'minutes' => $a[1], 'description' => $a[2]], $appointments),
            $form,
            $this->messages(),
            $seeds,
        );
    }

    /** Wording shared by every playbook: merge tokens only, so no message states a fact the owner did not give. */
    private function messages(): array
    {
        return [
            ['key' => 'inquiry_reply', 'name' => 'Inquiry received', 'shortcut' => 'thanks',
                'sms' => 'Hi {{contact.first_name}}, thanks for reaching out to {{business.name}}. We got your message and will reply soon.',
                'subject' => 'Thanks for contacting {{business.name}}',
                'email' => "Hi {{contact.first_name}},\n\nThanks for reaching out to {{business.name}}. We have your inquiry and will get back to you soon.\n\n{{business.name}}"],
            ['key' => 'follow_up', 'name' => 'Follow up on inquiry', 'shortcut' => 'followup',
                'sms' => 'Hi {{contact.first_name}}, this is {{business.name}} following up. Do you have any questions for us?',
                'subject' => 'Following up from {{business.name}}',
                'email' => "Hi {{contact.first_name}},\n\nJust checking in about your inquiry. Is there anything we can answer for you?\n\n{{business.name}}"],
            ['key' => 'thank_you', 'name' => 'Thank you after the job', 'shortcut' => 'thankyou',
                'sms' => 'Thank you for choosing {{business.name}}, {{contact.first_name}}.',
                'subject' => 'Thank you from {{business.name}}',
                'email' => "Hi {{contact.first_name}},\n\nThank you for choosing {{business.name}}. We hope you enjoyed it.\n\n{{business.name}}"],
        ];
    }
}
