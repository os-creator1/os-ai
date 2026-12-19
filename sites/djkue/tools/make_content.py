#!/usr/bin/env python3
"""Writes content/<slug>.json and content/_seo.json: the page copy of the DJ Kue Events site.

Usage: python3 -I tools/make_content.py      (run from sites/djkue)

Every fact comes from dj-kue.com or the Claude Design mockup (in business since 1993, about 200 weddings a
year, DJs with 8-10 years of wedding experience, DJ + MC + photo booth + uplighting + lighting decor +
sparklers + live musicians + La Hora Loca, DJ packages, Se habla espanol). Where the site is silent (prices,
hours, street address, travel fees) the copy says to call, never a made-up figure.
Image keys are the original file names, see content/_alt.json.
"""
import json
import os

ROOT = os.path.dirname(os.path.dirname(os.path.abspath(__file__)))
SP = "9A9468D2-D2BA-459A-974E-E01D34F9FFE9.jpeg"      # cold sparks entrance
FD = "112C3799-DDD4-48A2-B0AA-0FC77C536941.jpeg"      # first dance, blue light
HEART = "173F215F-AFBF-487A-89E4-02D91936E9B4.jpeg"
BOOTH = "2018-5-12-82141B-1024x683.jpeg"
Q1 = "20191116_211149.jpg"
CTRL = "20191221_200216.jpg"
MOJ = "31492402-1D75-4816-A4A0-995374176669.jpeg"
DANCE = "3901B9FF-BF6C-4A0B-8D04-5F1B908BC482.jpeg"
COUPLE = "5E087393-2024-4ED8-A606-303DE3D31123.jpeg"
GRAD = "6CFAC7AE-9254-4C7A-B132-FFCAA1FCD009.jpeg"
FG = "7A23E5BC-AC2A-452A-9BB8-571AF3ACD686.jpeg"
MONO = "9C7D2C35-8A25-47D4-935F-AC1EC631AFAA.jpeg"
PINK = "9F8E9083-ED54-4733-B2CF-CA2C666F4522.jpeg"
PURP = "A758521B-AF1F-4EBB-A40A-32EB87CA4C59.jpeg"
KISS = "B4465A6F-2DD6-464C-9356-C1374CF83CAC.jpeg"
BLUE = "Blue-Uplights-for-weddings-e1418841134463.jpeg"
MC = "C1042017-F8CE-44CB-9414-E572FC147EF3.jpeg"
CASINO = "D3D81CC0-D885-4488-91B0-3D58E3EB2ABC.jpeg"
Q2 = "FF76ABBA-60F9-4F75-B4AE-169A9EED6882.jpeg"
GAZ = "IMG_6260.JPG"

PAGES = {}
SEO = {}


def page(slug, title, desc, h1, display, hero, intro, bands=(), faq=(), kind="plain", **extra):
    PAGES[slug] = dict(slug=slug, kind=kind, hero=hero, intro=intro, bands=list(bands), faq=list(faq), **extra)
    SEO[slug] = dict(title=title, description=desc, h1=h1, display=display)


def band(h, p=(), list=(), img=None, dark=False, flip=False):
    return dict(h=h, p=list_(p), list=list_(list), img=img, dark=dark, flip=flip)


def list_(x):
    return [x] if isinstance(x, str) else [i for i in x]


# ------------------------------------------------------------------ services
page("services", "DJ, MC, Photo Booth & Lighting Services in Tampa", 
     "DJ, MC, photo booth, uplighting, lighting décor, sparklers, live musicians and La Hora Loca for weddings and events in Tampa, Florida.",
     "DJ, MC, Photo Booth & Lighting Services in Tampa, FL", "Everything your event needs, from one crew.", DANCE,
     ["DJ Kue Events has been spinning Tampa events since 1993, and the work has grown well past the turntables. One crew can handle the music, the microphone, the photo booth and the lighting, so the people planning your day have one call to make instead of five. Each service below has its own page, and every one of them can be booked on its own or added to a DJ package.",
      "Tell us what kind of event you are planning and we will suggest a combination that fits it. A wedding often pairs a DJ and MC with room uplighting and a monogram on the wall; a quinceañera might add La Hora Loca; a company party might only need music and a microphone. You decide what goes in, and the plan is built with you."],
     [band("The services", p="Choose a service to see what it is, how it works at an event, and what to ask us when you call.",
           list=["DJ services: a variety of music every guest will enjoy.", "MC services: announcements and timing that keep the night moving.",
                 "Photo booth rental: instant prints and fun props.", "Uplighting: color for the walls to match your theme.",
                 "Lighting décor: lighting that shapes the room.", "Cold spark sparklers: cold sparks for entrances and exits.",
                 "Live musicians: live music added to the set.", "La Hora Loca: the Crazy Hour with costumes and props."]),
      band("Packages and add-ons", p=["Our DJ packages (Bronze, Silver and Gold Experience) are laid out on the packages page, with the room uplighting upgrade, the monogram and the photo booth upgrade listed as additional services. Pricing depends on your date, hours and what you add, so call 352-573-9572 or send a message and we will quote it for your event.",
                                      "We have been doing this since 1993, averaging about 200 weddings a year, and every DJ on the team has 8 to 10 years of wedding experience. Se habla español."], img=PURP, dark=True)],
     kind="hub", cards="services")

page("dj-services", "Tampa DJ Services for Weddings & Events | DJ Kue Events",
     "Tampa DJ services from DJ Kue Events: a variety of music every guest will enjoy, a cloud library of millions of songs, and a plan built with you.",
     "DJ Services in Tampa, FL", "A variety of music every guest will enjoy.", CTRL,
     ["The DJ is the heart of what we do. At DJ Kue Events, our number one priority is making sure you and all of your guests have a great time, and that starts with the music. We bring top-of-the-line equipment and a cloud library of millions of songs, so a request on the night is something we can say yes to rather than something we have to write down for next time.",
      "Every DJ on our team has 8 to 10 years of wedding experience. You work with your DJ directly on the music and the production, and together you build a plan: the songs you cannot live without, the songs you never want to hear, and the moments that need the right track."],
     [band("What your DJ handles", list=["Music for the whole event, mixed so there is something for every generation in the room.", "A planning conversation before the date, so the music and production are built around what you want.",
                                         "Sound for speeches and toasts, with the microphone handled by your MC.", "Requests from your guests, taken on the night and worked into the set.",
                                         "A white DJ booth that can be lit to the color of your choice, depending on the package."], img=DANCE),
      band("Reading the room", p=["A good set is not a playlist played in order. It is a series of small decisions: when to pull the energy up, when to let a slow song breathe, when a quiet room needs a familiar chorus. Our DJs have spent years at weddings, birthdays, graduations and company parties, and that experience shows in the pacing.",
                                  "If you want to see what the crowd is asking for in general, the DJ Intelligence charts are a handy place to browse the songs DJs are requested most, and you are welcome to send us your own must-play and do-not-play lists."], dark=True, img=PURP, flip=True),
      band("Pair it with the rest of the night", p="Most clients add a microphone and master-of-ceremonies work, room lighting or a photo booth to the DJ set. See our MC services, uplighting and photo booth pages, or compare the Bronze, Silver and Gold DJ packages on the packages page.")],
     faq=[dict(q="How many hours of music are included?", a="Our Bronze, Silver and Gold Experience DJ packages each include up to 5 hours of music. Call 352-573-9572 if you need more or less time."),
          dict(q="Can guests make requests?", a="Yes. Your DJ takes requests on the night and works them into the set, alongside the must-play and do-not-play lists you give us beforehand."),
          dict(q="Do you speak Spanish?", a="Sí. Se habla español, so you can plan your event with us in English or Spanish.")],
     kind="service", svc="DJ services")

page("mc-services", "MC Services in Tampa for Weddings & Events | DJ Kue Events",
     "A Tampa MC who keeps your wedding or event on schedule: announcements, introductions and timing that keep the night moving. Call DJ Kue Events.",
     "MC Services in Tampa, FL", "Announcements and timing that keep the night moving.", MC,
     ["A great night depends on more than good music. Someone has to introduce the wedding party, call the family to the floor, tell guests when dinner is served and make sure the toasts land at the right moment. That person is the master of ceremonies, and at DJ Kue Events the DJ and the MC are one team.",
      "Our MC work is built around your timeline. You tell us how the night should flow, and we carry it out: clear announcements, a steady pace and a calm voice when something shifts. One of our clients wrote that what mattered most to them was a DJ who keeps the bride and groom informed, and that is exactly how we approach the job."],
     [band("What an MC does for you", list=["Introduces the wedding party, the couple and the parents.", "Announces the key moments: first dance, dinner, cake, bouquet and farewell.",
                                            "Keeps speeches and toasts to the schedule you set.", "Handles guest announcements, raffles and games when you want them.",
                                            "Works hand in hand with your planner, venue coordinator and photographer."], img=MC),
      band("Built with you, not read from a script", p=["We start with the order of events and who should be named, then we check pronunciations. Anything you want to say a certain way, we write down. If you would like a light touch with few announcements, or a lively host who gets people moving, tell us and the MC style follows.",
                                                        "Because the DJ is also the MC, the transitions between talking and music are smooth. There is no hand-off between two vendors and no gap while a microphone is passed around."], dark=True, img=FD, flip=True),
      band("For weddings and beyond", p="MC services are part of the DJ packages and also useful at graduations, quinceañeras, sweet sixteens and company events. See our events pages for how each celebration usually runs.")],
     faq=[dict(q="Is the MC included with the DJ?", a="Yes. Our DJ packages are DJ/MC packages, so the person playing the music is also the one on the microphone."),
          dict(q="Can I give you a timeline and a list of names?", a="Please do. We build the announcements from your timeline and confirm how to pronounce every name beforehand.")],
     kind="service", svc="MC services")

page("photo-booth-rental", "Photo Booth Rental in Tampa, FL | DJ Kue Events",
     "Photo booth rental in Tampa from DJ Kue Events: instant prints and fun props for weddings, birthdays and parties, bookable with your DJ package.",
     "Photo Booth Rental in Tampa, FL", "Instant prints and fun props.", BOOTH,
     ["A photo booth gives your guests something to do between the toast and the dance floor, and it gives you a stack of pictures that were taken by the people who love you. DJ Kue Events offers a photo booth with instant prints and fun props, and it can be added to your DJ and MC package as an upgrade.",
      "Guests step in, grab a prop, make a face and walk away with a print. That simple loop works for every age group, which is why a booth is such a good fit for weddings, quinceañeras, graduations and birthday parties where the guest list spans kids to grandparents."],
     [band("What you get", list=["Instant prints, so guests leave with a keepsake from the night.", "Fun props that suit the mood of your event.", "A photo booth upgrade on the DJ package, so it is planned alongside your music and lighting.",
                                 "Add the monogram or uplighting and the booth area looks as polished as the dance floor."], img=BOOTH),
      band("Why book it with your DJ", p=["When the music, microphone, lighting and photo booth come from one company, the schedule fits together. The booth can open when the cocktail hour ends and your MC can remind guests it is there. Setup is coordinated with the venue once, not twice.",
                                          "Ask us which backdrop and print style suit your theme. Because every event is different, we confirm the details, the hours and the price when you call 352-573-9572 or send your date through the quote form."], dark=True, img=Q1, flip=True),
      band("Good to know", p="The photo booth is an upgrade on top of the DJ packages and is listed on the packages page. Availability follows the calendar, so book early for popular dates.")],
     faq=[dict(q="Do guests get prints?", a="Yes. The booth makes instant prints, and the props are part of the fun."),
          dict(q="Can I book the photo booth without a DJ?", a="The booth is offered as an upgrade to our DJ packages. If you only want a booth, call us and we will tell you what is possible for your date."),
          dict(q="How far ahead should I book?", a="As early as you can. Weekend dates, graduation season and holidays fill first, so check your date with us before you commit to a venue timeline.")],
     kind="service", svc="photo booth rental")

page("uplighting", "Wedding Uplighting in Tampa, FL | DJ Kue Events",
     "Room uplighting in Tampa for weddings and events: color for the walls to match your theme, added to a DJ Kue Events package as an upgrade.",
     "Uplighting in Tampa, FL", "Color for the walls to match your theme.", BLUE,
     ["Uplighting is the quickest way to change the feel of a room. Small lights placed along the walls wash them in color, so a plain banquet hall can turn blue, purple, amber or blush to match your wedding colors or the theme of your party. DJ Kue Events offers room uplighting as an upgrade to every DJ package.",
      "Because the lights are controlled, the color can be chosen to suit your event, and it can change as the night does: soft for dinner, bolder when the dance floor opens."],
     [band("What uplighting adds", list=["Wall color that matches your wedding palette or party theme.", "A softer, warmer room for dinner and toasts.", "A bigger atmosphere around the dance floor.",
                                         "A finished look in photographs, because the background is no longer plain white."], img=PURP),
      band("Planning your colors", p=["Pick the colors that appear in your flowers, linens or invitations and tell us. We can talk through how strong a shade will look in your venue; light-colored walls take color well, while dark or heavily patterned rooms need a different approach.",
                                      "Uplighting works best with lighting décor and the DJ booth lit to the same palette, so the room reads as one design. See our lighting décor page for lighting that shapes the room, or the packages page for the room uplighting upgrade."], dark=True, img=BLUE, flip=True),
      band("Book it with your DJ", p="Uplighting is listed on the packages page as an additional service. Call 352-573-9572 with your venue and date and we will confirm availability and a quote.")],
     faq=[dict(q="Can you match my wedding colors?", a="That is the point of uplighting: color for the walls to match your theme. Tell us your colors and we will plan the lights around them."),
          dict(q="Is uplighting extra?", a="Room uplighting is an upgrade on top of the DJ packages. Ask for a quote with your date and venue.")],
     kind="service", svc="uplighting")

page("lighting-decor", "Event Lighting Décor in Tampa, FL | DJ Kue Events",
     "Lighting décor for Tampa weddings and parties: lit totems with moving heads, dance floor lighting and monograms that shape the room.",
     "Lighting Décor in Tampa, FL", "Lighting that shapes the room.", MONO,
     ["Lighting décor is everything beyond the wall wash: the lights that give a room its shape and its energy. At DJ Kue Events that means dance floor lighting on every DJ package, lit totems with moving heads on the Gold Experience, and monograms that put your names or initials on a wall or the dance floor.",
      "A good lighting plan makes a venue look designed. It pulls the eye toward the dance floor, flatters the people standing in it and gives photographers something beautiful to work with."],
     [band("Lighting we offer", list=["Dance floor lighting, included in the Bronze, Silver and Gold DJ packages.", "Lit totems with moving heads, part of the Gold Experience.", "A white DJ booth lit to the color of your choice.",
                                      "A monogram, free with the Silver and Gold packages and available as an additional service.", "Pink spotlights over a red carpet for an entrance that feels like an arrival."], img=PINK),
      band("The monogram", p=["A monogram is a projection of your initials or names, like the Cody and Tiffany design pictured here, cast on a wall or the floor. It makes a small, personal detail out of an ordinary room and photographs well in the background of the first dance.",
                              "Tell us the date, the names and the style you like, and we will plan the design with you."], dark=True, img=MONO, flip=True),
      band("Planning the whole room", p="Lighting works best when it is planned with the music and the uplighting. Pair it with our uplighting service for wall color, and ask us about sparklers if you want a bright moment at the entrance or exit.")],
     faq=[dict(q="What does a monogram cost?", a="The Silver and Gold packages include a free monogram. It is also listed as an additional service for the Bronze package; call for a quote."),
          dict(q="What are lit totems?", a="They are lit stands with moving heads that add motion and color around the dance floor, part of our Gold Experience package.")],
     kind="service", svc="lighting décor")

page("sparklers", "Cold Spark Sparklers for Tampa Weddings | DJ Kue Events",
     "Cold spark fountains for Tampa weddings and events: bright, cool sparks for grand entrances, first dances and exits, from DJ Kue Events.",
     "Cold Spark Sparklers in Tampa, FL", "Cold sparks for entrances and exits.", SP,
     ["Cold sparks are one of the most photographed moments of a celebration. Two fountains of silver sparks rise on either side of the couple as they enter, dance or leave, and the effect is dramatic without the heat of traditional fireworks. DJ Kue Events offers sparklers as one of the extras that go with our DJ and lighting work.",
      "The photo on this page is one of ours: a couple kissing between two spark fountains in an arched doorway, framed exactly the way you picture the moment."],
     [band("Where sparks work best", list=["Grand entrance: the couple or the family arrives to a burst of light.", "First dance: sparks rising behind a slow song.", "Grand exit: a bright, short finale to the night.", "Quinceañera reveals and surprise moments at birthdays and graduations."], img=SP),
      band("Planning it safely", p=["Cold spark effects still need space and a green light from your venue, so always ask your venue about its rules before you book. Tell us the room or the doorway you have in mind and we will talk through positioning, timing and how it fits with your music cue.",
                                    "We will coordinate the moment with your MC announcement and your photographer so everyone is ready, because the sparks last only a short time."], dark=True, img=FD, flip=True),
      band("Add it to your night", p="Sparklers pair naturally with a DJ and MC, a lit dance floor and a monogram. Ask for a combined quote when you call 352-573-9572.")],
     faq=[dict(q="Are cold sparks hot?", a="They are called cold sparks because the sparks are much cooler than traditional pyrotechnics. Your venue's rules still apply, so check with them first."),
          dict(q="Can sparklers be used indoors?", a="That depends on the venue. We will talk through the space with you and recommend what works.")],
     kind="service", svc="cold spark sparklers")

page("live-musicians", "Live Musicians for Tampa Events | DJ Kue Events",
     "Add live musicians to your DJ set in Tampa: live music for wedding ceremonies, cocktail hours and parties, arranged with DJ Kue Events.",
     "Live Musicians in Tampa, FL", "Live music added to the set.", Q2,
     ["Some moments deserve a live performance. DJ Kue Events can add live musicians to your DJ set, so a ceremony, a cocktail hour or a special entrance has the warmth that only real instruments and voices bring. The DJ and the musicians work as one program, with no gaps and no competing sound.",
      "That is the idea behind the line on our service list: live music added to the set. You keep the DJ for the dance floor, and the live performance becomes one of the highlights."],
     [band("Where live music fits", list=["Wedding ceremony and processional music.", "Cocktail hour while guests arrive.", "A featured performance during a quinceañera or birthday celebration.", "A special dance or entrance that you want to feel unforgettable."], img=Q2),
      band("How we plan it", p=["Tell us what you have in mind: the style, the moment and the size of the room. We will talk through what is possible and how the live set connects to your DJ timeline, including sound for the performers and the cue from the MC.",
                                "Because the live music is arranged through the same crew that handles your DJ, the equipment, the schedule and the contact person stay the same."], dark=True, img=GAZ, flip=True),
      band("Ask for what you want", p="Live musicians are not listed with a fixed price. Call 352-573-9572 or send your date and idea through the quote form, and we will tell you what we can arrange.")],
     faq=[dict(q="What kind of musicians can I add?", a="It depends on your event and your date. Tell us the style you want and we will let you know what we can arrange."),
          dict(q="Do I still need a DJ?", a="Live musicians are added to the set, so the DJ still handles the rest of the night, including sound and announcements.")],
     kind="service", svc="live musicians")

page("la-hora-loca", "La Hora Loca Crazy Hour in Tampa, FL | DJ Kue Events",
     "Book La Hora Loca, the Crazy Hour with costumes and props, for a Tampa wedding, quinceañera or party. Planned with DJ Kue Events. Se habla español.",
     "La Hora Loca (Crazy Hour) in Tampa, FL", "The Crazy Hour with costumes and props.", PURP,
     ["La Hora Loca, the Crazy Hour, is the part of the party that everyone remembers. The lights go up, the music gets louder, and costumes, hats, masks and props appear so that guests of every age can join in. It is a Latin celebration tradition that fits weddings, quinceañeras and birthdays especially well.",
      "DJ Kue Events adds La Hora Loca to the night with costumes and props, and it pairs naturally with our DJ, MC and lighting. Se habla español, so you can plan it with us in the language you are most comfortable with."],
     [band("What happens during the Crazy Hour", list=["The dance floor is opened to everyone, with costumes and props handed out.", "The DJ takes the energy up with high-tempo music.", "The MC leads the moment and brings guests in.", "Lighting turns the room into a party, and the photographer gets some of the best pictures of the night."], img=PURP),
      band("Planning the timing", p=["Most hosts place La Hora Loca after dinner and the formalities, when the crowd is warmed up. We will help you choose the right slot and the right length so it lifts the night rather than interrupting it.",
                                     "Tell us your theme and the number of guests, and we will plan the costumes and props to suit."], dark=True, img=Q1, flip=True),
      band("Pair it with", p="Add uplighting and lighting décor for the full effect, and a photo booth so the props make it into prints. Call 352-573-9572 for availability.")],
     faq=[dict(q="Is La Hora Loca only for weddings?", a="No. It is popular at weddings, quinceañeras, birthdays and other big celebrations."),
          dict(q="Can we choose the costumes?", a="Tell us your theme and we will plan the costumes and props with you.")],
     kind="service", svc="La Hora Loca")

# ------------------------------------------------------------------ events
page("events", "Event DJ Services in Tampa: Weddings, Parties & More",
     "DJ Kue Events provides the music, MC and lighting for weddings, quinceañeras, birthdays, graduations, sweet sixteens and corporate events in Tampa.",
     "Event DJ Services in Tampa, FL", "No event too small or too big.", CASINO,
     ["Our motto is simple: no event too small or too big. DJ Kue Events handles weddings, birthdays, graduations, sweet sixteens, quinceañeras and corporate events in the Tampa area. Weddings are the bulk of the calendar, averaging about 200 a year since we started in 1993, but the same planning and the same attention go into every party.",
      "Pick your kind of celebration below to see how we approach it, what we usually add and what clients have written about us."],
     [band("Choose your event", list=["Wedding DJ in Tampa: music, MC, lighting and the moments you plan.", "Quinceañera DJ in Tampa: a night built around the birthday girl, with La Hora Loca.",
                                      "Birthday party DJ in Tampa: surprise parties and milestone birthdays.", "Graduation party DJ in Tampa: a party that never leaves the dance floor.",
                                      "Sweet 16 DJ in Tampa: music and animation for the guest of honor.", "Corporate event DJ in Tampa: music and an MC for company parties."]),
      band("What we are known for", p=["Our work started in 1993 and weddings remain the heart of it. Each DJ on our team averages 8 to 10 years of experience at weddings, so a first dance, a parent announcement or a surprise request is never new to them. That same calm carries into quinceañeras, graduations, birthdays and company events.",
                                        "Whatever the occasion, you are building the night with your DJ. You give us the songs, the schedule and the moments that matter, and we handle the music, the microphone and the lighting."], dark=False),
      band("How every event starts", p=["It begins with a call or a message. Tell us the date, the venue, the number of guests and the feel you want. We will check availability and talk through the services that fit, from a simple DJ and MC to a full production with lighting, sparklers and a photo booth.",
                                        "Reach us at 352-573-9572 or events@dj-kue.com, or use the quote form at the bottom of any page."], img=PURP, dark=True)],
     kind="hub", cards="events")

page("events_wedding-dj", "Wedding DJ in Tampa, FL | DJ Kue Events",
     "Tampa wedding DJ and MC since 1993. About 200 weddings a year, DJs with 8–10 years of wedding experience, lighting, sparklers and a photo booth.",
     "Wedding DJ in Tampa, FL", "It's your wedding. It's built around you.", FD,
     ["Your wedding should be customized for you. At DJ Kue Events, all of the music and production is catered to what you want, because you work thoroughly with your DJ throughout the entire process. We guarantee the perfect variety of music that all of your guests will enjoy.",
      "We have been in business since 1993 and average about 200 weddings a year, with each DJ averaging 8 to 10 years of experience at weddings. That is a lot of first dances, and it means few surprises on your day."],
     [band("What we bring to a wedding", list=["A DJ and MC who keep the couple informed from the first announcement to the last song.", "Dance floor lighting, and uplighting in the colors of your wedding.", "A monogram on the wall or floor, free with the Silver and Gold packages.",
                                               "Cold spark sparklers for the entrance, first dance or exit.", "A photo booth with instant prints, live musicians and La Hora Loca when you want them."], img=KISS),
      band("What couples write", p=["A client from a wedding we played wrote that the most important thing was a DJ who kept the bride and groom informed, and that he was on time, courteous and attentive. Another called us professional, accommodating and lots of fun, with music that was diverse enough for everyone.",
                                    "A third said we kept guests on their feet and moving during the reception and handled on-the-spot requests."], dark=True, img=COUPLE, flip=True),
      band("Plan yours", p="Choose a Bronze, Silver or Gold DJ package and add what you like, or tell us your vision and we will suggest a combination. Call 352-573-9572 with your date.")],
     faq=[dict(q="How many weddings do you do each year?", a="On average, about 200 weddings a year, and each of our DJs has 8 to 10 years of wedding experience."),
          dict(q="Can we choose the music?", a="Yes. You work with your DJ throughout the process, so the music and the production match what you want."),
          dict(q="Do you do ceremonies and receptions?", a="We run the music and the microphone for your event. Tell us your timeline, including any ceremony, when you call and we will confirm what we can cover.")],
     kind="event", svc="wedding DJ", topic="wedding")

page("events_quinceanera-dj", "Quinceañera DJ in Tampa, FL | DJ Kue Events",
     "Quinceañera DJ and MC in Tampa: music, lighting and La Hora Loca for a night built around the birthday girl. Se habla español.",
     "Quinceañera DJ in Tampa, FL", "A night built around the birthday girl.", Q2,
     ["A quinceañera is one of the biggest days in a family's life, with a program of its own: the entrance, the waltz, the special dances, the toasts and then a party that runs late. DJ Kue Events brings the music, the microphone and the lighting for that program, and se habla español, so planning is comfortable for the whole family.",
      "Our DJ sets up in the venue with a white booth that can be lit to the color of your choice, which is one of the details visible in the photo here of a quinceañera at her setup in a pink draped room with green lights."],
     [band("What we plan with you", list=["The entrance and the waltz, with the music and MC cues you choose.", "Announcements for the court, the family and the special dances.", "Dance floor lighting, uplighting in the colors of the celebration and a monogram.", "La Hora Loca, the Crazy Hour with costumes and props.", "Sparklers for the entrance and a photo booth with instant prints."], img=Q1),
      band("Keeping the whole family on the floor", p=["A quinceañera brings together generations, so the playlist has to move from the music of the birthday girl's friends to the songs her grandparents know. Your DJ builds that mix with you ahead of time and adjusts it on the night.",
                                                     "Because every DJ on our team has years of experience at family celebrations, the transitions between formal moments and the party feel natural."], dark=True, img=PURP, flip=True),
      band("Start planning", p="Call or message us for availability and a quote at 352-573-9572.")],
     faq=[dict(q="Do you offer La Hora Loca?", a="Yes. La Hora Loca, the Crazy Hour with costumes and props, is one of our services."),
          dict(q="Can I plan in Spanish?", a="Sí. Se habla español.")],
     kind="event", svc="quinceañera DJ", topic="sweet16")

page("events_birthday-party-dj", "Birthday Party DJ in Tampa, FL | DJ Kue Events",
     "Birthday party DJ in Tampa for kids, milestone birthdays and surprise parties: music, MC, lighting and a photo booth from DJ Kue Events.",
     "Birthday Party DJ in Tampa, FL", "Make the birthday unforgettable.", CASINO,
     ["Birthdays come in every size, from a kids' party in a backyard to a surprise celebration in a banquet hall. DJ Kue Events brings the music, the microphone and the lighting to all of them, and the goal is always the same: everyone, from the youngest to the oldest, has a great time.",
      "The photo here is from a casino-themed surprise birthday party, with balloons and a roulette backdrop behind the guests. A party like that works best when the DJ knows the theme, so tell us yours and we will build the set and the lighting around it."],
     [band("What we can add to a birthday", list=["A DJ and MC who run the schedule, from the entrance to the cake.", "Music to suit kids and adults at the same party.", "Uplighting and dance floor lighting in the party colors.", "A photo booth with instant prints and fun props.", "La Hora Loca and sparklers for a bigger finish."], img=CASINO),
      band("What hosts say", p=["One host wrote that we absolutely killed it at their kid's birthday party, with kids and adults jumping, and that we added the perfect touch. Another had us at a surprise birthday and said guests sang and danced all evening.",
                                "A third client has used our services for over five years and described us as reliable, professional and reasonably priced."], dark=True, img=BOOTH, flip=True),
      band("Check your date", p="Weekend dates go quickly. Call 352-573-9572 or send your date through the quote form and we will confirm availability.")],
     faq=[dict(q="Do you play at kids' parties?", a="Yes. A client wrote that we had the kids and adults jumping at a child's birthday party."),
          dict(q="Can you do a surprise party?", a="Yes. Tell us the plan for the surprise and your MC will build the cue into the schedule.")],
     kind="event", svc="birthday party DJ", topic="birthday")

page("events_graduation-party-dj", "Graduation Party DJ in Tampa, FL | DJ Kue Events",
     "Graduation party DJ in Tampa: music, MC and lighting for a party that never leaves the dance floor. Book DJ Kue Events for your graduate.",
     "Graduation Party DJ in Tampa, FL", "A celebration worthy of the graduate.", GRAD,
     ["A graduation party is a milestone party: family, friends, teachers and neighbors all in the same room to celebrate one person. DJ Kue Events provides the music, the microphone and the lighting that make a good party into the one people talk about all year.",
      "A graduate who hired us wrote that the party turned out amazing, that their guests never left the dance floor and that they plan to book us again for all of their future parties."],
     [band("What we handle", list=["Music for every age group, from classmates to grandparents.", "An MC who introduces the graduate, calls the toast and keeps the program moving.", "Lighting that turns a backyard, hall or banquet room into a party.", "A photo booth with props for the group pictures the graduate will keep."], img=GRAD),
      band("Spring and early summer fill quickly", p=["Graduation season concentrates parties into a few weekends, so we recommend checking your date as soon as you know it. Call 352-573-9572 and tell us the venue, the guest count and the style of party you want.",
                                                      "We will recommend the services that suit it, and give you a quote that matches your plan."], dark=True, img=DANCE, flip=True),
      band("Make it personal", p="Ask about a monogram with the graduate's initials, or the school colors in the uplighting. Details like those are easy to add and look great in photographs.")],
     faq=[dict(q="Can you play at an outdoor party?", a="Tell us the venue and power situation when you call and we will confirm what works."),
          dict(q="Do you do both the music and the announcements?", a="Yes. Our DJ packages are DJ/MC packages.")],
     kind="event", svc="graduation party DJ", topic="graduation")

page("events_sweet-16-dj", "Sweet 16 DJ in Tampa, FL | DJ Kue Events",
     "Sweet 16 DJ in Tampa: music, animation and lighting that keep the whole party happy, especially the birthday girl. Book DJ Kue Events.",
     "Sweet 16 DJ in Tampa, FL", "Sweet sixteen, played right.", Q1,
     ["A sweet sixteen is a big birthday for the guest of honor and a big night for her friends and family. Our job is to keep everyone happy: the birthday girl, her friends, the parents and the grandparents. DJ Kue Events provides the music, the MC, the lights and the energy.",
      "A parent who hired us for a sweet sixteen wrote that everything was a success, and that we did an excellent job with the music, animating the party and keeping everyone happy, especially the birthday girl."],
     [band("What we do at a sweet sixteen", list=["Music the guest of honor and her friends actually want to dance to.", "An MC who animates the party, runs the special moments and keeps things on time.", "Dance floor lighting and uplighting in her colors, plus a monogram.", "A photo booth with instant prints, and La Hora Loca for a high-energy hour."], img=Q1),
      band("Planning with the birthday girl", p=["The best sweet sixteens are planned with the person they are for. We are happy to talk to the parents and to the birthday girl about her song list, the special dances and any surprises.",
                                                "Tell us the theme and the colors and we will build the lighting around them."], dark=True, img=PURP, flip=True),
      band("Check your date", p="Call 352-573-9572 or send your date using the quote form. We will answer with availability and a quote.")],
     faq=[dict(q="Can the birthday girl choose the music?", a="Yes. The songs and the special moments are planned with you, so the party reflects her taste."),
          dict(q="Do you offer a photo booth?", a="Yes. A photo booth with instant prints and fun props is an upgrade for any event.")],
     kind="event", svc="sweet 16 DJ", topic="sweet16")

page("events_corporate-dj", "Corporate Event DJ & MC in Tampa, FL | DJ Kue Events",
     "Corporate event DJ and MC in Tampa: music, announcements and lighting for company parties, galas and celebrations. Call DJ Kue Events.",
     "Corporate Event DJ in Tampa, FL", "Company parties that feel like parties.", CTRL,
     ["Corporate events deserve entertainment that fits the room. DJ Kue Events offers DJ, MC, photo booth and uplighting services for company parties, holiday gatherings and celebrations. Whether your event is 30 people in a restaurant or a few hundred in a ballroom, we bring the same equipment and attention as we do to a wedding.",
      "Unlike many other DJs, we have top-of-the-line equipment and a cloud library of millions of songs. For a company event, that means music that suits a mixed room, played at a level that lets people talk."],
     [band("What we offer for companies", list=["Background music for arrivals and dinner, with a clear change of pace when the dancing starts.", "An MC for awards, introductions, raffles and announcements.", "Uplighting in your brand colors.", "A photo booth with instant prints and props, a favorite at holiday parties.", "A single point of contact for the day."], img=BLUE),
      band("How we plan it", p=["We ask about the program: who speaks, when food is served, which awards are given and how long each part runs. The MC works from that schedule so that the event stays on time.",
                                "Tell us your venue, your date and the tone you want, from relaxed to high-energy."], dark=True, img=MC, flip=True),
      band("Get a quote", p="Call 352-573-9572 or write events@dj-kue.com with the date, venue and guest count.")],
     faq=[dict(q="Can you set up uplighting in our company colors?", a="Yes. Room uplighting gives color for the walls to match your theme, and your brand colors work as well as wedding colors."),
          dict(q="Do you provide a microphone for speeches?", a="Yes. Our DJ/MC service covers announcements and sound for speeches.")],
     kind="event", svc="corporate event DJ", topic="")

# ------------------------------------------------------------------ company pages
page("additional-services", "DJ Packages & Add-On Services in Tampa | DJ Kue Events",
     "Compare DJ Kue Events' Bronze, Silver and Gold Experience DJ packages in Tampa, plus room uplighting, monogram and photo booth upgrades.",
     "DJ Packages & Additional Services in Tampa, FL", "Pick a package. Add what you love.", PURP,
     ["Every DJ Kue Events package is a DJ/MC package with up to 5 hours of music, a white DJ booth that can be lit to the color of your choice and dance floor lighting. The three packages differ in the sound system, the lighting and the extras that come with them, so you can match the package to the size of your room and the scale of your night.",
      "We do not publish a price list because every event is different: the date, the venue, the hours and the add-ons all change the quote. Call 352-573-9572 or send your details through the quote form, and we will price it for your event."],
     [band("Compare what is in each package", p="Each package below lists exactly what the site has always said it includes. If something you need is not listed, ask: we can often add it."),
      band("Additional services", list=["Room uplighting upgrade: color for the walls to match your theme.", "Monogram: your initials or names projected on a wall or floor, free with Silver and Gold.", "Photo booth upgrade: instant prints and fun props, with four hours included in the Gold Experience."], img=MONO, dark=True),
      band("Which package fits?", p=["Bronze suits smaller rooms and simpler nights: a DJ and MC, a two-speaker sound system and dance floor lighting. Silver steps up to an enhanced sound system and adds the free monogram. The Gold Experience is the full production: a mega sound system, lit totems with moving heads, the free monogram and four hours of photo booth.",
                                      "If you are not sure, tell us about the venue and the number of guests, and we will recommend one. Every package is built with you, whichever you choose."])],
     kind="packages",
     packages=[dict(name="Bronze", items=["Up to 5 hours of music", "DJ/MC", "White DJ booth, lit to the color of your choice", "2-speaker sound system", "Dance floor lighting"]),
               dict(name="Silver", items=["Up to 5 hours of music", "DJ/MC", "White DJ booth, lit to the color of your choice", "Enhanced sound system", "Dance floor lighting", "Free monogram"]),
               dict(name="Gold Experience", items=["Up to 5 hours of music", "DJ/MC", "White DJ booth, lit to the color of your choice", "Mega sound system", "Lit totems with moving heads", "Dance floor lighting", "Free monogram", "4 hours of photo booth"])])

page("about", "About DJ Kue Events: Tampa DJ & MC Since 1993",
     "Meet DJ Kue Events, Tampa's DJ, MC, photo booth and lighting crew since 1993: about 200 weddings a year and DJs with 8–10 years of experience.",
     "About DJ Kue Events, Tampa DJ, MC & Photo Booth", "Are you ready to party?", MOJ,
     ["Having an event? Looking for entertainment? Look no further. At DJ Kue Events, our number one priority is making sure you and all of your guests have a great time. We offer DJ, MC, photo booth, uplighting and many other services for your event. No event is too small or too big, and we can do it all, even corporate events.",
      "Unlike many other DJs, we have top-of-the-line equipment and a cloud library of millions of songs. We look forward to hearing from you."],
     [band("Three reasons to hire us", list=["So much fun: lighting décor, photo booths, sparklers, live musicians, dancing on clouds, La Hora Loca (the Crazy Hour) and more.",
                                             "Experience and consistency: owned and operated by DJ Kue Events, in business since 1993, averaging about 200 weddings per year, with each DJ averaging 8 to 10 years of wedding experience.",
                                             "It's your wedding: everything is customized for you. All music and production are catered to what you want, because you work thoroughly with your DJ throughout the entire process."], img=DANCE),
      band("Based in Tampa, Florida", p=["We are a Tampa company, and we are proud to say that Tampa events are what we have spun since 1993. Se habla español: we are glad to plan in English or Spanish.",
                                         "You can follow our work on Instagram at @DjKueEvents and on TikTok at @Djkue12, and see more of our setups on Pinterest."], dark=True, img=PURP, flip=True),
      band("Questions?", p="If you cannot find an answer to your question, reach us at events@dj-kue.com or call 352-573-9572.")],
     faq=[dict(q="How long has DJ Kue Events been in business?", a="Since 1993."),
          dict(q="How many weddings do you do each year?", a="We average about 200 weddings a year, and each DJ averages 8 to 10 years of experience in weddings.")],
     kind="plain")

page("testimonial", "DJ Kue Events Reviews & Testimonials | Tampa DJ",
     "Read what Tampa clients wrote about DJ Kue Events: weddings, birthdays, graduations and sweet sixteens, in their own words.",
     "DJ Kue Events Client Testimonials in Tampa, FL", "My clients are amazing.", COUPLE,
     ["These are testimonials that clients sent to DJ Kue Events, shown word for word with the name or event they were filed under. They are posted on our own website, so they are not Google reviews. We show the opening of each message, up to the end of a sentence, so we never change what anyone wrote.",
      "Weddings, birthdays, graduations and a sweet sixteen are all here, and they say the same things about us: on time, professional, accommodating and fun, with music that kept everyone on the dance floor."],
     [band("Want to hear the rest?", p=["When you call 352-573-9572 we are happy to talk about the kind of event you are planning and share how similar nights have gone. Every message above is from a real client, and any of them can be updated when a client writes to us.",
                                       "If you have worked with us, we would be grateful for a review on Google or a note to events@dj-kue.com."], dark=True, img=GAZ)],
     kind="reviews")

page("dj-kue-events", "DJ Kue Events: Tampa Weddings & Parties We Played",
     "A look at DJ Kue Events weddings, birthdays, graduations and sweet sixteens in Tampa, with a note from each client and their photos.",
     "Past DJ Kue Events Weddings & Parties in Tampa", "Real events. Real dance floors.", GAZ,
     ["Here are some of the events DJ Kue Events has played over the years, with a note from each client. Weddings, a quinceañera, birthday parties, a graduation and a sweet sixteen are in the mix, and each one was planned the same way: you tell us what you want, and we build the music and production around it.",
      "Each card shows the client's own words and the photo they sent. See the full list of testimonials, or look through the gallery for more of our setups."],
     [band("Plan yours", p=["Every party on this page started with a call or a message. If you are planning a wedding, a birthday or a graduation in the Tampa area, we would love to hear from you.",
                            "Call 352-573-9572 or write events@dj-kue.com, and we will check your date and talk through the services that fit."], dark=True, img=KISS)],
     kind="stories")

page("gallery", "DJ, Lighting & Photo Booth Gallery | DJ Kue Events Tampa",
     "Photos from DJ Kue Events weddings, quinceañeras and parties in Tampa: dance floors, uplighting, monograms, sparklers and photo booth fun.",
     "Tampa DJ, Lighting & Photo Booth Photo Gallery", "A look at the dance floors.", PURP,
     ["A selection of photos from weddings, quinceañeras, birthdays and graduations that DJ Kue Events has played. Tap a photo to enlarge it."], [], kind="gallery")

page("contact", "Contact DJ Kue Events | Tampa DJ & MC | 352-573-9572",
     "Contact DJ Kue Events in Tampa, Florida: call or text 352-573-9572 or email events@dj-kue.com to check your date and request a DJ quote.",
     "Contact DJ Kue Events: Tampa DJ, MC & Photo Booth", "Lock in your date.", DANCE,
     ["Call or message us for availability. Se habla español. Tell us the date, the venue, the number of guests and the kind of event, and we will answer with availability and a quote."], [], kind="contact")

page("locations", "DJ, MC & Photo Booth Across Tampa Bay | DJ Kue Events",
     "DJ Kue Events plays weddings and parties in Tampa, St. Petersburg, Clearwater, Brandon and Spring Hill. Find your city and check your date.",
     "DJ, MC & Photo Booth Locations Around Tampa, FL", "Tampa and the cities around it.", FD,
     ["DJ Kue Events is based in Tampa, Florida, and has spun Tampa events since 1993. Below are the nearby cities we are happy to talk about for your wedding or party. Each city page has venues and vendors worth knowing in that area, a map and the services we offer.",
      "If your venue is not on the list, call anyway. Tell us the city and the date, and we will tell you whether we can be there and what it would take."],
     [band("Choose your city", list=[]), band("What every city page includes", p=["Each city page lists venues and vendors we think are worth knowing, shows a map and links to the services we bring, so you can see what planning an event there looks like. The venue and vendor suggestions come from public wedding directories and each business's own listings; we are not affiliated with any of them, and you should confirm availability with each directly.",
                                                    "Our home base is Tampa. The other cities are within reach of Tampa, and the trip changes the quote only in the details, such as travel time and setup timing. If your city is not listed, call 352-573-9572 and ask."]), band("Travel and fees", p="Travel details depend on the distance and the date, and we confirm them in your quote. Call 352-573-9572 or use the quote form on this page.", dark=True, img=KISS)],
     kind="hub", cards="cities")

# ------------------------------------------------------------------ cities
CITY = {
 "tampa-fl": dict(p3='Because Tampa is where we are based, a Tampa date is the easiest to plan: there is no long drive on the day, and we can talk through your room in person if that helps. Hotel ballrooms downtown, garden-club lawns on the water and historic halls in Tampa Heights each suit a different mix of DJ booth, uplighting and sparklers, and we help you choose.', name="Tampa", hero=FD, nearby=["brandon-fl", "st-petersburg-fl", "clearwater-fl"],
   p=["Tampa is home. DJ Kue Events is a Tampa company, and Tampa events are what we have been spinning since 1993. If you are planning a wedding, a birthday or a corporate party in the city, you are working with a local crew that knows how the rooms here sound and where the loading doors are.",
      "Tampa's event spaces range from historic riverfront buildings and a downtown bank turned venue to garden clubs on the water and hotel ballrooms. Each one suits a different kind of lighting plan, which is something we talk through when you tell us your venue: a brick hall takes uplighting differently from a white ballroom."],
   q=[dict(q="Is DJ Kue Events based in Tampa?", a="Yes. DJ Kue Events is a Tampa, Florida company and has spun Tampa events since 1993."),
      dict(q="Do you know Tampa venues?", a="We play events across Tampa. Tell us the venue and the date and we will talk through the setup, the power and the best spot for the DJ booth.")]),
 "st-petersburg-fl": dict(p3='St. Pete weddings often use more than one space: a ceremony in a garden or on the waterfront, then a ballroom for the reception. If your day moves between rooms, tell us the timeline so the MC can guide guests and the music is ready the moment the doors open. Smaller venues in the city suit a simpler setup with just a DJ, MC and dance floor lighting.', name="St. Petersburg", hero=KISS, nearby=["tampa-fl", "clearwater-fl"],
   p=["St. Petersburg sits across Tampa Bay from Tampa, and its waterfront downtown, historic hotels and arts district make it a favorite for weddings and milestone parties. If your celebration is in St. Pete, DJ Kue Events can bring the DJ, MC, lighting and photo booth across the bay.",
      "Plan early for a St. Pete date. Waterfront and hotel venues can book far ahead, so check availability with the venue first, then call us at 352-573-9572 with the date and the room and we will confirm that we are free."],
   q=[dict(q="Do you play weddings in St. Petersburg?", a="Tell us your date and venue in St. Petersburg and we will confirm availability and any travel details in your quote."),
      dict(q="How far ahead should I book for St. Pete?", a="As soon as your venue is confirmed. Popular dates fill fast, and we would rather hear from you early.")]),
 "clearwater-fl": dict(p3="A Clearwater reception can be a large resort ballroom with hundreds of guests or a small gathering near the beach. For a big room, the Gold Experience's mega sound system and lit totems are worth a look; for a smaller one, the Bronze or Silver package keeps the sound right-sized. Tell us the guest count and we will point you to the package that fits.", name="Clearwater", hero=GAZ, nearby=["st-petersburg-fl", "tampa-fl"],
   p=["Clearwater means Gulf beaches, resort ballrooms and country clubs, and weddings that take advantage of the water. DJ Kue Events can bring the music, the microphone and the lighting to a Clearwater ballroom or a beachfront reception, and we are glad to talk through what works for your space.",
      "Beach and resort venues often have their own rules about sound, power and sparklers, so ask your venue first and tell us what they say. We build the plan around those details."],
   q=[dict(q="Can you play a Clearwater Beach reception?", a="Tell us the venue and the date. We will confirm availability and talk through the sound, power and venue rules with you."),
      dict(q="Do you travel to Clearwater from Tampa?", a="Yes, we can talk about Clearwater events. Travel details are confirmed in your quote.")]),
 "brandon-fl": dict(p3='Many Brandon celebrations are family-sized and bilingual, and we are glad to run the night in English, Spanish or both. Quinceañeras, graduation parties and weddings here often blend generations, so the music plan matters more than the room: tell us the songs the grandparents love and the ones the teenagers will request, and we will build the set around both.', name="Brandon", hero=COUPLE, nearby=["tampa-fl", "spring-hill-fl"],
   p=["Brandon is just east of Tampa, in Hillsborough County, and it has a mix of hotel ballrooms, event halls and farm-style venues, along with plenty of backyard and community parties. DJ Kue Events provides the music, MC, lighting and photo booth for celebrations of every size here.",
      "A Brandon party might be a quinceañera in a banquet hall, a graduation in a backyard or a wedding on a farm. Each one needs a slightly different setup, and we plan it with you."],
   q=[dict(q="Do you do parties in Brandon?", a="Yes. Call 352-573-9572 with the venue and the date and we will confirm availability."),
      dict(q="Can you play a backyard party?", a="Tell us about the space, the power and the number of guests, and we will recommend a setup.")]),
 "spring-hill-fl": dict(p3='Parties around Spring Hill often sit on larger grounds, from golf-course ballrooms to garden venues near Brooksville, so we ask about power, shade and the distance from the doors to the dance floor. A short call about the layout lets us bring the right equipment and set up on time, whatever the space looks like.', name="Spring Hill", hero=PURP, nearby=["tampa-fl", "brandon-fl", "clearwater-fl"],
   p=["Spring Hill is in Hernando County, north of Tampa, and the area around it has ballrooms, golf-course event spaces and countryside venues around Brooksville. DJ Kue Events can talk through DJ, MC, lighting and photo booth services for a Spring Hill celebration.",
      "Because Spring Hill is farther from Tampa than the other cities we list, we confirm travel details in your quote. Call 352-573-9572 with the venue and the date, and we will tell you what is possible."],
   q=[dict(q="Do you play events in Spring Hill?", a="Tell us the venue and the date, and we will confirm whether we can be there and what the travel involves."),
      dict(q="Do you cover Brooksville too?", a="Call us with the venue and date. We will let you know if it is within reach.")]),
}
for slug, c in CITY.items():
    n = c["name"]
    st = "FL"
    page("locations_" + slug,
         {"tampa": "DJ, MC & Photo Booth in Tampa, FL | DJ Kue Events", "st-petersburg-fl": "", }.get(slug, "") or
         ("DJ, MC & Photo Booth in %s, FL | DJ Kue Events" % n),
         {"tampa-fl": "DJ Kue Events is a Tampa DJ, MC, photo booth and lighting crew with weddings and parties since 1993. See Tampa venues and book your date.",
          "st-petersburg-fl": "DJ, MC and lighting for St. Petersburg weddings and parties from DJ Kue Events, with local venues and vendors worth knowing. Check your date.",
          "clearwater-fl": "DJ, MC and lighting for Clearwater weddings and parties from DJ Kue Events, with beach and resort venues and vendors to know. Check your date.",
          "brandon-fl": "DJ Kue Events brings DJ, MC, lighting and a photo booth to Brandon weddings, quinceañeras and parties. See local venues and vendors, then ask.",
          "spring-hill-fl": "DJ, MC, lighting and photo booth for Spring Hill and Hernando County weddings and parties from DJ Kue Events. Local venues and vendors inside."}[slug],
         "DJ, MC & Photo Booth in %s, FL" % n, {"tampa-fl": "Tampa is home turf.", "st-petersburg-fl": "Across the bay, same great party.",
          "clearwater-fl": "Gulf-coast celebrations.", "brandon-fl": "East Tampa's party crew.", "spring-hill-fl": "North of Tampa, ready to party."}[slug],
         c["hero"], c["p"] + [c["p3"]], [], c["q"], kind="city", city=n, slug_short=slug, nearby=c["nearby"])
SEO["locations_tampa-fl"]["title"] = "DJ, MC & Photo Booth in Tampa, FL | DJ Kue Events"

SEO["home"] = dict(title="DJ, MC & Photo Booth in Tampa, FL & Tampa Bay | DJ Kue Events",
                   description="Tampa's DJ, MC, photo booth and lighting crew. Weddings, quinceañeras and corporate events since 1993. Call DJ Kue Events: 352-573-9572.",
                   h1="DJ, MC & Photo Booth in Tampa, FL & Tampa Bay", display="Let us spin your next event.")

if __name__ == "__main__":
    c = os.path.join(ROOT, "content")
    for slug, pg in PAGES.items():
        json.dump(pg, open(os.path.join(c, slug + ".json"), "w", encoding="utf-8"), indent=1, ensure_ascii=False)
        open(os.path.join(c, slug + ".json"), "a").write("\n")
    json.dump(SEO, open(os.path.join(c, "_seo.json"), "w", encoding="utf-8"), indent=1, ensure_ascii=False)
    print(len(PAGES), "pages")
