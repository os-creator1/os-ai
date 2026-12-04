<?php

namespace Tests\Support\WebsiteAcceptance;

/**
 * The exact wizard inputs used to build the Kaleb reference website in an ISOLATED local business (test database only).
 * Text is the business's own published marketing copy; media are referenced by the SHA256SUMS file names of the original asset archive
 * (an env-pointed directory, never committed).
 * Every photo is the already-optimised WebP rendition the reference site itself serves (authorised by the owner; delivered byte for byte). The animated GIF badge is uploaded as the GIF itself (an award badge may be a GIF; it is stored and delivered byte for byte, so its frames and timing are kept). Earlier text: three badge originals are AVIF and one is a GIF on the source CDN (the uploader accepts JPEG/PNG/WebP only): they are supplied as lossless PNG conversions (GIF: first frame), listed in the same SHA256SUMS. Nothing here is read by the shared template or renderer.
 */
final class KalebReferenceInputs
{
    /** @return array<string, mixed> */
    public static function all(): array
    {
        return [
            'business' => ['name' => 'Kaleb Hill Photo Booth', 'phone' => '601-307-1864', 'email' => 'Kaleb@kalebhill.com'],
            'location' => ['city' => 'Petal', 'region' => 'MS', 'country_code' => 'US'],
            'cities' => ['Petal, MS', 'Ocean Springs, MS', 'Hattiesburg, MS', 'Laurel, MS', 'Biloxi, MS', 'Gulfport, MS', 'Jackson, MS'],
            'copy' => [
                'announcement_text' => 'NOW BOOKING OUT FOR POPULAR DATES IN 2026',
                'hero_eyebrow' => 'Your Premiere',
                'hero_headline' => 'Luxury Wedding, Corporate & Party Photo Booth Rentals',
                'intro_heading' => 'We Make Every Event *Extraordinary!*',
                'services_heading' => 'Our Photo Booth *Experience*',
                'services_eyebrow' => 'EXPLORE OUR PACKAGE',
                'services_intro' => 'Our photo booths are anything but ordinary - they’re uniquely designed to add that extra flair your event deserves! From modern digital experiences to classic glam, our booths seamlessly match any theme, ensuring unforgettable memories and endless fun for your guests.',
                'booth_label' => 'PACKAGE',
                'availability_heading' => 'Check Availability For Your Event Date!',
                'availability_body' => "Don't miss out on our most popular dates - check availability and secure your spot!",
                'features_heading' => 'All Of Our Package Include The Following Features',
                'feature_links' => "Backdrops | PREVIEW OUR COLLECTION → | backdrops\nRed Carpet | PREVIEW OUR GALLERY → | gallery\nPrivate Online Gallery | VIEW PAST EVENTS | gallery | button",
                'reviews_heading' => '*Reviews*',
                'reviews_intro' => 'We proudly provide luxury Photo Booth rentals for weddings, corporate events, private parties, and celebrations throughout Petal, Ocean Springs, Hattiesburg, Laurel, Biloxi, and surrounding Mississippi communities.',
                'menu_labels' => "Magiv Mirror Photo Booth | Magic Mirror Photo Booth\nPetal, MS | Petal\nOcean Springs, MS | Ocean Springs\nHattiesburg, MS | Hattiesburg\nLaurel, MS | Laurel\nBiloxi, MS | Biloxi\nGulfport, MS | Gulfport\nJackson, MS | Jackson",
                'events_link_marker' => '👆',
                'badge_links' => "3 | https://www.bluffsbayous.com/index.html\n4 | https://www.hubcityspokes.com/e-editions/magazine\n5 | https://mismag.com/",
                'events_heading' => '*Event Types*',
                'areas_heading' => '*Areas We Serve*',
                'area_link_suffix' => 'Photo Booth Rental',
                'areas_button' => 'View Past Events',
                'faq_heading' => 'FAQs',
                'gallery_page_heading' => 'See Some Of Our Favorite Events 🤩',
                'gallery_page_text' => 'Browse wedding, corporate, and party Photo Booth experiences throughout Mississippi.',
                'backdrops_page_heading' => 'Premium Backdrops',
                'backdrops_page_text' => "Included in all of our packages (Size 8x8)\nChoose from luxury wedding backdrops, corporate event backdrops, glam booth walls, hedge walls, neon signs...",
                'closing_eyebrow' => 'Spots are filling up fast!',
                'closing_heading' => 'Secure My Booth!',
                'closing_note' => "Let's party!",
                'footer_taglines' => 'Smile., Socialize., SenD.',
                'footer_service_line' => 'Serving Mississippi, West Alabama and East Louisiana',
                'footer_copyright' => '© Copyright 2024. Kaleb Hill Photo Booth All rights reserved.',
                'hero_subtitle' => 'Premium Photo Booth experiences for weddings, corporate events, parties, and celebrations throughout Petal and surrounding Mississippi communities.',
            ],
            'about' => "Step into a world where your special occasions are elevated to extraordinary heights with our exceptional photo booths. Each booth is a masterpiece of design, tailored to infuse your event with that added touch of distinctiveness it so richly deserves. Whether you're looking for the sleek sophistication of modern digital technology or the timeless elegance of classic glamour, our booths are engineered to complement any theme and enhance the atmosphere of your celebration.",
            'booth' => [
                'name' => 'Magiv Mirror Photo Booth',
                'description' => "Our interactive Magic Mirror Photo Booth rental features studio-quality lighting, instant prints, custom photo templates, digital sharing, and interactive touch-screen experiences designed for weddings, corporate events, birthday parties, school events, and private celebrations throughout Mississippi.\n\nEnhance your event with premium add-ons including custom backdrops, red carpet setups, stanchions, themed props, branded overlays, and personalized print designs. Guests can instantly print and share photos while enjoying an engaging photo booth experience that creates memorable keepsakes for every event.",
                'cover' => '36e19405-9f98-4bc5-920a-71903591551c-r1200.webp',
                'extras' => ['62daeb22-62ef-49da-ab11-12f46a70b88a-r1200.webp'],
            ],
            'events' => ['Wedding Photo Booth Rental', 'Corporate Photo Booth Rental', 'Party Photo Booth Rental'],
            'testimonials' => [
                ['quote' => "Kaleb was kind, fun and professional! He made us all feel at ease on our big day and was very accommodating to whatever we needed! Wish we could give more than 5 stars. He’s also easy to communicate with and responds very quick! His pricing was very fair and the pictures were OUTSTANDING!", 'author_name' => 'Molley W.', 'author_title' => ''],
                ['quote' => "One of the biggest reasons we chose Kaleb was the value. He offered the exact style we were looking for at a price that worked for our budget, and we got so much more than we expected. We’re beyond happy with the results. Highly, highly recommend!", 'author_name' => 'Lauren R.', 'author_title' => ''],
                ['quote' => "Kaleb was so awesome! I am in love with our wedding photos, and he was very professional and efficient during such a stressful time. I highly recommend!!", 'author_name' => 'Hannah C.', 'author_title' => ''],
            ],
            'faq' => [
                ['question' => 'HOW MANY PHOTOS/PRINTS CAN I HAVE DURING MY EVENT?', 'answer' => 'Unlimited prints! And you will also get an online gallery with all the prints PLUS every single photo taken during the event!'],
                ['question' => 'HOW LONG DOES IT TAKE TO SET UP THE BOOTH?', 'answer' => 'Allow an hour for set up and 1/2 hour for pack down.'],
                ['question' => 'WILL THERE BE SOMEONE TO HELP US OPERATE THE BOOTH?', 'answer' => 'Yes, we will have someone from our team on site for the whole time the booth is hired.'],
                ['question' => 'IS THE SET UP TIME INCLUDED IN THE PACKAGES?', 'answer' => 'The booth is set up an hour before the run time starts and is all included in the cost. If you book a 3 hour package, that is 1 hour for setup and 3 hours of run time.'],
                ['question' => 'CAN WE SUPPLY OUR OWN BACKDROP?', 'answer' => 'Definitely. Choose a non reflective surface if possible. Good idea to brainstorm with your stylist as well.'],
                ['question' => 'DIMENSIONS', 'answer' => 'We need at least 10 by 10 feet of space, access to a single power outlet, and level ground. Please note that our backdrop stands are 8 feet tall.'],
            ],
            // Media: hero/cover first, then the availability strip photos; badges are the award/publication logos.
            'gallery' => ['9533d87b-ac02-4b15-98fd-560bb0fe3427-r1200.webp', '5b48f92f-bce8-439d-8fa0-4a28b5815838-r1200.webp', '39c74dc4-3d35-4724-9e2f-1f06fa55d805-r1200.webp', 'd2642a0b-5846-49a3-8339-aed8096f5e60-r1200.webp', 'e9a9e6f3-e14f-49ce-a3ef-5948da22d143-r1200.webp'],
            'badges' => ['f3171aef-8b93-4634-bb0d-7c2aa8e006de-r1200.webp', '4c3e5806-6e9e-41dd-a622-adcfad303c55-r1200.webp', '80fb2bee-2152-40bf-b900-f8065b2aa563-r1200.webp', 'f00c2b49-a3dc-444d-bd1e-575ffb9dd615-r1200.webp', 'f4e15d3a-f954-4a99-a209-9769816015eb-r1200.webp', '2488d1e3-0af3-44da-b68d-ee6d1c537f61.gif'],
            // The two small line-art marks above the dark introduction and the availability headings.
            'icons' => ['68f8f14942c58cfb3b32ca8b-r1200.png', '036534ce-4d34-41cb-b5d1-2a0c424daaff-r1200.webp', '04fc9dde-debb-4b94-9c26-1b59f0e6d140-r1200.webp'],
            // Feature rows (the owner's backdrops/setups, each with its own photo and wording).
            // The Backdrops page's own backdrops (category "backdrop"): captioned photos, separate from the home page's feature rows.
            'backdrop_catalog' => [
                ['name' => 'WOOD', 'description' => '', 'photo' => '698289732dd985477fd517dc-r1200.webp', 'alt' => 'Rustic wooden plank photo booth backdrop'],
                ['name' => 'GOLD', 'description' => '', 'photo' => '6982896d7cf44b7623c0c0b8-r1200.jpg', 'alt' => 'Gold sequin photo booth backdrop'],
                ['name' => 'CURTAINS', 'description' => '', 'photo' => '6982896a2dd985dbe6d516f8-r1200.webp', 'alt' => 'Red velvet curtain photo booth backdrop'],
                ['name' => 'SILVER', 'description' => '', 'photo' => '69828966c05d6504795288a1-r1200.jpg', 'alt' => 'Silver sequin photo booth backdrop'],
                ['name' => 'FLOWERS', 'description' => '', 'photo' => '698289632dd985faa6d51648-r1200.jpg', 'alt' => 'Pink and white floral photo booth backdrop'],
                ['name' => 'BRICK', 'description' => '', 'photo' => '698289600708e4c48075b4a4-r1200.jpg', 'alt' => 'Rustic brick wall photo booth backdrop'],
            ],
            'features' => [
                ['name' => 'Backdrops', 'description' => 'Chic modern backdrops included in all of our photo booth packages. Preview our collection or let us create a custom decor to impeccably match your theme.', 'photo' => '11fec8c0-3457-4f09-9f81-139d0791b222-r1200.webp'],
                ['name' => 'Stanchions', 'description' => 'We can create the perfect entrance experience to match your vision! Choose from our selection of elegant stanchions or share your theme, and we’ll help design a red-carpet setup that complements your style beautifully. Add sophistication, and a touch of luxury to your event.', 'photo' => '77f58ba9-25fd-4507-83d9-f2ee15ac90e2-r1200.webp'],
                ['name' => 'Premium Props', 'description' => 'We offer premium quality and fun props to bring out the fun-loving side of your guests! You can select from several fun props packages that we offer. Every package includes classy acrylic wedding signs, sassy glasses, fun headpieces, and interactive accessories!', 'photo' => '66523a3b-61f6-4904-a9e0-5fdf16424e92-r1200.webp'],
                ['name' => 'Red Carpet', 'description' => 'Create a grand entrance your guests will never forget! Choose from our red carpet options or share your vision, and we’ll tailor the look to perfectly match your event’s theme and style. Our red carpet adds a luxurious, show-stopping touch that makes every guest feel like a VIP.', 'photo' => '1c3f3634-aea7-497e-898c-ec1f99298f3c-r1200.webp'],
                ['name' => 'Private Online Gallery', 'description' => 'On top of the instant sharing options at the event you will also receive the following day a private gallery with all photos! YES, all of them! Meaning not only the overlay prints but every single photo taken during the night.', 'photo' => 'ab2cd059-94ee-49f9-b749-66cec9ccd165-r1200.webp'],
            ],
            'closing_background' => '68694dccb1dd8116c73b735c-r1200.webp',
            'logo' => '6adcba2c736386d0dc9f98cb-r1200.webp',
            // Each destination page's own content and the legal documents (all optional in the wizard).
            'page_content' => self::pageContent(),
            'legal' => self::legal(),
            'gallery_page' => self::galleryPagePhotos(),
        ];
    }

    /** @return array<string, mixed> the reference's per-page owner content, as captured from its published pages (file names for photos) */
    private static function pagesFile(): array
    {
        static $data = null;

        return $data ??= (array) json_decode((string) file_get_contents(__DIR__ . '/kaleb-pages.json'), true);
    }

    /**
     * The owner's content for each destination page, keyed `event:<name>`, `area:<name>` or `booth:<name>` (PageContent fields; photos are file names).
     *
     * @return array<string, array<string, mixed>>
     */
    public static function pageContent(): array
    {
        return (array) (self::pagesFile()['pages'] ?? []);
    }

    /** @return array<string, array{title: string, body: string}> the owner's legal documents by kind */
    public static function legal(): array
    {
        return (array) (self::pagesFile()['legal'] ?? []);
    }

    /** @return array<int, string> the photos of the reference's own Gallery page, in order */
    public static function galleryPagePhotos(): array
    {
        return array_values((array) (self::pagesFile()['gallery_page'] ?? []));
    }

    /** @return array<string, string> the reference Gallery tiles' shapes by file (wide or square) */
    public static function galleryPageShapes(): array
    {
        return (array) (self::pagesFile()['gallery_page_shapes'] ?? []);
    }

    /**
     * Every photo file the page content refers to, once each.
     *
     * @param  array<string, array<string, mixed>>  $pages
     * @return array<int, string>
     */
    public static function pagePhotoFiles(array $pages): array
    {
        $files = [];

        foreach ($pages as $content) {
            foreach (['hero_photo', 'cta_photo'] as $key) {
                if (! empty($content[$key])) {
                    $files[] = $content[$key];
                }
            }
            foreach (['photos', 'booth_photos'] as $listKey) {
                foreach ((array) ($content[$listKey] ?? []) as $file) {
                    $files[] = $file;
                }
            }
        }

        return array_values(array_unique($files));
    }

    /** Strings that belong to the first business only; no page of any other business may contain them. */
    public static function tokensOfTheFirstBusiness(): array
    {
        return ['Kaleb', 'kalebhill', '601-307-1864', '307-1864', 'Petal', 'Mississippi', 'Ocean Springs', 'Hattiesburg', 'Laurel', 'Biloxi', 'Gulfport', 'Magiv', 'Molley', 'Lauren R', 'Hannah C', 'Sandy & Brenden', 'Louisiana', 'West Alabama'];
    }

    /** A second, unrelated business entering its own information (no archive media: authorised fixture photos). @return array<string, mixed> */
    public static function otherBusiness(): array
    {
        $in = self::all();
        $in['business'] = ['name' => 'Harbor Light Booths', 'phone' => '555-010-4242', 'email' => 'hello@harborlight.example'];
        $in['location'] = ['city' => 'Stillwater', 'region' => 'OK', 'country_code' => 'US'];
        $in['cities'] = ['Stillwater, OK', 'Perkins, OK', 'Cushing, OK'];
        $in['copy'] = [
            'announcement_text' => 'NOW BOOKING SUMMER DATES',
            'intro_heading' => 'We Make Parties *Memorable*',
            'services_heading' => 'Our Booth *Lineup*', 'services_eyebrow' => 'MEET THE BOOTH', 'services_intro' => 'Owner wording for another business.', 'booth_label' => 'FEATURED',
            'hero_eyebrow' => 'Hello Stillwater', 'hero_headline' => 'Photo Booths For Every Celebration', 'hero_subtitle' => 'Fun booths for Stillwater and nearby towns.',
            'availability_heading' => 'Pick Your Date', 'availability_body' => 'Dates fill early.', 'features_heading' => 'Every Rental Includes',
            'feature_links' => "Warm Glow Wall | SEE THE WALLS | backdrops",
            'reviews_heading' => '*Kind Words*', 'reviews_intro' => 'What our guests say.', 'events_heading' => '*Events*', 'areas_heading' => '*Places*', 'area_link_suffix' => 'Booth Rental', 'areas_button' => 'See Our Gallery',
            'faq_heading' => 'Questions', 'closing_eyebrow' => 'Calendar filling', 'closing_heading' => 'Book Harbor Light', 'closing_note' => 'Cheers!',
            'footer_taglines' => 'Pose., Print., Share.', 'footer_service_line' => 'Serving north-central Oklahoma', 'footer_copyright' => '© Harbor Light Booths.',
        ];
        $in['about'] = 'Harbor Light Booths brings friendly photo booths to weddings and parties around Stillwater. Our booths are simple to use, quick to set up and loved by guests of every age.';
        $in['booth'] = ['name' => 'Harbor Light Mirror', 'description' => "A bright mirror booth with instant prints.\n\nPerfect for weddings and parties.", 'cover' => 'other-booth-1.jpg', 'extras' => ['other-booth-2.jpg']];
        $in['events'] = ['Studio Anniversary Rental', 'Birthday Rental'];
        $in['testimonials'] = [['quote' => 'The booth was the hit of our night.', 'author_name' => 'Dana P.', 'author_title' => ''], ['quote' => 'Easy, fun and fast.', 'author_name' => 'Chris T.', 'author_title' => '']];
        $in['faq'] = [['question' => 'How far ahead should we book?', 'answer' => 'A month ahead is ideal.'], ['question' => 'Do you travel?', 'answer' => 'Yes, within the region.']];
        $in['gallery'] = ['other-hero.jpg', 'other-g1.jpg', 'other-g2.jpg', 'other-g3.jpg', 'other-g4.jpg'];
        $in['badges'] = ['other-badge-1.png', 'other-badge-2.png'];
        $in['icons'] = ['other-icon-1.png', 'other-icon-2.png', 'other-icon-3.png'];
        $in['backdrop_catalog'] = [];
        $in['features'] = [['name' => 'Warm Glow Wall', 'description' => 'A soft lit wall for portraits.', 'photo' => 'other-f1.jpg'], ['name' => 'Props Box', 'description' => 'Hats, signs and more.', 'photo' => 'other-f2.jpg']];
        $in['closing_background'] = 'other-closing.jpg';
        $in['logo'] = 'other-logo.png';
        // The other business enters no per-page content and no legal documents: its pages are the generated defaults.
        $in['page_content'] = [];
        $in['legal'] = [];
        $in['gallery_page'] = [];

        return $in;
    }
}
