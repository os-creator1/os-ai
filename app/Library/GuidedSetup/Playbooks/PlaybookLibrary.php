<?php

namespace App\Library\GuidedSetup\Playbooks;

use App\Enums\Business\BusinessIndustry;

/** The playbooks that ship with MotionGrove. */
final class PlaybookLibrary implements PlaybookProvider
{
    private const EVENT_TYPES = ['Wedding', 'Birthday', 'Corporate', 'School', 'Other'];

    private const SESSION_TYPES = ['Portrait', 'Family', 'Headshot', 'Event', 'Product', 'Other'];

    private const PLANNING_TYPES = ['Wedding', 'Corporate', 'Private party', 'Fundraiser', 'Other'];

    public function playbooks(): array
    {
        return [
            $this->make('photo_booth', 'Photo booth business', BusinessIndustry::PhotoBoothService,
                ['photo booth', 'photobooth', '360 booth', 'mirror booth', 'selfie booth'],
                'Event bookings', ['Quote sent', 'Deposit paid', 'Booked', 'Event completed'],
                [['Event date', 'date'], ['Start time', 'text'], ['Duration (hours)', 'number'], ['Venue', 'text'], ['Event type', 'select', self::EVENT_TYPES], ['Guest count', 'number'], ['Booth type', 'text'], ['Backdrop', 'text'], ['Additional services', 'long_text']],
                ['Wedding', 'Corporate', 'Birthday', 'Repeat client'], ['Event inquiries', 'Booked clients'],
                [['Booking call', 15, 'A short call to check the date and choose a package.']],
                [['Event date', 'date', 'Event date'], ['Start time', 'text', 'Start time'], ['How many hours?', 'number', 'Duration (hours)'], ['Venue', 'text', 'Venue'], ['Event type', 'select', 'Event type', self::EVENT_TYPES], ['How many guests?', 'number', 'Guest count'], ['Which booth are you interested in?', 'text', 'Booth type'], ['Backdrop preference', 'text', 'Backdrop'], ['Anything else you would like?', 'textarea', 'Additional services']],
                ['photo booth rental {city}', 'wedding photo booth {city}', 'corporate event photo booth {city}']),
            $this->make('wedding_photography', 'Wedding photographer', BusinessIndustry::Photographer,
                ['wedding photograph', 'wedding photos', 'elopement', 'engagement session', 'bridal portraits'],
                'Weddings', ['Consultation booked', 'Proposal sent', 'Contract signed', 'Booked', 'Gallery delivered'],
                [['Wedding date', 'date'], ['Venue', 'text'], ['Partner name', 'text'], ['Hours of coverage', 'number'], ['Guest count', 'number']],
                ['Engagement', 'Elopement', 'Full day', 'Referral'], ['Wedding inquiries', 'Booked couples'],
                [['Consultation', 30, 'A call to hear about your day and check availability.'], ['Engagement session', 60, 'A relaxed photo session before the wedding.']],
                [['Wedding date', 'date', 'Wedding date'], ['Wedding venue', 'text', 'Venue'], ['Partner name', 'text', 'Partner name'], ['Hours of coverage', 'number', 'Hours of coverage'], ['How many guests?', 'number', 'Guest count'], ['Tell us about your day', 'textarea', null]],
                ['wedding photographer {city}', 'elopement photographer {city}', 'engagement photos {city}']),
            $this->make('general_photography', 'Photographer', BusinessIndustry::Photographer,
                ['photograph', 'photo studio', 'portrait', 'headshot', 'family session', 'newborn'],
                'Sessions', ['Contacted', 'Session booked', 'Editing', 'Delivered'],
                [['Session type', 'select', self::SESSION_TYPES], ['Preferred date', 'date'], ['Location', 'text']],
                ['Portrait', 'Family', 'Headshot', 'Commercial'], ['Session inquiries', 'Past clients'],
                [['Discovery call', 15, 'A short call to plan your session.'], ['Photo session', 60, 'Your photography session.']],
                [['What kind of session?', 'select', 'Session type', self::SESSION_TYPES], ['Preferred date', 'date', 'Preferred date'], ['Where would you like it?', 'text', 'Location'], ['Anything we should know?', 'textarea', null]],
                ['portrait photographer {city}', 'family photographer {city}', 'headshot photographer {city}']),
            $this->make('dj', 'DJ', BusinessIndustry::EventServices,
                ['disc jockey', ' dj ', 'djs', 'dj service', 'mobile dj', 'emcee'],
                'Event bookings', ['Call booked', 'Quote sent', 'Deposit paid', 'Booked', 'Event completed'],
                [['Event date', 'date'], ['Start time', 'text'], ['Duration (hours)', 'number'], ['Venue', 'text'], ['Event type', 'select', self::EVENT_TYPES], ['Guest count', 'number'], ['Music preferences', 'long_text']],
                ['Wedding', 'Corporate', 'School', 'Repeat client'], ['Event inquiries', 'Booked clients'],
                [['Consultation call', 30, 'A call about your event and the music you want.']],
                [['Event date', 'date', 'Event date'], ['Start time', 'text', 'Start time'], ['How many hours?', 'number', 'Duration (hours)'], ['Venue', 'text', 'Venue'], ['Event type', 'select', 'Event type', self::EVENT_TYPES], ['How many guests?', 'number', 'Guest count'], ['What music do you love?', 'textarea', 'Music preferences']],
                ['wedding dj {city}', 'dj hire {city}', 'corporate event dj {city}']),
            $this->make('event_rental', 'Event rental business', BusinessIndustry::EventServices,
                ['rental', 'rentals', 'tent', 'table and chair', 'bounce house', 'party hire', 'linens'],
                'Rental orders', ['Quote sent', 'Deposit paid', 'Delivery scheduled', 'Returned', 'Closed'],
                [['Event date', 'date'], ['Delivery address', 'text'], ['Items needed', 'long_text'], ['Guest count', 'number']],
                ['Delivery', 'Pickup', 'Corporate', 'Repeat client'], ['Rental inquiries', 'Customers'],
                [['Planning call', 20, 'A call to confirm items, delivery and setup.']],
                [['Event date', 'date', 'Event date'], ['Delivery address', 'text', 'Delivery address'], ['How many guests?', 'number', 'Guest count'], ['What would you like to rent?', 'textarea', 'Items needed']],
                ['party rentals {city}', 'tent rental {city}', 'table and chair rental {city}']),
            $this->make('event_planning', 'Event planner', BusinessIndustry::EventServices,
                ['event planner', 'event planning', 'wedding planner', 'wedding planning', 'day-of coordination', 'coordinator'],
                'Planning clients', ['Consultation booked', 'Proposal sent', 'Contract signed', 'Planning', 'Event completed'],
                [['Event date', 'date'], ['Event type', 'select', self::PLANNING_TYPES], ['Venue', 'text'], ['Budget', 'currency'], ['Guest count', 'number']],
                ['Full planning', 'Partial planning', 'Day-of', 'Referral'], ['Planning inquiries', 'Active clients'],
                [['Consultation', 45, 'A first conversation about your event.']],
                [['Event date', 'date', 'Event date'], ['What are you planning?', 'select', 'Event type', self::PLANNING_TYPES], ['Venue (if chosen)', 'text', 'Venue'], ['How many guests?', 'number', 'Guest count'], ['Approximate budget', 'currency', 'Budget'], ['Tell us more', 'textarea', null]],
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
     * @param  list<array{0: string, 1: string, 2: ?string, 3?: list<string>}>  $inquiry  [question, form type, contact field label it saves to, options]
     * @param  list<string>  $seeds
     */
    private function make(string $key, string $label, BusinessIndustry $industry, array $keywords, string $pipeline, array $stages, array $fields, array $tags, array $groups, array $appointments, array $inquiry, array $seeds): Playbook
    {
        $form = [];

        foreach ($inquiry as $i => [$question, $type, $field]) {
            $element = ['key' => 'detail_'.($i + 1), 'label' => $question, 'type' => $type, 'required' => false, 'maps_to' => $field];

            if (isset($inquiry[$i][3])) {
                $element['options'] = $inquiry[$i][3];
            }

            $form[] = $element;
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
            $this->messages(array_column($fields, 0)),
            $seeds,
        );
    }

    /** Wording shared by every playbook: merge tokens only, so no message states a fact the owner did not give. */
    private function messages(array $fields): array
    {
        $date = array_values(array_intersect($fields, ['Event date', 'Wedding date', 'Preferred date']))[0] ?? null;
        // "[[Label]]" becomes that contact field's own merge token when the template is created.
        $venue = in_array('Venue', $fields, true) ? ' at [[Venue]]' : '';
        $confirm = $date === null ? [] : [['key' => 'confirm_details', 'name' => 'Confirm event details', 'shortcut' => 'confirm',
            'sms' => "Hi {{contact.first_name}}, just confirming the details: [[{$date}]]{$venue}. Anything changed?",
            'subject' => 'Confirming your details with {{business.name}}',
            'email' => "Hi {{contact.first_name}},\n\nJust confirming what we have: [[{$date}]]{$venue}. Please let us know if anything has changed.\n\n{{business.name}}"]];

        return [...$confirm,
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
