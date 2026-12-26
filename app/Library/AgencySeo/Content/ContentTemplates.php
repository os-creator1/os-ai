<?php

namespace App\Library\AgencySeo\Content;

/**
 * The free drafts. Every sentence is built from a recorded fact (name, services, city, served areas, phone, the
 * business's own photo descriptions). Nothing about prices, years, awards, availability, events or customers is ever
 * stated; where only the business knows, the draft says what to add.
 */
final class ContentTemplates
{
    /**
     * @param  array<string, mixed>  $f  ClientFacts
     * @param  array<string, mixed>  $spec  the slot: type, service, city, photo
     * @return array{title: string, body: string}
     */
    public static function write(array $f, array $spec): array
    {
        $name = $f['business']['name'];
        $service = $spec['service'];
        $city = $spec['city'];
        $lower = mb_strtolower($service);
        $contact = $f['business']['phone'] ? 'Call '.$f['business']['phone'].' or send an enquiry' : 'Send an enquiry';
        $photo = $spec['photo']['alt'] ?? '';
        $areas = array_values(array_diff($f['locations'][0]['areas'] ?? [], [$city]));
        $served = $areas === [] ? '' : ' We also serve '.self::list(array_slice($areas, 0, 5)).'.';
        $others = array_values(array_diff($f['services'], [$service]));

        return match ($spec['type']) {
            // Four different angles, so weekly posts about the same service are never the same text.
            // Google posts carry no phone number or link in the text (Google may remove them): the button does that.
            'gbp_post' => [
                'title' => [$service.' in '.$city, 'Planning '.$lower.' in '.$city.'?', 'Booking '.$lower.': what to send us', $service.': check your date'][(int) $spec['angle']],
                'body' => ($photo !== '' ? rtrim($photo, '.').'. ' : '').[
                    $name.' offers '.$lower.' in '.$city.'.'.$served.' Send an enquiry to check your date.',
                    'Planning an event in '.$city.'? Tell '.$name.' the date and venue and ask about '.$lower.'.'.$served,
                    'For a quick answer about '.$lower.', send the date, start time, venue and rough guest count.',
                    'Have a date in mind? Ask '.$name.' about '.$lower.' for your '.$city.' event.'.($others === [] ? '' : ' We also offer '.mb_strtolower(self::list(array_slice($others, 0, 3))).'.'),
                ][(int) $spec['angle']],
            ],
            'article' => self::article($spec['angle'], $name, $lower, $city, $contact),
            'service_page' => [
                'title' => $service.' in '.$city,
                'body' => "{$name} offers {$lower} in {$city}.{$served}\n\n## Planning your booking\n\nTell us the date, the venue and what you have in mind, and we will confirm what is possible.\n\n## Questions people ask\n\n### Where do you work?\n\n".($areas === [] ? "We are based around {$city}." : "Around {$city} and ".self::list(array_slice($areas, 0, 5)).'.')."\n\n### How do I check my date?\n\n{$contact}.".($others === [] ? '' : "\n\n## Related services\n\n- ".implode("\n- ", array_slice($others, 0, 4))),
            ],
            'location_page' => [
                'title' => $service.' in '.$city,
                'body' => "{$name} provides {$lower} in {$city}.\n\n## Events in {$city}\n\n".implode("\n\n", array_map(fn (array $p): string => rtrim($p['alt'], '.').'.', $spec['evidence']))."\n\n## Services available in {$city}\n\n- ".implode("\n- ", array_slice($f['services'], 0, 6))."\n\n## Check your date\n\n{$contact} and tell us the venue in {$city}.",
            ],
            'page_section' => [
                'title' => 'Booking '.$lower.': what to tell us',
                'body' => "To answer quickly we need:\n\n- the event date and start time\n- the venue or town\n- the kind of event and roughly how many guests\n- anything you have already decided\n\n{$contact}.",
            ],
            'faq' => [
                'title' => 'Frequently asked questions about '.$lower,
                'body' => "### Do you offer {$lower} in {$city}?\n\nYes. {$name} offers {$lower} in {$city}.{$served}\n\n### How do I check availability?\n\n{$contact} with your date and venue.".($others === [] ? '' : "\n\n### What else do you offer?\n\n".self::list(array_slice($others, 0, 5)).'.'),
            ],
            'internal_link' => [
                'title' => 'Link to the '.$lower.' page',
                'body' => 'See our '.$lower.' page for '.$city.'.',
            ],
        };
    }

    /**
     * A post written from a template the agency approved: {business}, {service} and {city} are filled from records.
     *
     * @return array{title: string, body: string}
     */
    public static function approved(string $template, array $f, array $spec): array
    {
        $body = strtr($template, ['{business}' => $f['business']['name'], '{service}' => mb_strtolower($spec['service']), '{city}' => $spec['city']]);

        return ['title' => $spec['service'].' in '.$spec['city'], 'body' => trim($body)];
    }

    /** Subjects for the monthly articles; each is a different piece, never the same text with a word swapped. */
    public const ANGLES = ['how', 'cost', 'venue', 'timing', 'checklist', 'questions', 'space', 'enquiry'];

    /** @return array{title: string, body: string} general planning advice only, long enough to publish */
    private static function article(string $angle, string $name, string $lower, string $city, string $contact): array
    {
        return match ($angle) {
            'how' => [
                'title' => "How to choose {$lower} in {$city}",
                'body' => "Choosing {$lower} is easier when you compare the same things for every provider. A short list of questions, asked the same way each time, shows the differences quickly and keeps the decision about your event rather than about whoever replied first.\n\n## Check real examples\n\nAsk to see work from events like yours. Look at the setup in the room, how guests are using it and whether the result is something you would be happy to share. Photos from a similar venue tell you more than a studio picture.\n\n## Ask what is included\n\nAsk about setup, staffing, timing, travel and packing down. Ask what happens if something goes wrong on the day and who your contact will be. Get the answer in writing so that two quotes can be compared line by line.\n\n## Confirm the practical details\n\nCheck how much space is needed, where the power comes from, when the team needs access and how payment works. Tell the venue early, because some venues ask for notice about deliveries or equipment.\n\n## Talk to {$name}\n\n{$contact} with your date and venue.",
            ],
            'cost' => [
                'title' => "What affects the cost of {$lower} in {$city}",
                'body' => "Prices for {$lower} depend on the details of the event, so two bookings on the same day can be quoted differently. These are the questions that usually change a quote, and having the answers ready gets you a clearer number sooner.\n\n## Date and length\n\nWhich day is it, and how many hours do you need? Say when guests arrive and when the busiest part of the event is, so the booking covers the time that matters rather than the whole evening.\n\n## Place\n\nName the venue and tell us about access: stairs, lifts, parking and loading times. The distance from {$city}, the room you will use and where the power sockets are can all affect what has to be brought and how long setup takes.\n\n## What is included\n\nAsk what comes with the booking and what costs extra. Staff, delivery, setup, personalisation and anything guests take away may be listed separately. Compare the same list across every quote before deciding which one is better value.\n\n## Talk to {$name}\n\n{$contact} with your date and venue.",
            ],
            'venue' => [
                'title' => "What to ask your venue before booking {$lower} in {$city}",
                'body' => "Your venue can save or cost you time on the day. Before you confirm {$lower}, ask the venue the questions below and pass the answers on, so nothing has to be solved while guests are arriving.\n\n## Access and timing\n\nAsk when suppliers may arrive, which entrance to use, whether there is a lift and where a vehicle can stop to unload. If the room is in use earlier in the day, ask for the exact time it becomes free.\n\n## Space and power\n\nAsk where the equipment can stand without blocking a doorway, a fire exit or the path to the bar. Check where the nearest sockets are, whether extension leads are allowed and whether the floor is level.\n\n## House rules\n\nSome venues have rules about sound, lighting, props, confetti or outside suppliers. Ask for them in writing and ask who on the venue team will be there on the day, so there is one person to speak to.\n\n## Talk to {$name}\n\n{$contact} with your date and venue.",
            ],
            'timing' => [
                'title' => "When {$lower} fits best during your {$city} event",
                'body' => "The same booking can feel busy or quiet depending on when it runs. A little planning around the rest of the programme helps guests find {$lower} without queuing through dinner or missing the speeches.\n\n## Look at the running order\n\nWrite down arrivals, food, speeches, any performances and the end time. The gaps between them are when people look for something to do. Avoid overlapping with moments where everyone should be in one place.\n\n## Think about your guests\n\nFamilies with children often leave earlier, while colleagues may arrive straight from work. Put the hours where most people will still be in the room, and tell guests where to go so it is not discovered at the end.\n\n## Leave room for setup\n\nSetup and packing down take time on either side of the booked hours. Ask how long is needed, check the venue allows it and keep the area clear beforehand, especially if the room changes layout during the day.\n\n## Talk to {$name}\n\n{$contact} with your date and venue.",
            ],
            'checklist' => [
                'title' => "A booking checklist for {$lower} in {$city}",
                'body' => "Use this list before you confirm {$lower}. It collects the details that are most often missing from a first enquiry and that usually lead to a second round of messages when they are left out.\n\n## The basics\n\nThe date, the start and finish time, the venue name and its address, and the kind of event you are planning. Add a rough number of guests and whether many of them are children, because that changes how things are run.\n\n## The venue\n\nWhere in the building it will go, how to get equipment there, where to unload and park, and where the power is. A photo of the space is often the quickest way to answer all of these at once.\n\n## Your choices\n\nAnything you want personalised, any colours or wording, and anything you definitely do not want. Say what you have already booked from other suppliers so timings and space do not clash, and who should be contacted on the day.\n\n## Talk to {$name}\n\n{$contact} with your date and venue.",
            ],
            'questions' => [
                'title' => "Questions to ask before booking {$lower} in {$city}",
                'body' => "A good enquiry gets answers, not only a price. These questions help you understand what you are actually booking when you look into {$lower}, and they work for comparing any two providers fairly.\n\n## About the booking\n\nWhat exactly is included, for how many hours, and what happens if the event runs late? Ask whether a deposit is needed, when the balance is due and what the cancellation terms are, and read them before paying anything.\n\n## About the day\n\nWho will be there, when will they arrive and how will you reach them? Ask what is needed from you or the venue, how long setup takes and what the plan is if a piece of equipment stops working.\n\n## About afterwards\n\nAsk what you or your guests receive after the event, how it is delivered and how long it stays available. If photos or personal details are involved, ask how they are stored, who can see them and how to have them removed.\n\n## Talk to {$name}\n\n{$contact} with your date and venue.",
            ],
            'space' => [
                'title' => "Planning the space for {$lower} in {$city}",
                'body' => "Finding the right spot makes a bigger difference than most people expect. Before your {$city} event, walk the room, or ask the venue for a plan, and decide where {$lower} should go.\n\n## Where guests already are\n\nA corner that nobody passes gets little use. Choose a place guests can see from the main area, without putting it where people queue for food or drinks. Good sight lines do more than signs.\n\n## What surrounds it\n\nAllow room to stand, wait and move past. Keep clear of doorways, exits and service routes. Think about noise, since a spot beside loud speakers makes it hard to talk, and about direct sunlight from large windows.\n\n## Power and floor\n\nCheck the nearest socket and how a cable would run without crossing a walkway. A firm level floor matters. For outdoor spaces ask about cover, ground conditions and what happens if the weather changes on the day.\n\n## Talk to {$name}\n\n{$contact} with your date and venue.",
            ],
            'enquiry' => [
                'title' => "What to include when you enquire about {$lower} in {$city}",
                'body' => "The quicker the first message is complete, the quicker you get a useful reply about {$lower}. You do not need every decision made; say what you know and what is still open.\n\n## Start with the event\n\nSay what you are celebrating or running, the date, the town or venue and the rough guest count. If the date or place is not fixed yet, give the options you are considering so availability can be checked for each.\n\n## Say what you hope for\n\nDescribe the feel you want, anything you have seen and liked, and any budget you are working within. Mention accessibility needs, young guests or a theme early, because they are easier to plan for at the start.\n\n## Make replying easy\n\nGive the best way and time to reach you, and say when you need to decide. If someone else is arranging the venue or paying, say so, and include them when the details are confirmed so nothing is agreed twice.\n\n## Talk to {$name}\n\n{$contact} with your date and venue.",
            ],
        };
    }

    public static function list(array $items): string
    {
        $items = array_values($items);
        $last = array_pop($items);

        return $items === [] ? (string) $last : implode(', ', $items).' and '.$last;
    }
}
