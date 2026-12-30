<?php

return [

    /*
     * BOX CONTENT PHOTOS ("Fotos de la caja"): what went into each box of an order. App\Services\BoxPhotos.
     *
     * customer_visible: the customer sees the photos of their own order (Alex, 2026-12-29: yes). A kill switch: false hides them all at
     * once and holds back the messages about them.
     */
    'customer_visible' => (bool) env('BOX_PHOTOS_CUSTOMER_VISIBLE', true),

    /*
     * start_date (YYYY-MM-DD, Tijuana): boxes that shipped before this day are never listed as "without photos". Empty: the day of the
     * first photo ever saved, so the list never fills up with boxes from before the feature existed.
     */
    'start_date' => env('BOX_PHOTOS_START_DATE', '2026-12-30'), // Erick starts with the full flow that day

    /* The files are private: the API hands out signed links that stop working after this many minutes. */
    'url_minutes' => (int) env('BOX_PHOTOS_URL_MINUTES', 30),

    /* …except the ones Suite gets for the customer's WhatsApp, which fetches them later. */
    'message_url_hours' => 48,

    /*
     * messages_on: customers really get the WhatsApp about their boxes (Alex, 2026-12-30: yes). False: every entry of /box-photos/updates says
     * message_blocked "off", no staff screen says when the customer will be told, and the alarm below is not armed.
     */
    'messages_on' => (bool) env('BOX_PHOTOS_MESSAGES_ON', true),

    /* The customer is told this long after the order's last box was finished. Suite does the waiting and the sending; the screens show the time. */
    'notice_minutes' => 30,

    /* A box ready to be told and still not told this long after the order was finished: one mail to hold_email (boxly:box-photo-alarm). */
    'alarm_minutes' => 90,

    /* Who gets the mail when a box is marked "Revisar: puede que no se pueda enviar". Empty: nobody. */
    'hold_email' => env('BOX_PHOTOS_HOLD_EMAIL', 'contact@boxly.mx'),

];
