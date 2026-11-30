<?php

namespace Tests\Support\WebsiteAcceptance;

/**
 * The exact wizard inputs used to build the Kaleb reference website in an ISOLATED local business (test database only).
 * Text is the business's own published marketing copy; media are referenced by the SHA256SUMS file names of the original asset archive
 * (an env-pointed directory, never committed).
 * Three badge originals are AVIF and one is a GIF on the source CDN (the uploader accepts JPEG/PNG/WebP only): they are supplied as lossless PNG conversions (GIF: first frame), listed in the same SHA256SUMS. Nothing here is read by the shared template or renderer.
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
                'hero_subtitle' => 'Premium Photo Booth experiences for weddings, corporate events, parties, and celebrations throughout Petal and surrounding Mississippi communities.',
            ],
            'about' => "Step into a world where your special occasions are elevated to extraordinary heights with our exceptional photo booths. Each booth is a masterpiece of design, tailored to infuse your event with that added touch of distinctiveness it so richly deserves. Whether you're looking for the sleek sophistication of modern digital technology or the timeless elegance of classic glamour, our booths are engineered to complement any theme and enhance the atmosphere of your celebration.",
            'booth' => [
                'name' => 'Magiv Mirror Photo Booth',
                'description' => "Our interactive Magic Mirror Photo Booth rental features studio-quality lighting, instant prints, custom photo templates, digital sharing, and interactive touch-screen experiences designed for weddings, corporate events, birthday parties, school events, and private celebrations throughout Mississippi.\n\nEnhance your event with premium add-ons including custom backdrops, red carpet setups, stanchions, themed props, branded overlays, and personalized print designs. Guests can instantly print and share photos while enjoying an engaging photo booth experience that creates memorable keepsakes for every event.",
                'cover' => '36e19405-9f98-4bc5-920a-71903591551c.jpg',
                'extras' => ['62daeb22-62ef-49da-ab11-12f46a70b88a.jpg'],
            ],
            'events' => ['Wedding Photo Booth Rental', 'Corporate Photo Booth Rental', 'Party Photo Booth Rental'],
            'testimonials' => [
                ['quote' => "Kaleb was kind, fun and professional! He made us all feel at ease on our big day and was very accommodating to whatever we needed! Wish we could give more than 5 stars. He’s also easy to communicate with and responds very quick! His pricing was very fair and the pictures were OUTSTANDING!", 'author_name' => 'Molley W.', 'author_title' => ''],
                ['quote' => "One of the biggest reasons we chose Kaleb was the value. He offered the exact style we were looking for at a price that worked for our budget, and we got so much more than we expected. We’re beyond happy with the results. Highly, highly recommend!", 'author_name' => 'Lauren R.', 'author_title' => ''],
                ['quote' => "Kaleb was so awesome! I am in love with our wedding photos, and he was very professional and efficient during such a stressful time. I highly recommend!!", 'author_name' => 'Hannah C.', 'author_title' => ''],
            ],
            'faq' => [
                ['question' => 'How many photos/prints can I have during my event?', 'answer' => 'Unlimited prints! And you will also get an online gallery with all the prints PLUS every single photo taken during the event!'],
                ['question' => 'How long does it take to set up the booth?', 'answer' => 'Allow an hour for set up and 1/2 hour for pack down.'],
                ['question' => 'Will there be someone to help us operate the booth?', 'answer' => 'Yes, we will have someone from our team on site for the whole time the booth is hired.'],
                ['question' => 'Is the set up time included in the packages?', 'answer' => 'The booth is set up an hour before the run time starts and is all included in the cost. If you book a 3 hour package, that is 1 hour for setup and 3 hours of run time.'],
                ['question' => 'Can we supply our own backdrop?', 'answer' => 'Definitely. Choose a non reflective surface if possible. Good idea to brainstorm with your stylist as well.'],
                ['question' => 'Dimensions', 'answer' => 'We need at least 10 by 10 feet of space, access to a single power outlet, and level ground. Please note that our backdrop stands are 8 feet tall.'],
            ],
            // Media: hero/cover first, then the availability strip photos; badges are the award/publication logos.
            'gallery' => ['9533d87b-ac02-4b15-98fd-560bb0fe3427.jpg', '5b48f92f-bce8-439d-8fa0-4a28b5815838.jpg', '39c74dc4-3d35-4724-9e2f-1f06fa55d805.jpg', 'd2642a0b-5846-49a3-8339-aed8096f5e60.jpg', 'e9a9e6f3-e14f-49ce-a3ef-5948da22d143.jpg'],
            'badges' => ['f3171aef-8b93-4634-bb0d-7c2aa8e006de.jpg', '4c3e5806-6e9e-41dd-a622-adcfad303c55.jpg', '80fb2bee-2152-40bf-b900-f8065b2aa563.png', 'f00c2b49-a3dc-444d-bd1e-575ffb9dd615.png', 'f4e15d3a-f954-4a99-a209-9769816015eb.png', '2488d1e3-0af3-44da-b68d-ee6d1c537f61.png'],
            // The two small line-art marks above the dark introduction and the availability headings.
            'icons' => ['68f8f14942c58cfb3b32ca8b.png', '036534ce-4d34-41cb-b5d1-2a0c424daaff.png'],
            'logo' => '6adcba2c736386d0dc9f98cb.jpg',
        ];
    }
}
