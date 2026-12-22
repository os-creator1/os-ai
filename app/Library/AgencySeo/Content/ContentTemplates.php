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
            'gbp_post' => [
                'title' => [$service.' in '.$city, 'Planning '.$lower.' in '.$city.'?', 'Booking '.$lower.': what to send us', $service.': check your date'][(int) $spec['angle']],
                'body' => ($photo !== '' ? rtrim($photo, '.').'. ' : '').[
                    $name.' offers '.$lower.' in '.$city.'.'.$served.' '.$contact.' to check your date.',
                    'Planning an event in '.$city.'? Tell '.$name.' the date and venue and ask about '.$lower.'.'.$served.' '.$contact.'.',
                    'For a quick answer about '.$lower.', send the date, start time, venue and rough guest count. '.$contact.'.',
                    'Have a date in mind? Ask '.$name.' about '.$lower.' for your '.$city.' event.'.($others === [] ? '' : ' We also offer '.mb_strtolower(self::list(array_slice($others, 0, 3))).'.').' '.$contact.'.',
                ][(int) $spec['angle']],
            ],
            'article' => $spec['angle'] === 'cost' ? [
                'title' => 'What affects the cost of '.$lower.' in '.$city,
                'body' => "Prices for {$lower} depend on the details of the event. These are the questions that change a quote.\n\n## Date and length\n\nWhich day, and how many hours you need.\n\n## Place\n\nThe venue, its distance from {$city}, access and power.\n\n## What is included\n\nAsk what comes with the booking and what costs extra.\n\n## Get a quote\n\n{$contact} with your date and venue.",
            ] : [
                'title' => 'How to choose '.$lower.' in '.$city,
                'body' => "Choosing {$lower} is easier when you compare the same things for every provider.\n\n## Check real examples\n\nAsk to see work from events like yours.\n\n## Ask what is included\n\nSetup, staffing, timing and what happens if something goes wrong.\n\n## Confirm the practical details\n\nSpace, power, arrival time and payment terms.\n\n## Talk to {$name}\n\n{$contact}.",
            ],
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

    public static function list(array $items): string
    {
        $items = array_values($items);
        $last = array_pop($items);

        return $items === [] ? (string) $last : implode(', ', $items).' and '.$last;
    }
}
