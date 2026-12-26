<?php

namespace App\Library\AgencySeo;

/**
 * The versioned local-SEO rules engine (docs/seo/LOCAL-SEO-RULEBOOK.md is its human edition; a test keeps the two in
 * step). Every task raised for a client names one of these rules. To update for new research: change the entry, set
 * REVIEWED_ON and bump VERSION. A changed rule version re-evaluates pending recommendations, and nothing is promised:
 * a rule describes why something is worth doing, never a ranking outcome.
 *
 * `authority` keeps the three kinds of advice apart: google_policy (required, always wins), expert (published research,
 * mostly the Whitespark 2026 Local Search Ranking Factors survey) and experimental (worth testing, weak evidence).
 */
final class Rulebook
{
    public const VERSION = '2026.12.2';

    public const REVIEWED_ON = '2026-12-25';

    public const WHITESPARK = 'https://whitespark.ca/local-search-ranking-factors/';

    public const GBP_GUIDELINES = 'https://support.google.com/business/answer/3038177';

    public const GBP_API_POLICIES = 'https://developers.google.com/my-business/content/policies';

    public const REVIEW_POLICY = 'https://support.google.com/contributionpolicy/answer/7400114';

    public const SPAM_POLICIES = 'https://developers.google.com/search/docs/essentials/spam-policies';

    public const ESSENTIALS = 'https://developers.google.com/search/docs/essentials';

    /** @return array<string, array<string, mixed>> */
    public static function all(): array
    {
        static $rules = null;

        return $rules ??= collect([
                'GBP-CONNECT' => self::rule('gbp', 'critical', 'expert', 'high', self::WHITESPARK,
                    'Without a connected, verified Google Business Profile the business cannot compete in the map results, and MotionGrove cannot check or publish anything on it.',
                    'Whitespark 2026 ranks Google Business Profile signals as a leading group for map results.',
                    'Profile checks, posts, review replies and performance numbers become available.', 'low',
                    'The business owner signs in with Google', 'Connect the profile and finish Google verification.'),
                'GBP-CATEGORY' => self::rule('gbp', 'high', 'expert', 'high', self::WHITESPARK,
                    'The primary category is the top-scored map factor. An inaccurate one hurts, and so does changing an accurate one to chase a keyword.',
                    'Whitespark 2026: Primary GBP Category is Local Pack factor #1; Incorrect Primary Category is a top negative factor.',
                    'The profile is eligible for the searches that match what the business really does.', 'medium',
                    'Manual change on Google (no category write is supported)', 'Confirm the category matches the main business; add other real services as secondary categories.'),
                'GBP-SERVICES' => self::rule('gbp', 'normal', 'expert', 'medium', self::WHITESPARK,
                    'Services listed on the profile help Google match it to the jobs the business really does.',
                    'Whitespark 2026 ranks predefined services 22nd of 187 for map results. The one published test behind it is a single business (Shaw, 2023).',
                    'Better matching for service searches.', 'low', 'Manual change on Google',
                    'Add only services the business actually offers, using Google\'s predefined services where they exist.'),
                'GBP-HOURS' => self::rule('gbp', 'normal', 'expert', 'high', self::WHITESPARK,
                    'Being open at the time of the search is a strong factor, but only hours the business really keeps may be listed.',
                    'Whitespark 2026: Business is Open at Time of Search is Local Pack factor #5.',
                    'Accurate visibility during real opening hours.', 'low', 'Manual change on Google',
                    'Set the true business and special hours.'),
                'GBP-WEBSITE' => self::rule('gbp', 'high', 'google_policy', 'high', self::GBP_GUIDELINES,
                    'The profile should link to the business\'s own current website.',
                    'Google\'s guidelines require accurate business information, including the website.',
                    'Visitors from the profile reach the right site.', 'low', 'Manual change on Google',
                    'Point the profile\'s website link at the current site.'),
                'GBP-POST' => self::rule('gbp', 'low', 'experimental', 'low', self::GBP_GUIDELINES,
                    'Posts and photos keep the profile current for people comparing providers. Posting frequency is not a guaranteed ranking factor.',
                    'Whitespark 2026 experts rank post signals near the bottom for map results (about 148th to 168th of 187 factors). No test shows that post frequency lifts rankings; there is no posting quota.',
                    'A fresher profile and a clear call to book.', 'low',
                    'Prior express consent for each publish (Business Profile API policy)', 'Approve the drafted post or photo.'),
                'REV-LINK' => self::rule('review', 'high', 'expert', 'medium', self::WHITESPARK,
                    'A review link makes it easy for every customer to leave a review.',
                    'Review quantity, rating and recency are leading Whitespark factors.',
                    'Review requests can be sent.', 'low', 'Google connection or a saved link', 'Save the review link.'),
                'REV-AUTO' => self::rule('review', 'high', 'google_policy', 'high', self::REVIEW_POLICY,
                    'A steady flow of reviews from all customers, asked the same way, with no incentive and no filtering.',
                    'Whitespark 2026: review quantity, recency and a sustained influx are top factors. Google bans incentives and selective solicitation.',
                    'A sustained, honest stream of new reviews.', 'medium',
                    'Customer messaging approval; consent and unsubscribe rules apply', 'Enable the automatic request after every completed event.'),
                'REV-REPLY' => self::rule('review', 'normal', 'google_policy', 'high', self::GBP_API_POLICIES,
                    'Replying shows future customers the business listens. Replies may only be published with the owner\'s prior consent.',
                    'Business Profile API policy requires prior specific and express consent for review replies.',
                    'A higher response rate.', 'low', 'Approval of each reply', 'Approve or edit the drafted reply.'),
                'RANK-TRACK' => self::rule('paid', 'normal', 'expert', 'high', self::WHITESPARK,
                    'Without tracked searches there is no way to see whether the work is helping.',
                    'Rank measurement is the basis of every local SEO programme.',
                    'Weekly positions for the searches that bring bookings.', 'low',
                    'Spending approval by the agency owner', 'Approve the keyword tracking package.'),
                'RANK-DROP' => self::rule('content', 'high', 'expert', 'medium', self::WHITESPARK,
                    'A position that fell is cheaper to win back early.', 'Measured by MotionGrove\'s own rank checks.',
                    'Recover lost visibility.', 'low', 'None for the check', 'Review the matching page and profile for what changed.'),
                'RANK-NEAR' => self::rule('content', 'normal', 'expert', 'medium', self::WHITESPARK,
                    'A search just outside the top three is the nearest win.',
                    'Whitespark 2026: city relevance of content and internal linking are leading organic factors.',
                    'A better chance of reaching the top three; not guaranteed.', 'low', 'None for the check',
                    'Strengthen the page for that service and area with real examples and internal links.'),
                'WEB-EXISTS' => self::rule('web', 'high', 'expert', 'high', self::WHITESPARK,
                    'A local business needs a site of its own to rank in organic results and to support the profile.',
                    'Organic factors in Whitespark 2026 are all website-based.', 'Eligibility for organic results.', 'low',
                    'Publishing approval', 'Publish a website or record the existing address.'),
                'WEB-TITLE' => self::rule('web', 'high', 'expert', 'high', self::WHITESPARK,
                    'The title is the headline people see on Google. It should name the service and the place.',
                    'Whitespark 2026: keywords in the landing-page title tag are a top map and organic factor.',
                    'Clearer results and better relevance.', 'low', 'Publishing approval', 'Apply the proposed title.'),
                'WEB-META' => self::rule('web', 'normal', 'expert', 'medium', self::ESSENTIALS,
                    'Without a description Google picks page text for the result snippet.',
                    'Google Search Essentials recommends descriptive meta descriptions. It affects clicks, not ranking.',
                    'Clearer search snippets.', 'low', 'Publishing approval', 'Apply the proposed description.'),
                'WEB-H1' => self::rule('web', 'normal', 'expert', 'medium', self::WHITESPARK,
                    'One clear heading tells visitors and Google what the page is about.',
                    'Whitespark 2026: keywords in headings are a leading organic factor.',
                    'Clearer page topic.', 'low', 'Publishing approval', 'Give the page one descriptive H1.'),
                'WEB-ALT' => self::rule('web', 'low', 'google_policy', 'high', self::ESSENTIALS,
                    'Alt text describes images to screen readers and search engines.',
                    'Google image guidance asks for descriptive alt text without keyword stuffing.',
                    'Accessibility and image understanding.', 'low', 'Publishing approval', 'Describe each image.'),
                'WEB-SCHEMA' => self::rule('web', 'normal', 'expert', 'medium', self::ESSENTIALS,
                    'LocalBusiness structured data states the business details in a form search engines can read.',
                    'Google supports LocalBusiness structured data; it must match the visible content.',
                    'Accurate business details in search.', 'low', 'Publishing approval', 'Add matching LocalBusiness markup.'),
                'WEB-TECH' => self::rule('web', 'high', 'google_policy', 'high', self::ESSENTIALS,
                    'Pages that fail, are blocked from indexing or link to nothing cannot perform.',
                    'Google Search technical requirements.', 'Pages can be found and used.', 'low',
                    'Publishing approval', 'Fix the listed technical problems.'),
                'WEB-PAGE' => self::rule('content', 'normal', 'expert', 'high', self::WHITESPARK,
                    'Each real service deserves its own useful page. Thin or copied city pages are spam.',
                    'Whitespark 2026: Dedicated Page for Each Service is the #1 local organic factor. Google treats doorway and scaled content as spam.',
                    'The service can rank on its own.', 'medium', 'Publishing approval',
                    'Write one page for the service with real details and examples.'),
                'CONT-ARTICLE' => self::rule('content', 'low', 'google_policy', 'high', self::SPAM_POLICIES,
                    'Helpful articles answer real buying questions. Mass-produced pages are spam.',
                    'Google scaled content abuse policy.', 'More useful entry points from search.', 'medium',
                    'Publishing approval', 'Read, edit and publish the draft.'),
                'CIT-NAP' => self::rule('citation', 'normal', 'expert', 'medium', self::WHITESPARK,
                    'Wrong names, addresses or phone numbers on directories confuse customers and search engines.',
                    'Whitespark 2026: NAP consistency and citations remain factors, and matter more for AI search.',
                    'Consistent business details.', 'low', 'External directory submission approval',
                    'Correct the listing on the directory.'),
                'GBP-DESCRIPTION' => self::rule('gbp', 'normal', 'google_policy', 'high', self::GBP_GUIDELINES,
                    'The description tells people what the business does. It is not a ranking factor to stuff with keywords.',
                    'Google allows up to 750 characters, no links or promotions.',
                    'Clearer profile for people comparing providers.', 'low', 'Approval of the text', 'Approve or edit the description.'),
                'GBP-PHONE' => self::rule('gbp', 'high', 'google_policy', 'high', self::GBP_GUIDELINES,
                    'Customers must reach the real business; conflicting numbers lose enquiries.',
                    'Google requires accurate business information.',
                    'Calls reach the business.', 'medium', 'Approval of the change', 'Send the recorded phone number.'),
                'GBP-SPECIAL-HOURS' => self::rule('gbp', 'normal', 'google_policy', 'high', self::GBP_GUIDELINES,
                    'Wrong holiday hours send customers to a closed business.',
                    'Google recommends setting special hours for holidays.',
                    'Accurate holiday hours.', 'low', 'Manual: only the business knows', 'Set or confirm special hours.'),
                'GBP-REQUEST' => self::rule('gbp', 'normal', 'google_policy', 'high', self::GBP_API_POLICIES,
                    'Someone with authority over this client asked for this profile change.',
                    'Google requires the business\'s specific consent for changes to its profile.',
                    'The profile says what the business asked it to say.', 'medium', 'Approval of the change', 'Check the before and after, then approve.'),
                'GBP-APPOINTMENT' => self::rule('gbp', 'normal', 'expert', 'medium', self::WHITESPARK,
                    'A booking link gives searchers a direct way to act.',
                    'Recommended profile completeness; no ranking claim.',
                    'Easier booking from the profile.', 'low', 'Approval of the link', 'Add the booking link.'),
                'GBP-AREAS' => self::rule('gbp', 'normal', 'google_policy', 'high', self::GBP_GUIDELINES,
                    'Service-area businesses should state the areas they really serve.',
                    'Google allows up to 20 service areas; they do not extend ranking radius.',
                    'Customers see that the business comes to them.', 'low', 'Manual on Google', 'Add the real service areas.'),
                'GBP-PHOTOS' => self::rule('gbp', 'low', 'expert', 'medium', self::GBP_GUIDELINES,
                    'Recent real photos help people choose.',
                    'Google recommends adding photos of real work; frequency is not a proven ranking factor.',
                    'A more convincing profile.', 'low', 'Real photos from the business', 'Upload recent event photos.'),
                'GBP-DUPLICATE' => self::rule('gbp', 'high', 'google_policy', 'high', self::GBP_GUIDELINES,
                    'Duplicate listings split reviews and can get a profile suspended.',
                    'Google allows one profile per business.',
                    'One clean listing.', 'medium', 'Manual report to Google', 'Check and report the duplicate.'),
                'DATA-CONSISTENCY' => self::rule('gbp', 'high', 'google_policy', 'high', self::GBP_GUIDELINES,
                    'The name must match the real-world business name.',
                    'Google forbids keywords or extra text in the business name.',
                    'No suspension risk from a wrong name.', 'high', 'Manual decision', 'Make both records show the true name.'),
                'CONT-GBPCAL' => self::rule('content', 'low', 'experimental', 'low', self::GBP_API_POLICIES,
                    'Regular truthful posts keep the profile current.',
                    'No published evidence that posting frequency alone lifts rankings.',
                    'An active profile with a clear call to book.', 'low', 'Approval of each post', 'Edit and approve the post.'),
                'CONT-SERVICE' => self::rule('content', 'high', 'expert', 'high', self::WHITESPARK,
                    'A real service without its own page is hard to find.',
                    'Whitespark 2026: a dedicated page for each service is the top local organic factor.',
                    'The service can rank on its own.', 'medium', 'Publishing approval', 'Add real details and examples, then approve.'),
                'CONT-LOCATION' => self::rule('content', 'low', 'google_policy', 'high', self::SPAM_POLICIES,
                    'A town page is only worth publishing with real work from that town.',
                    'Google treats city-swapped pages as doorway spam.',
                    'Relevance for a town the business really serves.', 'high', 'Publishing approval', 'Check the page is genuinely about that town, then approve.'),
                'CONT-IMPROVE' => self::rule('content', 'normal', 'expert', 'medium', self::WHITESPARK,
                    'Pages that answer booking questions serve visitors better.',
                    'Whitespark 2026: relevance and depth of service content matter.',
                    'Better enquiries.', 'low', 'Publishing approval', 'Check the facts and approve.'),
                'CONT-FAQ' => self::rule('content', 'low', 'expert', 'medium', self::ESSENTIALS,
                    'Short honest answers help visitors decide.',
                    'Google Search Essentials: helpful, people-first content.',
                    'Fewer repeated questions.', 'low', 'Publishing approval', 'Add the answers only you know, then approve.'),
                'CONT-LINKS' => self::rule('content', 'normal', 'expert', 'medium', self::WHITESPARK,
                    'Pages nobody links to are found less.',
                    'Whitespark 2026: internal linking is a leading local organic factor.',
                    'Visitors and search engines reach the page.', 'low', 'Publishing approval', 'Approve the link.'),
                'GEO-WEAK' => self::rule('content', 'normal', 'expert', 'medium', self::WHITESPARK,
                    'A scan shows where around town the business is not visible.',
                    'Measured map grid positions; proximity limits what is achievable.',
                    'Effort goes where visibility is weakest.', 'low', 'None', 'Publish real work and earn reviews from that side.'),
                'DATA-MISSING' => self::rule('web', 'high', 'google_policy', 'high', self::GBP_GUIDELINES,
                    'SEO work must use verified facts. Missing facts are asked for once, never invented.',
                    'Google requires accurate representation of the business.', 'Everything else can be prepared correctly.', 'low',
                    'Agency or client input', 'Add the missing information.'),
            ])->map(fn (array $r, string $id): array => $r + ['effect' => self::EFFECTS[$id] ?? 'ranking',
                'applies_to' => 'All local service businesses', 'reviewed_on' => self::REVIEWED_ON])->all();
    }

    /**
     * What following a rule is mainly for. "ranking" means experts associate it with being found, never that it will
     * move a position; "conversion" means it helps someone who already found the business choose it.
     */
    private const EFFECTS = [
        'GBP-WEBSITE' => 'conversion', 'GBP-POST' => 'conversion', 'CONT-GBPCAL' => 'conversion', 'REV-LINK' => 'both', 'REV-AUTO' => 'both',
        'REV-REPLY' => 'conversion', 'GBP-PHOTOS' => 'conversion', 'GBP-APPOINTMENT' => 'conversion', 'GBP-DESCRIPTION' => 'conversion',
        'GBP-PHONE' => 'conversion', 'GBP-SPECIAL-HOURS' => 'conversion', 'GBP-AREAS' => 'conversion', 'WEB-META' => 'conversion',
        'WEB-ALT' => 'compliance', 'CONT-FAQ' => 'conversion', 'CONT-IMPROVE' => 'conversion', 'GBP-DUPLICATE' => 'compliance',
        'DATA-CONSISTENCY' => 'compliance', 'CONT-LOCATION' => 'compliance', 'CONT-ARTICLE' => 'compliance', 'GBP-REQUEST' => 'compliance',
        'DATA-MISSING' => 'compliance', 'GBP-CONNECT' => 'measurement', 'RANK-TRACK' => 'measurement', 'RANK-DROP' => 'measurement',
    ];

    /** @return array<string, mixed> */
    public static function get(string $id): array
    {
        return self::all()[$id] ?? throw new \InvalidArgumentException("Unknown SEO rule {$id}");
    }

    /** @return array<string, mixed> */
    private static function rule(string $category, string $priority, string $authority, string $confidence, string $source,
        string $reason, string $evidence, string $benefit, string $risk, string $permissions, string $action): array
    {
        return compact('category', 'priority', 'authority', 'confidence', 'source', 'reason', 'evidence', 'benefit', 'risk', 'permissions', 'action');
    }
}
