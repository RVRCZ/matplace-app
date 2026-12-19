<?php

return [
    'title' => 'Privacy Policy',
    'effective' => 'Effective 29 September 2026 · matplace s.r.o.',
    'footer' => ['privacy' => 'Privacy Policy', 'terms' => 'Print farm terms', 'youtube' => 'Our YouTube channel'],

    'sections' => [
        [
            'h' => '1. Data controller',
            'p' => ['The controller of your personal data is matplace s.r.o., company ID 22499008, registered office Rybná 716/24, Staré Město, 110 00 Prague 1, Czech Republic, registered in the Commercial Register kept by the Municipal Court in Prague, file C 417491 ("we"). Contact: info@matplace.com.'],
        ],
        [
            'h' => '2. What data we process',
            'li' => [
                'Account data – name, email, phone, address (if you fill them in), linked Google or Facebook account.',
                'Uploaded files and requests – 3D models, photos and text descriptions we price or generate a model from.',
                'Photo consent – for a signed-in customer we remember the date it was given, so that we do not ask again for every model. You withdraw it with the "change" button beside the consent on the bust or pet page.',
                'Order data – material, colour, price, delivery method, shipping address, print status.',
                'Print recording – pictures from the camera inside the printer and the time-lapse video made from them. They show only the print bed and the printed object; for a model made from a photo the video also shows the photo the model was made from (see section 5).',
                'Payment data – processed solely by the payment gateway Stripe; we store only the payment identifier and status and your credit balance.',
                'Partner programme data – only if you join it: your code, the payout details you give us yourself (for example an account number), the number of clicks on your link without IP addresses, and the list of your commissions.',
                'E-mail for a model from a photo – when you have the model sent to you as a link ("Keep your model"), we keep the address, the model it belongs to and whether you asked for one reminder. The reminder goes out only when ticked; the "No more e-mails" link in the e-mail cancels it.',
                'Contact for the notice about a model from a photo – when you leave an e-mail or a phone number while the model is being made (“Rather not wait?”), we send the link to the finished model there, or a message that the model could not be made, and at most one offer with the price of the print and the link to the order. Nothing else is sent to it.',
                'The talk with Maty, the assistant – an artificial intelligence answers on the page of the pet figurine and of its order. We keep the text of your messages, her answers, the buttons you pressed and the state of the page (the chosen size, price, colour, delivery). Maty does not see or keep the photo. We keep an e-mail only when you fill it in yourself at “Leave a question for Matplace”.',
                'Technical data – IP address, browser type, time of access, necessary cookies.',
            ],
        ],
        [
            'h' => '3. Why we process data',
            'li' => [
                'Pricing, printing and handing over orders, managing your account and credit – performance of a contract (Art. 6(1)(b) GDPR).',
                'Accounting and tax duties – legal obligation (Art. 6(1)(c) GDPR).',
                'Security of the service and prevention of abuse – legitimate interest (Art. 6(1)(f) GDPR).',
                'Keeping the front photo of a model from a photo for a short time (at most 14 days), so that we can find out why a model did not come out well or why the check refused the photo – your consent given with the photo (Art. 6(1)(a) GDPR). Only the operator sees the photo; we pass it to nobody and teach no artificial intelligence on it.',
                'Publishing the time-lapse video on YouTube – our legitimate interest in showing our production (Art. 6(1)(f) GDPR), which you can object to at any time on the order page; prints made from photos only with your explicit consent (Art. 6(1)(a) GDPR), see section 5.',
            ],
        ],
        [
            'h' => '4. Who we share data with',
            'p' => ['We do not sell data. We share it only as far as necessary with these processors:'],
            'li' => [
                'Stripe, Inc. – card payments when you top up credit (stripe.com/privacy).',
                'Anthropic, PBC – recognising the object in a photo, checking uploaded photos and the answers of Maty, the assistant (anthropic.com/privacy).',
                'Google (Gemini, ai.google.dev) – preparing the photo before the model is built: the person or the animal without the background, with a part outside the frame drawn in; only when you make a model from a photo. We send the photo only for this.',
                'Tripo (VAST, tripo3d.ai) and Meshy (meshy.ai) – generating a 3D model from a photo or text, only when you use this feature. We send them the photo only to make the model, and they process it outside the EU.',
                'Google LLC (YouTube) – time-lapse videos you agreed to publish.',
                'Google Ireland Ltd. (Google Analytics) and Meta Platforms Ireland Ltd. (Meta pixel) – measuring visits and advertising, only if you allowed it in the cookie bar.',
                'Packeta s.r.o. – name, address or pickup point, email and phone to deliver a parcel.',
                'Hetzner Online GmbH – hosting, servers in the EU.',
                'Carriers – only name, address and phone to deliver a parcel.',
            ],
        ],
        [
            'h' => '5. Print videos and YouTube API Services',
            'p' => [
                'Every print on our farm is filmed by the camera inside the printer, and we make a short time-lapse video from the pictures. You can watch it on your order page. For a model made from a photo (bust, figurine) we keep the front photo for at most 24 hours beside the created model and, when you order, a copy of it with the order, only for these videos, for the 14 days we keep the print pictures; then we delete it. The photo is always in your own video, and in a video published on YouTube only with your consent.',
                'The box for publishing the video is always unchecked when you order. Only with your permission do we upload the video to our YouTube channel “Matplace – 3D” as a private video. Our team reviews it before publication. For the upload we use YouTube API Services. We send YouTube only the video itself and its title and description (material, colour, printer type, print time); never your name, email or uploaded files. With the order we store only the YouTube video ID and its status.',
                'You can refuse publishing or take the consent back at any time on the order page, even when the video is already on YouTube. The video is then deleted from YouTube automatically. You can also ask for deletion at info@matplace.com.',
                'Our application does not access your Google or YouTube account and does not read any of your YouTube data. Access to the YouTube API is used only by our team for our own channel.',
                'By watching videos on YouTube you agree to the YouTube Terms of Service (https://www.youtube.com/t/terms). Google\'s processing of data is governed by the Google Privacy Policy (https://policies.google.com/privacy). You can review and revoke any application\'s access to your Google account at https://myaccount.google.com/permissions.',
            ],
        ],
        [
            'h' => '6. Transfers outside the EU',
            'p' => ['Stripe, Anthropic and Google are based in the USA, Tripo and Meshy outside the EU. Transfers rely on the European Commission\'s standard contractual clauses or another mechanism under Chapter V GDPR.'],
        ],
        [
            'h' => '7. How long we keep data',
            'li' => [
                'Account – while it exists; deleted or anonymised within 30 days after closing it.',
                'Orders and payments – 5 years after completion (accounting and tax rules), invoices up to 10 years as the law requires.',
                'We keep photos from the home page request and spare part design for 30 days for further changes. We delete working copies for the part after processing. We keep other photos for recognition and generation for up to one day and files without an order for 30 days.',
                'Photos for 3D models (bust, figure, pet) – the side photos, and the picture made of the photo before the model is built, are deleted as soon as the model is created; the front photo as you sent it is kept for at most 14 days (a refused one too), so that we can find out why a model did not come out well, and is then deleted; if you order a print of the model, a copy stays with the order for 14 days for the video of your print and is then deleted. Only people with the link see the finished model; for visitors without an account it is deleted after 30 days.',
                'Time-lapse videos – with the order while your account exists (the copy of the front photo of a model made from a photo only 14 days, see section 5); on YouTube until you refuse publishing, take the consent back or we delete them.',
                'E-mail for a model from a photo – 180 days; meanwhile the model is not deleted even when it is not ordered. Once you unsubscribe we send nothing more.',
                'Contact for the notice about a model from a photo – deleted once the offer is sent, otherwise 14 days after the model was made at the latest; when the model fails, right after the message is sent.',
                'Texts typed into the model tools (a wish for the photo, a description, the lettering of the base) and the reason a photo or a wish was refused – 90 days, so that we can improve the service. The front photo is kept with them for 14 days only (see above).',
                'Talks with Maty, the assistant – 90 days, so that we can improve the page and her answers; then we delete them.',
                'Technical logs – at most 12 months.',
                'Partner programme data – for as long as you take part; records of commissions paid out for 5 years (accounting and tax rules).',
            ],
        ],
        [
            'h' => '8. Your rights',
            'p' => ['You have the right to access your data, to rectification, erasure, restriction of processing, data portability, to object, to withdraw consent at any time and to lodge a complaint with the Czech Office for Personal Data Protection (uoou.gov.cz). Send requests to info@matplace.com; we answer within 30 days.'],
        ],
        [
            'h' => '9. Deleting your account and data',
            'p' => ['You can delete the account yourself in your profile (My account → Profile → Delete account). Or write from your account\'s email to info@matplace.com with the subject "Delete account". Within 30 days we delete or anonymise your profile, contact data, uploaded files and Google/Facebook links, and delete your videos from YouTube. Documents we must keep by law stay in our accounts, anonymised from your profile.'],
        ],
        [
            'h' => '10. Cookies and security',
            'p' => ['Without your consent we use only necessary cookies for signing in, protecting forms and remembering your choices. Google Analytics and the Meta pixel are loaded only after you allow them in the cookie bar; you can change the choice at any time with the "Cookie settings" link in the footer. Our own visit statistics are kept on our server without further cookies. Traffic is encrypted (TLS), passwords are stored as one-way hashes, and we never see card numbers.'],
        ],
        [
            'h' => '11. Changes',
            'p' => ['We will announce substantial changes on the website or by email at least 14 days in advance.'],
        ],
    ],
];
